<?php

// Fitur: Interaksi Git proyek di IDE
// connect with ../../Http/Controllers/Api/AgentIde/GitController.php, ./FileExplorerService.php, ../Harness/Repository.php

namespace App\Services\AgentIde;

use App\Services\Harness\Repository;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;

class GitService
{
    public function __construct(
        private FileExplorerService $files,
        private Repository $repo,
    ) {}

    public function workspaceDir(): string
    {
        return $this->files->basePath();
    }

    public function isInitialized(?string $dir = null): bool
    {
        $root = $dir ?? $this->workspaceDir();
        $realDir = realpath($root);
        if (! $realDir || ! file_exists($realDir.DIRECTORY_SEPARATOR.'.git')) {
            return false;
        }

        try {
            $top = trim($this->repo->git($realDir, ['rev-parse', '--show-toplevel']));
            $realTop = realpath($top);

            return $realTop !== false && $realTop === $realDir;
        } catch (RuntimeException|ProcessFailedException) {
            return false;
        }
    }

    /**
     * @return array{
     *     initialized: bool,
     *     branch: string,
     *     branches: list<string>,
     *     hasHead: bool,
     *     isClean: bool,
     *     changes: list<array{path: string, status: string, staged: bool, unstaged: bool, untracked: bool}>,
     *     commits: list<array{hash: string, shortHash: string, author: string, date: string, relativeDate: string, message: string}>
     * }
     */
    public function status(): array
    {
        $dir = $this->workspaceDir();
        if (! $this->isInitialized($dir)) {
            return [
                'initialized' => false,
                'branch' => '',
                'branches' => [],
                'hasHead' => false,
                'isClean' => true,
                'changes' => [],
                'commits' => [],
            ];
        }

        $hasHead = $this->hasHead($dir);
        $branch = $this->currentBranch($dir);
        $branches = $this->branches($dir, $branch);
        $porcelain = $this->repo->git($dir, ['status', '--porcelain=v1', '--untracked-files=all', '-z']);
        $changes = $this->parsePorcelainZ($porcelain);
        $commits = $hasHead ? $this->commits($dir, 20) : [];

        return [
            'initialized' => true,
            'branch' => $branch,
            'branches' => $branches,
            'hasHead' => $hasHead,
            'isClean' => count($changes) === 0,
            'changes' => $changes,
            'commits' => $commits,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function init(): array
    {
        $dir = $this->workspaceDir();
        if (! $this->isInitialized($dir)) {
            $this->repo->git($dir, ['init', '--initial-branch=main']);
            $this->repo->git($dir, ['config', 'core.autocrlf', 'false']);
        }

        return $this->status();
    }

    /**
     * @return array<string, mixed>
     */
    public function stage(?string $relativePath, bool $all = false): array
    {
        $dir = $this->requireInitialized();

        if ($all) {
            $this->repo->git($dir, ['add', '-A']);
        } else {
            $clean = $this->normalizeRelativePath($relativePath);
            $this->repo->git($dir, ['add', '--', $clean]);
        }

        return $this->status();
    }

    /**
     * @return array<string, mixed>
     */
    public function unstage(?string $relativePath, bool $all = false): array
    {
        $dir = $this->requireInitialized();
        $hasHead = $this->hasHead($dir);

        if ($all) {
            if ($hasHead) {
                $this->repo->git($dir, ['reset', 'HEAD']);
            } else {
                try {
                    $this->repo->git($dir, ['rm', '--cached', '-r', '--ignore-unmatch', '.']);
                } catch (ProcessFailedException) {
                    // Index already empty.
                }
            }
        } else {
            $clean = $this->normalizeRelativePath($relativePath);
            if ($hasHead) {
                $this->repo->git($dir, ['reset', 'HEAD', '--', $clean]);
            } else {
                $this->repo->git($dir, ['rm', '--cached', '--ignore-unmatch', '--', $clean]);
            }
        }

        return $this->status();
    }

    /**
     * @return array<string, mixed>
     */
    public function discard(string $relativePath): array
    {
        $dir = $this->requireInitialized();
        $clean = $this->normalizeRelativePath($relativePath);

        if ($this->isTracked($dir, $clean)) {
            $this->repo->git($dir, ['checkout', '--', $clean]);
        } else {
            [, $absolute] = $this->files->safeNewPath($clean);
            if (is_file($absolute)) {
                File::delete($absolute);
            } elseif (is_dir($absolute)) {
                File::deleteDirectory($absolute);
            }
        }

        return $this->status();
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(string $message, string $authorName, string $authorEmail, bool $stageAll = false): array
    {
        $dir = $this->requireInitialized();
        $trimmed = trim($message);
        if ($trimmed === '') {
            throw new RuntimeException('Pesan commit wajib diisi.');
        }
        if (mb_strlen($trimmed) > 500) {
            throw new RuntimeException('Pesan commit maksimal 500 karakter.');
        }

        if ($stageAll) {
            $this->repo->git($dir, ['add', '-A']);
        }

        $stagedList = trim($this->repo->git($dir, ['diff', '--cached', '--name-only']));
        if ($stagedList === '') {
            throw new RuntimeException('Tidak ada perubahan yang di-stage untuk di-commit.');
        }

        $name = trim($authorName) !== '' ? trim($authorName) : 'IDE User';
        $email = trim($authorEmail) !== '' ? trim($authorEmail) : 'ide@local.test';

        $this->repo->git($dir, [
            '-c', 'user.name='.$name,
            '-c', 'user.email='.$email,
            'commit', '-m', $trimmed,
        ]);

        $hash = trim($this->repo->git($dir, ['rev-parse', '--short', 'HEAD']));

        return $this->status() + ['hash' => $hash];
    }

    /**
     * @return array{path: string, before: string, after: string, language: string, isNew: bool}
     */
    public function diff(string $relativePath, bool $staged = false): array
    {
        $dir = $this->requireInitialized();
        $clean = $this->normalizeRelativePath($relativePath);
        [, $absolute] = $this->files->safeNewPath($clean);

        $before = '';
        $after = '';
        $isNew = false;

        if ($staged) {
            $before = $this->showObject($dir, 'HEAD:'.$clean);
            $after = $this->showObject($dir, ':'.$clean);
            $isNew = $before === '';
        } else {
            $indexContent = $this->showObject($dir, ':'.$clean);
            $headContent = $indexContent !== '' ? $indexContent : $this->showObject($dir, 'HEAD:'.$clean);
            $before = $headContent;
            $after = is_file($absolute) ? (string) file_get_contents($absolute) : '';
            $isNew = $before === '' && ! $this->isTracked($dir, $clean);
        }

        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $langMap = [
            'js' => 'javascript',
            'mjs' => 'javascript',
            'cjs' => 'javascript',
            'ts' => 'typescript',
            'py' => 'python',
            'md' => 'markdown',
            'yml' => 'yaml',
            'sh' => 'shell',
            'htm' => 'html',
        ];

        return [
            'path' => $clean,
            'before' => $before,
            'after' => $after,
            'language' => $langMap[$ext] ?? ($ext ?: 'plaintext'),
            'isNew' => $isNew,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function branch(string $action, string $branchName): array
    {
        $dir = $this->requireInitialized();
        $name = trim($branchName);

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/', $name)
            || str_contains($name, '..')
            || str_contains($name, '//')
            || str_ends_with($name, '/')
            || str_ends_with($name, '.')
            || str_ends_with($name, '.lock')) {
            throw new RuntimeException('Nama branch tidak valid. Gunakan huruf, angka, "-", "_", atau "/".');
        }

        if ($action === 'create') {
            $this->repo->git($dir, ['checkout', '-b', $name]);
        } elseif ($action === 'checkout') {
            $this->repo->git($dir, ['checkout', $name]);
        } else {
            throw new RuntimeException('Aksi branch tidak dikenali.');
        }

        return $this->status();
    }

    private function requireInitialized(): string
    {
        $dir = $this->workspaceDir();
        if (! $this->isInitialized($dir)) {
            throw new RuntimeException('Repository Git belum diinisialisasi pada proyek ini.');
        }

        return $dir;
    }

    private function normalizeRelativePath(?string $relativePath): string
    {
        $raw = str_replace('\\', '/', trim((string) $relativePath));
        $raw = ltrim($raw, '/');
        if ($raw === '' || str_starts_with($raw, '-')) {
            throw new RuntimeException('Path file tidak valid.');
        }

        [$clean] = $this->files->safeNewPath($raw);

        return str_replace('\\', '/', $clean);
    }

    private function hasHead(string $dir): bool
    {
        try {
            $this->repo->git($dir, ['rev-parse', '--verify', 'HEAD']);

            return true;
        } catch (RuntimeException|ProcessFailedException) {
            return false;
        }
    }

    private function currentBranch(string $dir): string
    {
        try {
            $name = trim($this->repo->git($dir, ['symbolic-ref', '--short', 'HEAD']));
            if ($name !== '') {
                return $name;
            }
        } catch (RuntimeException|ProcessFailedException) {
            // Detached HEAD
        }

        try {
            $short = trim($this->repo->git($dir, ['rev-parse', '--short', 'HEAD']));

            return $short !== '' ? 'HEAD@'.$short : 'main';
        } catch (RuntimeException|ProcessFailedException) {
            return 'main';
        }
    }

    /**
     * @return list<string>
     */
    private function branches(string $dir, string $current): array
    {
        try {
            $raw = $this->repo->git($dir, ['for-each-ref', '--format=%(refname:short)', 'refs/heads']);
            $list = array_values(array_filter(array_map('trim', explode("\n", $raw)), fn (string $b) => $b !== ''));
            if ($list === [] && $current !== '') {
                return [$current];
            }

            return $list;
        } catch (RuntimeException|ProcessFailedException) {
            return $current !== '' ? [$current] : [];
        }
    }

    private function isTracked(string $dir, string $clean): bool
    {
        try {
            $this->repo->git($dir, ['ls-files', '--error-unmatch', '--', $clean]);

            return true;
        } catch (RuntimeException|ProcessFailedException) {
            return false;
        }
    }

    private function showObject(string $dir, string $spec): string
    {
        try {
            return $this->repo->git($dir, ['show', $spec]);
        } catch (RuntimeException|ProcessFailedException) {
            return '';
        }
    }

    /**
     * @return list<array{path: string, status: string, staged: bool, unstaged: bool, untracked: bool}>
     */
    private function parsePorcelainZ(string $output): array
    {
        if ($output === '') {
            return [];
        }

        $entries = explode("\0", $output);
        $changes = [];
        $count = count($entries);

        for ($i = 0; $i < $count; $i++) {
            $entry = $entries[$i];
            if ($entry === '' || strlen($entry) < 4) {
                continue;
            }

            $x = $entry[0];
            $y = $entry[1];
            $path = substr($entry, 3);

            // Rename/copy entries in -z mode emit a second NUL-terminated path for the original filename.
            if (in_array($x, ['R', 'C'], true) || in_array($y, ['R', 'C'], true)) {
                $i++;
            }

            $untracked = ($x === '?' && $y === '?');
            $staged = ! $untracked && $x !== ' ' && $x !== '!';
            $unstaged = ! $untracked && $y !== ' ' && $y !== '!';

            if ($x === '!' && $y === '!') {
                continue;
            }

            $statusCode = $untracked ? '?' : ($x !== ' ' ? $x : $y);

            $changes[] = [
                'path' => str_replace('\\', '/', $path),
                'status' => $statusCode,
                'staged' => $staged,
                'unstaged' => $unstaged,
                'untracked' => $untracked,
            ];
        }

        return $changes;
    }

    /**
     * @return list<array{hash: string, shortHash: string, author: string, date: string, relativeDate: string, message: string}>
     */
    private function commits(string $dir, int $limit): array
    {
        try {
            $raw = $this->repo->git($dir, [
                'log',
                '-n', (string) $limit,
                '--format=%H%x1f%h%x1f%an%x1f%ai%x1f%ar%x1f%s',
            ]);
        } catch (RuntimeException|ProcessFailedException) {
            return [];
        }

        $result = [];
        foreach (explode("\n", trim($raw)) as $line) {
            if ($line === '') {
                continue;
            }
            $parts = explode("\x1f", $line, 6);
            if (count($parts) < 6) {
                continue;
            }
            $result[] = [
                'hash' => $parts[0],
                'shortHash' => $parts[1],
                'author' => $parts[2],
                'date' => $parts[3],
                'relativeDate' => $parts[4],
                'message' => $parts[5],
            ];
        }

        return $result;
    }
}
