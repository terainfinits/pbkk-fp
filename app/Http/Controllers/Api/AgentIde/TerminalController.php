<?php
// Fitur: Terminal dan eksekusi kode
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/TerminalService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\TerminalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TerminalController extends Controller
{
    public function __construct(
        private readonly TerminalService $terminalService
    ) {}

    public function createSession(Request $request): JsonResponse
    {
        try {
            $session = $this->terminalService->createSession(
                $request->user()
            );

            return response()->json($session);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 503);
        }
    }
}
