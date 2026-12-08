<?php
// Fitur: Situs proyek
// connect with ../Services/AgentIde/Projects.php, ../Services/AgentIde/FileExplorerService.php
// connect with ../../routes/web.php, ../../resources/js/pages/Projects.vue, ../../resources/js/components/agent-ide/HeaderNav.vue

namespace App\Http\Controllers;

use App\Services\AgentIde\FileExplorerService;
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
            return $this->runPhpFile($fullPath);
        }

        $mime = $this->files->mimeType($ext);
        abort_unless($mime !== null, 403, 'Tipe file ini tidak didukung untuk situs proyek.');

        return Response::file($fullPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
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

    /** Jalankan file PHP proyek dalam proses ini; error ditampilkan tanpa bocorkan stack trace. */
    private function runPhpFile(string $fullPath): HttpResponse
    {
        ob_start();

        try {
            include $fullPath;
        } catch (\Throwable $e) {
            ob_end_clean();
            report($e);

            $message = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
            $class = htmlspecialchars(get_class($e), ENT_QUOTES, 'UTF-8');

            return Response::make(
                '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>Galat</title></head>'
                .'<body style="font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;line-height:1.6">'
                .'<h1>Galat saat menjalankan situs</h1>'
                .'<p><code>'.$class.': '.$message.'</code></p>'
                .'<p>Periksa kembali kode <code>index.php</code> proyeknya, lalu muat ulang halaman ini.</p>'
                .'</body></html>',
                500,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            );
        }

        $html = (string) ob_get_clean();

        return Response::make($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
