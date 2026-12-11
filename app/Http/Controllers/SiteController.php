<?php
// Fitur: Situs proyek
// connect with ../Services/AgentIde/Projects.php, ../Services/AgentIde/FileExplorerService.php
// connect with ../../routes/web.php, ../../resources/js/pages/Projects.vue, ../../resources/js/components/agent-ide/HeaderNav.vue

namespace App\Http\Controllers;

use App\Services\AgentIde\FileExplorerService;
use App\Services\AgentIde\ProjectPreviewRunner;
use App\Services\AgentIde\Projects;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Response;

/**
 * Menyajikan proyek sebagai situs: /site/{id}/ menjalankan index.php proyek
 * dan menyajikan file statisnya, agar situs bisa dikembangkan di dalam aplikasi.
 */
class SiteController extends Controller
{
    public function __construct(
        private FileExplorerService $files,
        private Projects $projects,
        private ProjectPreviewRunner $previewRunner,
    ) {}

    public function show(Request $request, string $project, string $path = '')
    {
        abort_unless(ctype_digit($project), 404);

        $space = $this->projects->accessibleWorkspace($project);
        abort_unless($space, 404);

        $request->query->set('project', (string) $space->id);

        $fullPath = $this->resolveProjectFile($path);
        abort_unless($fullPath && is_file($fullPath), 404);

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

        if ($ext === 'php') {
            return $this->runPhpFile($request, $fullPath);
        }

        $mime = $this->files->mimeType($ext);
        abort_unless($mime !== null, 403, 'Tipe file ini tidak didukung untuk situs proyek.');

        return Response::file($fullPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Content-Security-Policy' => FileExplorerService::PREVIEW_CSP,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** Path kosong → index.php, lalu index.html; selain itu resolve path relatif secara aman. */
    private function resolveProjectFile(string $path): ?string
    {
        if ($path === '') {
            foreach (['index.php', 'index.html'] as $candidate) {
                $resolved = $this->files->resolveExistingPath($candidate);
                if ($resolved && is_file($resolved)) {
                    return $resolved;
                }
            }

            return null;
        }

        return $this->files->resolveExistingPath($path);
    }

    /** Jalankan file PHP proyek di container; jangan pernah fallback ke proses Laravel. */
    private function runPhpFile(Request $request, string $fullPath): HttpResponse
    {
        $result = $this->previewRunner->runPhp($this->files->basePath(), $fullPath, $request);
        if (!$result['ok']) {
            $message = htmlspecialchars($result['error'] ?? 'PHP preview failed.', ENT_QUOTES, 'UTF-8');

            return Response::make(
                '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>Pratinjau gagal</title></head>'
                .'<body><h1>Pratinjau PHP gagal</h1><p>'.$message.'</p></body></html>',
                503,
                $this->previewHeaders(),
            );
        }

        return Response::make((string) $result['output'], 200, $this->previewHeaders());
    }

    private function previewHeaders(): array
    {
        return [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Content-Security-Policy' => FileExplorerService::PREVIEW_CSP,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];
    }
}
