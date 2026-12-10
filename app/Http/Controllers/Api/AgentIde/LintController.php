<?php

// Fitur: Linter kode IDE (PHPStan, ESLint, Stylelint, HTMLHint)
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/LintService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\LintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class LintController extends Controller
{
    public function __construct(private LintService $linter) {}

    public function tools(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'tools' => $this->linter->tools(),
        ]);
    }

    public function file(Request $request): JsonResponse
    {
        $path = (string) $request->input('path', '');
        if (trim($path) === '') {
            return response()->json(['success' => false, 'error' => 'Path file wajib diisi.'], 422);
        }

        $content = $request->has('content') ? (string) $request->input('content') : null;

        try {
            return response()->json([
                'success' => true,
                'diagnostics' => $this->linter->lintFile($path, $content),
                'tools' => $this->linter->tools(),
            ]);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'diagnostics' => [],
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    public function project(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'diagnostics' => $this->linter->lintProject(),
                'tools' => $this->linter->tools(),
            ]);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'diagnostics' => [],
                'error' => $e->getMessage(),
            ], 422);
        }
    }
}
