<?php
// Fitur: Terminal dan eksekusi kode
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/FileExplorerService.php, ../../../../Services/AgentIde/KernelRunnerService.php
// connect with ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\FileExplorerService;
use App\Services\AgentIde\KernelRunnerService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class KernelController extends Controller {
    public function __construct(
        private KernelRunnerService $kernels,
        private FileExplorerService $files,
    ) {
    }

    public function index() {
        return response()->json([
            'success' => true,
            'kernels' => $this->kernels->detectKernels(),
        ]);
    }

    public function run(Request $request) {
        if (is_string($request->input('language'))) {
            $request->merge(['language' => strtolower($request->input('language'))]);
        }

        $data = $request->validate([
            'code' => ['bail', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > KernelRunnerService::MAX_CODE_BYTES) {
                    $fail('Ukuran kode maksimal 1 MiB.');
                }
            }],
            'language' => ['bail', 'required', 'string', Rule::in($this->kernels->supportedLanguages())],
            'path' => ['bail', 'nullable', 'string', 'max:1024'],
        ]);

        $result = $this->kernels->run(
            $data['code'] ?? '',
            strtolower($data['language']),
            $data['path'] ?? '',
            $this->files->basePath(),
        );

        if (!$result['ok']) {
            return response()->json(['success' => false, 'error' => $result['error']], 400);
        }

        unset($result['ok']);

        return response()->json(['success' => true] + $result);
    }
}
