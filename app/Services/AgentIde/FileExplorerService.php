<?php

// Fitur: Explorer, pembuatan dan unggah file
// connect with ../../Http/Controllers/Api/AgentIde/FileController.php, ../../Http/Controllers/Api/AgentIde/KernelController.php, ../../Http/Controllers/SiteController.php, ./TerminalService.php

namespace App\Services\AgentIde;

use Illuminate\Support\Facades\File;

/**
 * Handles every read/write/scan operation against the workspace on disk.
 * Centralising this here means every path-safety check (staying inside
 * base_path()) lives in one place instead of being repeated per-endpoint.
 */
class FileExplorerService
{
    /** Apply CSP sandbox restrictions to active project previews. */
    public const PREVIEW_CSP = "sandbox allow-scripts allow-same-origin allow-forms; connect-src 'self'; form-action 'self'; base-uri 'none'; object-src 'none'";

    /** Directories/files that are never shown or touched by the IDE. */
    private const IGNORED = [
        '.git', 'vendor', 'node_modules', '.gemini', 'storage/framework',
        '.php-cs-fixer.cache', 'package-lock.json', 'composer.lock', '.system_generated',
    ];

    private const MAX_TREE_DEPTH = 5;
    private const MAX_ZIP_ENTRIES = 10000;

    /** MIME type untuk file statis yang boleh disajikan ke browser; null bila tidak didukung. */
    private const MIME = [
        'html' => 'text/html; charset=UTF-8',
        'htm' => 'text/html; charset=UTF-8',
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'mjs' => 'application/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'txt' => 'text/plain; charset=UTF-8',
        'xml' => 'application/xml; charset=UTF-8',
        'csv' => 'text/csv; charset=UTF-8',
    ];

    public function mimeType(string $ext): ?string
    {
        return self::MIME[strtolower($ext)] ?? null;
    }

    public function basePath(): string
    {
        $space = app(Projects::class)->current();
        if ($space) {
            $root = realpath($space->path);
            abort_unless($root && is_dir($root), 404);
            return $root;
        }
        $path = base_path('folder-generated');

        if (!is_dir($path)) {
            mkdir($path, 0o755, true);
        }
        return $path;
    }

    /**
     * Resolve a user-supplied relative path to an absolute path that is
     * guaranteed to live inside base_path(). Returns null if it doesn't.
     */
    public function resolveExistingPath(string $relativePath): ?string
    {
        [, $path] = $this->safeNewPath($relativePath);
        return $relativePath !== '' && file_exists($path) ? $path : null;
    }

    public function safeNewPath(string $relativePath): array
    {
        $root = realpath($this->basePath());
        $rel = str_replace('\\', '/', $relativePath);
        if ($rel === '') {
            return ['', $root];
        }
        $path = $root;
        foreach (explode('/', $rel) as $part) {
            abort_if(in_array($part, ['', '.', '..'], true) || preg_match('/[:\x00-\x1f]/', $part)
                || strcasecmp($part, '.git') === 0 || preg_match('/[. ]$/', $part), 422, 'Path tidak valid.');
            $path .= DIRECTORY_SEPARATOR . $part;
            abort_if(is_link($path), 422, 'Path tautan tidak diperbolehkan.');
            if (file_exists($path)) {
                $resolved = realpath($path);
                abort_unless($resolved && str_starts_with($resolved, $root . DIRECTORY_SEPARATOR), 422);
            }
        }
        return [$rel, $path];
    }

    public function scanTree(string $targetDir = ''): array
    {
        $basePath = $this->basePath();
        [, $fullPath] = $this->safeNewPath($targetDir);

        return [
            'root' => basename($basePath),
            'currentPath' => str_replace($basePath, '', $fullPath) ?: '/',
            'tree' => $this->scanDirectory($fullPath, $basePath),
        ];
    }

    /**
     * Search plain text or regex across workspace files safely.
     *
     * @return array{
     *     matches: list<array{path: string, line: int, column: int, preview: string, matchLength: int}>,
     *     filesSearched: int,
     *     truncated: bool
     * }
     */
    public function search(string $query, bool $caseSensitive = false, bool $regex = false): array
    {
        $root = realpath($this->basePath());
        if (! $root || ! is_dir($root) || trim($query) === '') {
            return ['matches' => [], 'filesSearched' => 0, 'truncated' => false];
        }

        $pattern = null;
        if ($regex) {
            $delim = '/';
            $escaped = str_replace($delim, '\\'.$delim, $query);
            $pattern = $delim.$escaped.$delim.'u'.($caseSensitive ? '' : 'i');
            if (@preg_match($pattern, '') === false) {
                abort(422, 'Pola regex tidak valid.');
            }
        }

        $matches = [];
        $filesSearched = 0;
        $truncated = false;
        $maxMatches = 200;
        $maxFiles = 300;
        $maxFileBytes = 524288;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($filesSearched >= $maxFiles || count($matches) >= $maxMatches) {
                $truncated = true;
                break;
            }
            if ($item->isLink() || ! $item->isFile()) {
                continue;
            }
            $full = $item->getRealPath();
            if (! $full || ! str_starts_with($full, $root.DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($full, strlen($root) + 1));
            $segments = explode('/', $relative);
            if (array_intersect($segments, self::IGNORED) !== []) {
                continue;
            }
            if ((int) $item->getSize() > $maxFileBytes) {
                continue;
            }

            $raw = @file_get_contents($full);
            if ($raw === false || str_contains($raw, "\0")) {
                continue;
            }

            $filesSearched++;
            $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
            foreach ($lines as $idx => $lineText) {
                if (count($matches) >= $maxMatches) {
                    $truncated = true;
                    break 2;
                }

                $col = null;
                $len = mb_strlen($query);
                if ($pattern !== null) {
                    if (preg_match($pattern, $lineText, $m, PREG_OFFSET_CAPTURE) === 1) {
                        $byteOffset = (int) $m[0][1];
                        $col = mb_strlen(substr($lineText, 0, $byteOffset)) + 1;
                        $len = max(1, mb_strlen((string) $m[0][0]));
                    }
                } else {
                    $pos = $caseSensitive
                        ? mb_strpos($lineText, $query)
                        : mb_stripos($lineText, $query);
                    if ($pos !== false) {
                        $col = $pos + 1;
                    }
                }

                if ($col !== null) {
                    $trimmedLine = trim($lineText);
                    $matches[] = [
                        'path' => $relative,
                        'line' => $idx + 1,
                        'column' => $col,
                        'preview' => mb_strlen($trimmedLine) > 160 ? mb_substr($trimmedLine, 0, 160).'…' : $trimmedLine,
                        'matchLength' => $len,
                    ];
                }
            }
        }

        return [
            'matches' => $matches,
            'filesSearched' => $filesSearched,
            'truncated' => $truncated,
        ];
    }

    private function scanDirectory(string $dir, string $basePath, int $depth = 0): array
    {
        if ($depth > self::MAX_TREE_DEPTH || !is_dir($dir)) {
            return [];
        }

        $files = scandir($dir);
        if ($files === false) {
            return [];
        }

        $items = [];

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $filePath = $dir . DIRECTORY_SEPARATOR . $file;
            $relativeNormalized = str_replace('\\', '/', ltrim(str_replace($basePath, '', $filePath), '/\\'));

            $resolved = realpath($filePath);
            if (!$resolved || !str_starts_with($resolved, $basePath . DIRECTORY_SEPARATOR) || is_link($filePath) || $this->isIgnored($file, $relativeNormalized)) {
                continue;
            }

            $isDir = is_dir($filePath);
            $item = [
                'name' => $file,
                'path' => $relativeNormalized,
                'isDir' => $isDir,
                'extension' => $this->resolveExtension($file),
            ];

            $item = $isDir
                ? $item + ['children' => $this->scanDirectory($filePath, $basePath, $depth + 1)]
                : $item + ['size' => filesize($filePath)];

            $items[] = $item;
        }

        usort($items, function ($a, $b) {
            return $a['isDir'] === $b['isDir']
                ? strcasecmp($a['name'], $b['name'])
                : ($a['isDir'] ? -1 : 1);
        });

        return $items;
    }

    private function isIgnored(string $file, string $relativeNormalized): bool
    {
        $segments = explode('/', $relativeNormalized);

        foreach (self::IGNORED as $pattern) {
            if ($file === $pattern || in_array($pattern, $segments, true) || $relativeNormalized === $pattern) {
                return true;
            }
        }

        return false;
    }

    private function resolveExtension(string $filename): string
    {
        if (str_starts_with($filename, '.')) {
            $withoutLeadingDot = substr($filename, 1);
            return str_contains($withoutLeadingDot, '.')
                ? pathinfo($withoutLeadingDot, PATHINFO_EXTENSION)
                : '';
        }

        return pathinfo($filename, PATHINFO_EXTENSION);
    }

    public function readFile(string $relativePath): ?array
    {
        $fullPath = $this->resolveExistingPath($relativePath);
        if (!$fullPath || !is_file($fullPath)) {
            return null;
        }

        $content = file_get_contents($fullPath);
        $filename = basename($fullPath);

        return [
            'path' => str_replace('\\', '/', $relativePath),
            'filename' => $filename,
            'extension' => $this->resolveExtension($filename),
            'content' => $content,
            'size' => strlen($content),
            'lastModified' => filemtime($fullPath),
        ];
    }

    public function saveFile(string $relativePath, string $content): array
    {
        abort_if($relativePath === '', 422);
        [$cleanRelPath, $fullPath] = $this->safeNewPath($relativePath);

        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
            @chmod($dir, 0o777);
        }

        file_put_contents($fullPath, $content);
        @chmod($fullPath, 0o777); // Memastikan file yang disimpan memiliki hak akses penuh

        return [
            'path' => str_replace('\\', '/', $cleanRelPath),
            'lastModified' => filemtime($fullPath),
        ];
    }

    /**
     * @return array{ok: bool, path?: string, error?: string}
     */
    public function createItem(string $relativePath, string $type, string $initialContent = ''): array
    {
        abort_if($relativePath === '', 422);
        [$cleanRelPath, $fullPath] = $this->safeNewPath($relativePath);

        if (file_exists($fullPath)) {
            return ['ok' => false, 'error' => 'Item already exists'];
        }

        if ($type === 'directory') {
            mkdir($fullPath, 0o755, true);
        } else {
            $dir = dirname($fullPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0o755, true);
            }
            file_put_contents($fullPath, $initialContent);
        }

        return ['ok' => true, 'path' => str_replace('\\', '/', $cleanRelPath)];
    }

    public function deleteItem(string $relativePath): ?string
    {
        $fullPath = $this->resolveExistingPath($relativePath);
        if (!$fullPath) {
            return null;
        }

        if (is_dir($fullPath)) {
            File::deleteDirectory($fullPath);
        } else {
            unlink($fullPath);
        }

        return str_replace('\\', '/', $relativePath);
    }

    /**
     * Rename an existing file or directory. Only the final name changes;
     * the parent directory stays the same. Returns the new relative path
     * on success, or null on failure.
     */
    public function renameItem(string $relativePath, string $newName): ?string
    {
        $fullPath = $this->resolveExistingPath($relativePath);
        if (!$fullPath) {
            return null;
        }

        // Reject empty or traversal-sounding names.
        $cleanName = str_replace(['/', '\\'], '', trim($newName));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return null;
        }

        $parentDir = dirname($fullPath);
        $newFullPath = $parentDir . DIRECTORY_SEPARATOR . $cleanName;
        $this->safeNewPath(ltrim(substr($newFullPath, strlen($this->basePath())), DIRECTORY_SEPARATOR));

        // Safety: must stay inside basePath.
        $basePath = $this->basePath();
        if (!str_starts_with($newFullPath, $basePath)) {
            return null;
        }

        if (file_exists($newFullPath)) {
            return null;
        }

        if (!@rename($fullPath, $newFullPath)) {
            return null;
        }

        // Return the new relative path (forward-slash normalised).
        $rel = str_replace('\\', '/', ltrim(str_replace($basePath, '', $newFullPath), '/\\'));
        return $rel;
    }

    /**
     * Upload a single file or extract a .zip archive into the workspace.
     *
     * @param  \Illuminate\Http\UploadedFile  $file
     * @param  string  $targetDirectory  Relative directory inside basePath (may be empty).
     * @return array{ok:bool, path?:string, error?:string}
     */
    public function uploadFile($file, string $targetDirectory = ''): array
    {
        if (!$file || !$file->isValid()) {
            return ['ok' => false, 'error' => 'Invalid file upload.'];
        }

        // block compressed formats built-in functions cannot extract
        // (only ZIP supported). RAR/7Z/TAR/etc. rejected before save.
        $blocked = ['rar', '7z', 'tar', 'gz', 'bz2', 'xz'];
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (in_array($extension, $blocked, true)) {
            return ['ok' => false, 'error' => 'File type not allowed. Only ZIP archives can be uploaded.'];
        }

        $originalName = $file->getClientOriginalName();
        $cleanName = basename($originalName);
        if ($cleanName === '') {
            return ['ok' => false, 'error' => 'Invalid file name.'];
        }

        $this->safeNewPath(ltrim($targetDirectory . '/' . $cleanName, '/'));
        $isZip = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION)) === 'zip';

        // Resolve target directory safely.
        [$cleanRelDir, $fullDir] = $this->safeNewPath($targetDirectory);
        if (!is_dir($fullDir)) {
            mkdir($fullDir, 0o755, true);
        }

        $basePath = $this->basePath();

        if (!$isZip) {
            $dest = $fullDir . DIRECTORY_SEPARATOR . $cleanName;
            if (file_exists($dest)) {
                return ['ok' => false, 'error' => 'A file with that name already exists.'];
            }
            if (!is_writable($fullDir)) {
                return ['ok' => false, 'error' => 'Directory not writable: ' . $fullDir];
            }
            try {
                $file->move($fullDir, $cleanName);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'Failed to save file: ' . $e->getMessage()];
            }
            $rel = str_replace('\\', '/', ltrim(str_replace($basePath, '', $dest), '/\\'));
            return ['ok' => true, 'path' => $rel];
        }

        // --- ZIP handling ---
        $tempZip = tempnam(sys_get_temp_dir(), 'upload_');
        if ($tempZip === false) {
            return ['ok' => false, 'error' => 'Failed to prepare ZIP upload.'];
        }
        $zip = new \ZipArchive();
        $opened = false;
        try {
            try {
                $file->move(dirname($tempZip), basename($tempZip));
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Failed to prepare ZIP upload.'];
            }

            if ($zip->open($tempZip) !== true) {
                return ['ok' => false, 'error' => 'Invalid or corrupt ZIP archive.'];
            }
            $opened = true;

            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                return ['ok' => false, 'error' => 'ZIP contains too many entries (maximum ' . self::MAX_ZIP_ENTRIES . ').'];
            }

            // Zip-slip protection + size guard.
            $maxBytes = 100 * 1024 * 1024; // 100 MB ceiling
            $totalExtracted = 0;
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    return ['ok' => false, 'error' => 'Corrupt ZIP entry detected.'];
                }
                $name = $stat['name'];
                // Reject absolute paths and traversal.
                if (preg_match('/^([A-Za-z]:[\\\\\/]|[\/\\\\])/', $name) || str_contains($name, '../') || str_contains($name, '..\\')) {
                    return ['ok' => false, 'error' => 'ZIP contains unsafe path: ' . $name];
                }
                $totalExtracted += $stat['size'];
                if ($totalExtracted > $maxBytes) {
                    return ['ok' => false, 'error' => 'ZIP extraction size exceeds allowed limit.'];
                }
                $this->safeNewPath(ltrim($targetDirectory . '/' . rtrim($name, '/'), '/'));
                $entries[] = $name;
            }

            // No silent overwrite: check every entry first.
            foreach ($entries as $entry) {
                $dest = $fullDir . DIRECTORY_SEPARATOR . $entry;
                if (file_exists($dest)) {
                    return ['ok' => false, 'error' => 'An item with that name already exists in the target directory.'];
                }
            }

            // Extract. (ZipArchive::extractTo — there is no extract() method;
            // the old call threw Error → HTTP 500.)
            try {
                $extracted = $zip->extractTo($fullDir);
            } catch (\Throwable) {
                $extracted = false;
            }
            if (!$extracted) {
                return ['ok' => false, 'error' => 'ZIP extraction failed — the archive may be corrupt.'];
            }

            $rel = str_replace('\\', '/', ltrim(str_replace($basePath, '', $fullDir), '/\\'));
            return ['ok' => true, 'path' => $rel];
        } finally {
            try {
                if ($opened) {
                    $zip->close();
                }
            } finally {
                @unlink($tempZip);
            }
        }
    }
}
