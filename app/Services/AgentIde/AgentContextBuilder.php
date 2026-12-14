<?php

// Fitur: Panel chat dan pengaturan model
// connect with ../../Http/Controllers/Api/AgentIde/ChatController.php

namespace App\Services\AgentIde;

use App\Services\AgentIde\FileExplorerService;

/**
 * Builds the system prompt sent to whichever LLM is handling the request.
 */
class AgentContextBuilder
{
    /**
     * Membangun konteks sistem dengan menyertakan struktur tree proyek
     * dan membaca isi file-file di dalam workspace.
     */
    public function build(?string $targetDirectory, ?string $targetFile, ?string $currentCode): string
    {
        $fileExplorer = app(FileExplorerService::class);
        $basePath = $fileExplorer->basePath();

        // 1. Ambil struktur tree proyek
        $treeData = $fileExplorer->scanTree('');
        $treeJson = json_encode($treeData['tree'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $lines = [
            "You are an advanced software engineer AI assistant with full visibility of the project.",
            "Current Workspace Base: " . basename($basePath),
            "",
            "=== PROJECT FILE TREE ===",
            $treeJson,
            "=========================",
            "",
        ];

        // 2. (Opsional tapi disarankan) Otomatis sertakan isi file-file teks utama agar AI tidak perlu membaca manual satu-satu
        $lines[] = "=== PROJECT FILES CONTENT ===";
        $allFiles = $this->getAllFilesRecursive($basePath);

        $totalBytes = 0;
        $maxTotalBytes = 200000; // Batas aman total ukuran file agar tidak melebihi limit token LLM (~60KB)

        foreach ($allFiles as $filePath) {
            $relativePath = str_replace(str_replace('\\', '/', $basePath) . '/', '', str_replace('\\', '/', $filePath));

            // Abaikan file binary atau ukuran terlalu besar (> 50KB per file)
            if (filesize($filePath) > 51200 || $this->isBinaryFile($filePath)) {
                continue;
            }

            $content = @file_get_contents($filePath);
            if ($content === false) {
                continue;
            }

            if ($totalBytes + strlen($content) > $maxTotalBytes) {
                $lines[] = "\n[Peringatan: Beberapa file diabaikan karena mencapai batas ukuran konteks total]";
                break;
            }

            $totalBytes += strlen($content);
            $lines[] = "--- FILE: {$relativePath} ---";
            $lines[] = "```";
            $lines[] = $content;
            $lines[] = "```\n";
        }
        $lines[] = "=============================";

        if ($targetFile) {
            $lines[] = "Active File currently focused by user: {$targetFile}";
        }

        if ($currentCode) {
            $lines[] = "Current Editor Code Snippet:\n```\n" . substr($currentCode, 0, 4000) . "\n```";
        }

        $lines[] = "\nInstructions:";
        $lines[] = "1. You have access to the entire project's file tree and file contents above.";
        $lines[] = "2. Analyze the whole codebase structure before providing solutions, refactoring, or writing code.";
        $lines[] = "3. When modifying code, specify the target file path and provide the full runnable code in a code block formatted with `### [FILE: path/to/file.ext]`.";

        return implode("\n", $lines);
    }

    /** Helper untuk mendapatkan seluruh path file secara rekursif */
    private function getAllFilesRecursive(string $dir): array
    {
        $files = [];
        $items = @scandir($dir);
        if ($items === false) {
            return $files;
        }

        $ignored = ['.git', 'vendor', 'node_modules', 'storage/framework', '.gemini', 'package-lock.json', 'composer.lock'];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;

            // Cek apakah masuk daftar abaikan
            if (in_array($item, $ignored, true)) {
                continue;
            }

            if (is_dir($path)) {
                $files = array_merge($files, $this->getAllFilesRecursive($path));
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }
        return $files;
    }

    /** Helper sederhana untuk mendeteksi file biner */
    private function isBinaryFile(string $path): bool
    {
        $stream = @fopen($path, 'r');
        if (!$stream) {
            return true;
        }
        $chunk = fread($stream, 1024);
        fclose($stream);
        return str_contains($chunk, "\0");
    }
}
