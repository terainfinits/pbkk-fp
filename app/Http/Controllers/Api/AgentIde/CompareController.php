<?php
// Fitur: Mode bandingkan model
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/ModelComparisonService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\ModelComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CompareController extends Controller
{
    public function __construct(private ModelComparisonService $comparison)
    {
    }

    /**
     * Send the prompt to one model and return its answer with latency and
     * token usage. A provider failure is still a 200 with success=false, so
     * the compare view can show it on that model's card.
     */
    public function run(Request $request): JsonResponse
    {
        // PHP on Windows counts time spent waiting for the provider as execution time.
        set_time_limit(150);

        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(ModelComparisonService::PROVIDERS)],
            'model' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'prompt' => ['required', 'string', 'max:20000'],
        ]);

        $apiKey = trim($validated['apiKey'] ?? '');
        if ($apiKey === '' && $validated['provider'] === 'senopati') {
            $apiKey = trim((string) config('services.senopati.api_key', ''));
        }

        // Compare mode never falls back to local Ollama or the canned responder:
        // a model without a key is skipped, not faked.
        if ($apiKey === '') {
            return response()->json([
                'success' => false,
                'error' => 'API key untuk provider ini belum diisi.',
            ], 422);
        }

        return response()->json(
            $this->comparison->run($validated['provider'], $validated['model'], $apiKey, $validated['prompt'])
        );
    }
}
