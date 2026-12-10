<?php

// Fitur: Interaksi Git proyek di IDE
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/GitService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\GitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;

class GitController extends Controller
{
    public function __construct(private GitService $git) {}

    public function status(): JsonResponse
    {
        return $this->guard(fn () => ['success' => true] + $this->git->status());
    }

    public function init(): JsonResponse
    {
        return $this->guard(fn () => ['success' => true] + $this->git->init());
    }

    public function stage(Request $request): JsonResponse
    {
        $all = $request->boolean('all', false);
        $path = $request->input('path');

        return $this->guard(fn () => ['success' => true] + $this->git->stage(is_string($path) ? $path : null, $all));
    }

    public function unstage(Request $request): JsonResponse
    {
        $all = $request->boolean('all', false);
        $path = $request->input('path');

        return $this->guard(fn () => ['success' => true] + $this->git->unstage(is_string($path) ? $path : null, $all));
    }

    public function discard(Request $request): JsonResponse
    {
        $path = (string) $request->input('path', '');
        if (trim($path) === '') {
            return response()->json(['success' => false, 'error' => 'Path file wajib diisi.'], 422);
        }

        return $this->guard(fn () => ['success' => true] + $this->git->discard($path));
    }

    public function commit(Request $request): JsonResponse
    {
        $message = (string) $request->input('message', '');
        $stageAll = $request->boolean('stageAll', false);
        $user = $request->user();

        return $this->guard(fn () => ['success' => true] + $this->git->commit(
            $message,
            $user !== null ? $user->name : 'IDE User',
            $user !== null ? $user->email : 'ide@local.test',
            $stageAll,
        ));
    }

    public function diff(Request $request): JsonResponse
    {
        $path = (string) $request->input('path', '');
        $staged = $request->boolean('staged', false);

        if (trim($path) === '') {
            return response()->json(['success' => false, 'error' => 'Path file wajib diisi.'], 422);
        }

        return $this->guard(fn () => ['success' => true] + $this->git->diff($path, $staged));
    }

    public function branch(Request $request): JsonResponse
    {
        $action = (string) $request->input('action', 'checkout');
        $branch = (string) $request->input('branch', '');

        return $this->guard(fn () => ['success' => true] + $this->git->branch($action, $branch));
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     */
    private function guard(callable $callback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (ProcessFailedException $e) {
            $err = trim($e->getProcess()->getErrorOutput() ?: $e->getProcess()->getOutput());

            return response()->json([
                'success' => false,
                'error' => $err !== '' ? $err : 'Perintah Git gagal dijalankan.',
            ], 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 422);
        }
    }
}
