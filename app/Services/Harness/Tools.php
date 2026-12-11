<?php
// Fitur: Harness tugas coding
// connect with ../../../docs/HARNESS.md, ../../../tests/Feature/HarnessTest.php, ../../Jobs/RunCodingAgent.php
// connect with ./Repository.php

namespace App\Services\Harness;

use RuntimeException;
use Symfony\Component\Process\Process;

class Tools
{
    private const TESTS_SKIPPED_MARKER = '__HARNESS_TESTS_SKIPPED__';

    public function __construct(private Repository $repo) {}

    public function files(string $dir): array
    {
        return array_values(array_filter(explode("\0", $this->repo->git($dir, ['ls-files', '-z'])),
            fn ($p) => $p !== '' && !preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$)|vendor/|node_modules/)~i', $p)));
    }

    public function read(string $dir, string $path, int $start = 1, int $count = 250): string
    {
        if (!preg_match('~^[a-zA-Z0-9._/-]+$~D', $path)
            || str_starts_with($path, '/')
            || str_contains($path, '..')
            || preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$)|vendor/|node_modules/)~i', $path)) {
            throw new RuntimeException('File di luar cakupan.');
        }
        if (!in_array($path, $this->files($dir), true)) {
            throw new RuntimeException("File '$path' belum ada di repository. Jangan baca lagi; gunakan tool edit dengan old=\"\" untuk membuatnya.");
        }
        $full = realpath($dir.DIRECTORY_SEPARATOR.$path);
        if (!$full || !str_starts_with($full, realpath($dir).DIRECTORY_SEPARATOR) || is_link($dir.'/'.$path) || !is_file($full)) {
            throw new RuntimeException('File di luar cakupan.');
        }
        $file = new \SplFileObject($full);
        $file->seek(PHP_INT_MAX);
        $totalLines = $file->key() + 1;
        $start = max(1, $start);
        $limit = min(300, max(1, $count));
        $file->seek($start - 1);
        $lines = [];
        while (!$file->eof() && count($lines) < $limit) {
            $lines[] = substr($file->fgets(), 0, 2000);
        }
        $content = substr(implode('', $lines), 0, 12000);
        $end = $start + count($lines) - 1;
        if (!$file->eof() && $end < $totalLines) {
            $content .= "\n[Truncated: showing lines {$start}-{$end} of {$totalLines}. Call read with start=".($end + 1).' to inspect the rest of the file.]';
        }
        return $content;
    }

    public function edit(string $dir, string $path, string $old, string $new): string
    {
        if (!preg_match('~^[a-zA-Z0-9._/-]+$~D', $path)
            || str_starts_with($path, '/')
            || str_contains($path, '..')
            || preg_match('~(?:^|/)(?:\.env(?:\.|$)|\.git(?:/|$)|vendor/|node_modules/)~i', $path)) {
            throw new RuntimeException('Choose a valid relative text file path inside the workspace.');
        }

        $root = realpath($dir);
        if (!$root) {
            throw new RuntimeException('Workspace worktree not found.');
        }

        $old = str_replace("\r\n", "\n", $old);
        $new = str_replace("\r\n", "\n", $new);
        $tracked = in_array($path, $this->files($dir), true);

        // Allow creating a brand-new file when old is empty and the file does not exist yet.
        if (!$tracked) {
            $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (file_exists($target) || is_link($target)) {
                throw new RuntimeException('File already exists outside tracked files.');
            }
            if ($old !== '') {
                throw new RuntimeException('File does not exist. Supply empty old ("") to create a new file.');
            }
            $parent = dirname($target);
            \Illuminate\Support\Facades\File::ensureDirectoryExists($parent);
            $realParent = realpath($parent);
            if (!$realParent || ($realParent !== $root && !str_starts_with($realParent, $root.DIRECTORY_SEPARATOR))) {
                throw new RuntimeException('Target directory is outside workspace.');
            }
            if (file_put_contents($target, $new) === false) {
                throw new RuntimeException('Gagal membuat file baru.');
            }
            $this->repo->git($dir, ['add', '--', $path]);
            return 'File created.';
        }

        // Validate tracked regular text file inside the isolated worktree before writing.
        $full = realpath($dir.DIRECTORY_SEPARATOR.$path);
        if (!$full || !str_starts_with($full, $root.DIRECTORY_SEPARATOR)
            || is_link($dir.'/'.$path) || !is_file($full)
            || !str_starts_with($this->repo->git($dir, ['ls-files', '--stage', '--', $path]), '100')) {
            throw new RuntimeException('Choose a tracked regular text file.');
        }
        $before = $this->repo->git($dir, ['show', ':'.$path]);
        $hasCrlf = str_contains($before, "\r\n");
        $beforeNorm = str_replace("\r\n", "\n", $before);
        if (strlen($before) > 40000 || str_contains($before, "\0")) {
            throw new RuntimeException('File terlalu besar atau bukan file teks.');
        }
        if ($old === '') {
            if ($new === '' || $new === $beforeNorm) {
                throw new RuntimeException('Read the file and supply one unique exact old substring, or provide full new file content.');
            }
            $afterNorm = $new;
        } else {
            if ($old === $new || substr_count($beforeNorm, $old) !== 1) {
                $hits = $old === '' ? 0 : substr_count($beforeNorm, $old);
                throw new RuntimeException($hits === 0
                    ? "The 'old' substring was not found in '$path'. Read the actual lines first, or use old=\"\" with full file content to overwrite."
                    : "The 'old' substring matched {$hits} times in '$path'; include more surrounding context so it matches once.");
            }
            $afterNorm = str_replace($old, $new, $beforeNorm);
        }
        $after = $hasCrlf ? str_replace("\n", "\r\n", $afterNorm) : $afterNorm;
        if (file_put_contents($full, $after) === false) {
            throw new RuntimeException('Gagal menulis perubahan file.');
        }
        $this->repo->git($dir, ['add', '--', $path]);
        return 'Edit applied.';
    }

    public function search(string $dir, string $text): string
    {
        if ($text === '' || strlen($text) > 256 || str_contains($text, "\n")) {
            throw new RuntimeException('Query pencarian tidak valid.');
        }
        $hits = [];
        foreach ($this->files($dir) as $path) {
            $file = $dir.'/'.$path;
            if (is_link($file) || !is_file($file) || filesize($file) > 524288 ||
                !str_starts_with((string) realpath($file), realpath($dir).DIRECTORY_SEPARATOR)) {
                continue;
            }
            foreach (new \SplFileObject($file) as $i => $line) {
                if (is_string($line) && str_contains($line, $text)) {
                    $hits[] = $path.':'.($i + 1).' '.substr(trim($line), 0, 240);
                    if (count($hits) === 40) {
                        break 2;
                    }
                }
            }
        }
        return implode("\n", $hits);
    }

    /** @return array{0: int|null, 1: string} */
    public function test(string $dir, object $space, int $id, callable $check): array
    {
        // Image ENTRYPOINT defines the trusted project-specific test command.
        $name = 'laravel-harness-'.substr(hash('sha256', base_path()), 0, 12).'-'.$id;
        $process = new Process(['docker', 'run', '--rm', '--pull=never', '--name', $name,
            '--network=none', '--read-only', '--cap-drop=ALL', '--security-opt=no-new-privileges',
            '--user=65534:65534', '--memory=512m', '--cpus=1', '--pids-limit=128',
            '--tmpfs', '/tmp:rw,size=256m,mode=1777', '--mount', 'type=bind,src='.$dir.',dst=/source,readonly',
            '--workdir=/tmp', $space->image]);
        $process->setTimeout(90);
        $output = '';
        try {
            $process->start();
            while ($process->isRunning()) {
                $check();
                $process->checkTimeout();
                $output .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                if (strlen($output) > 64000) {
                    throw new RuntimeException('Output tes melebihi batas.');
                }
                usleep(100000);
            }
            $output .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
            if (in_array($process->getExitCode(), [125, 126, 127], true)) {
                throw new RuntimeException('Periksa Docker, image lokal, dan entrypoint tes. '.substr($output, -2000));
            }
            if ($process->getExitCode() === 78 && str_contains($output, self::TESTS_SKIPPED_MARKER)) {
                return [null, 'Tes dilewati: image runner menyatakan tes tidak tersedia atau tidak dikonfigurasi.'];
            }

            return [$process->getExitCode(), substr($output, -12000)];
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
            (new Process(['docker', 'rm', '-f', $name]))->setTimeout(5)->run();
        }
    }
}
