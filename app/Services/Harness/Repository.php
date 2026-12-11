<?php
// Fitur: Harness tugas coding
// connect with ../../../routes/console.php, ../../../tests/Feature/HarnessTest.php, ../../../tests/Feature/LiveHarnessTest.php
// connect with ../../Console/Commands/RegisterWorkspace.php, ../../Http/Controllers/HarnessController.php, ../../Jobs/RunCodingAgent.php
// connect with ./Tools.php

namespace App\Services\Harness;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class Repository
{
    private ?string $gitBinary = null;

    public function resolveGitBinary(): string
    {
        if ($this->gitBinary !== null) {
            return $this->gitBinary;
        }

        $configured = config('services.git_binary') ?: env('GIT_BINARY');
        if (is_string($configured) && trim($configured) !== '' && is_file(trim($configured))) {
            return $this->gitBinary = trim($configured);
        }

        $finder = new \Symfony\Component\Process\ExecutableFinder();
        $found = $finder->find('git');
        if (is_string($found) && $found !== '') {
            return $this->gitBinary = $found;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $candidates = [
                'C:\Program Files\Git\cmd\git.exe',
                'D:\Program Files\Git\cmd\git.exe',
                'C:\Program Files (x86)\Git\cmd\git.exe',
                'C:\Program Files\Git\bin\git.exe',
                'D:\Program Files\Git\bin\git.exe',
            ];
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    return $this->gitBinary = $candidate;
                }
            }
        }

        return $this->gitBinary = 'git';
    }

    public function git(string $dir, array $args, ?string $input = null): string
    {
        $process = new Process([$this->resolveGitBinary(), '-c', 'core.hooksPath='.storage_path('framework/disabled-hooks'), '-c', 'core.fsmonitor=false', ...$args], $dir);
        $process->setInput($input)->setTimeout(30)->mustRun();

        return $process->getOutput();
    }

    public function cleanHead(string $dir): string
    {
        if ($this->git($dir, ['status', '--porcelain', '--untracked-files=all']) !== '') {
            throw new RuntimeException('Workspace memiliki perubahan lokal.');
        }

        return trim($this->git($dir, ['rev-parse', '--verify', 'HEAD']));
    }

    public function tree(int $id): string
    {
        $database = DB::connection();
        // Run IDs are only unique within the database that created them.
        $namespace = hash('sha256', serialize([
            $database->getName(),
            $database->getConfig('host'),
            $database->getConfig('port'),
            $database->getDatabaseName(),
        ]));

        return storage_path('app/private/harness/'.$namespace.'/run-'.$id);
    }

    public function checkout(object $run, object $workspace): string
    {
        $dir = $this->tree($run->id);
        if (!is_dir(dirname($dir))) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($dir));
        }
        if (FolderWorkspace::matches($workspace->path)) {
            app(FolderWorkspace::class)->snapshot($this, $workspace->path, $dir);
            return $dir;
        }
        $this->git($workspace->path, ['worktree', 'add', '--detach', $dir, $run->base]);

        return $dir;
    }

    public function discard(object $workspace, int $id): void
    {
        if (is_dir($this->tree($id))) {
            if (FolderWorkspace::matches($workspace->path)) {
                \Illuminate\Support\Facades\File::deleteDirectory($this->tree($id));
                return;
            }
            $this->git($workspace->path, ['worktree', 'remove', '--force', $this->tree($id)]);
        }
    }

    public function patch(string $dir): string
    {
        $patch = $this->git($dir, ['diff', '--cached', '--no-ext-diff', '--no-textconv', '--binary', 'HEAD']);
        if (strlen($patch) > 500000) {
            throw new RuntimeException('Patch melebihi 500 KB.');
        }

        return $patch;
    }

    public function applyToolPatch(string $dir, string $patch): void
    {
        // Only plain text unified diffs. Git checks paths, pre-images and symlink ancestors.
        if (strlen($patch) > 100000 || !str_contains($patch, '@@ ') ||
            preg_match('/^(?:.*(?:old mode|new mode|file mode) (?:120000|160000)|GIT binary patch|rename from|copy from)/m', $patch)) {
            throw new RuntimeException('Gunakan unified diff file teks biasa.');
        }
        $normalized = rtrim(str_replace("\r\n", "\n", $patch), "\n")."\n";
        try {
            $this->git($dir, ['apply', '--index', '--whitespace=nowarn', '-'], $normalized);
        } catch (\Symfony\Component\Process\Exception\ProcessFailedException $first) {
            try {
                $this->git($dir, ['apply', '--index', '--recount', '--whitespace=nowarn', '-'], $normalized);
            } catch (\Symfony\Component\Process\Exception\ProcessFailedException $second) {
                $err = trim($second->getProcess()->getErrorOutput() ?: $first->getProcess()->getErrorOutput());
                if (str_contains($err, 'already exists in index')) {
                    throw new RuntimeException($err.' — File sudah ada; baca file tersebut lalu gunakan tool edit untuk mengubahnya.');
                }
                throw $second;
            }
        }
    }

    public function changes(string $dir): array
    {
        $paths = explode("\0", $this->git($dir, ['diff', '--cached', '--no-renames', '--name-only', '-z', 'HEAD']));
        $manifest = $dir.'/.git/folder-baseline.json';
        $baseline = is_file($manifest) ? json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) : null;
        $changes = [];
        $bytes = 0;
        foreach (array_filter($paths, 'strlen') as $path) {
            $versions = [];
            foreach (['HEAD:', ':'] as $prefix) {
                try {
                    $versions[] = $this->git($dir, ['show', $prefix.$path]);
                } catch (\Symfony\Component\Process\Exception\ProcessFailedException) {
                    $versions[] = '';
                }
            }
            [$before, $after] = $versions;
            $bytes += strlen($before) + strlen($after);
            $changes[] = ['path' => $path, ...($baseline === null ? [] : ['baseline_hash'=>$baseline[$path] ?? null]), 'before' => $bytes < 1000000 ? $before : null,
                'after' => $bytes < 1000000 ? $after : null];
        }
        return $changes;
    }
}
