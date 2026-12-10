<?php
// Fitur: Mode bandingkan model
// connect with ../../../../../routes/web.php, ../../../../Services/AgentIde/ModelComparisonService.php, ../../../../Services/AgentIde/AnswerJudgeService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Services\AgentIde\AnswerJudgeService;
use App\Services\AgentIde\ModelComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CompareController extends Controller
{
    private const MODEL_RULE = ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._:\/-]+$/'];

    public function __construct(
        private ModelComparisonService $comparison,
        private AnswerJudgeService $judge,
    ) {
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
            'model' => self::MODEL_RULE,
            'apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'prompt' => ['required', 'string', 'max:20000'],
        ]);

        // Compare mode never falls back to local Ollama or the canned responder:
        // a model without a key is skipped, not faked.
        $apiKey = $this->resolveApiKey($validated['provider'], $validated['apiKey'] ?? null);
        if ($apiKey === '') {
            return $this->missingKey();
        }

        return response()->json(
            $this->comparison->run($validated['provider'], $validated['model'], $apiKey, $validated['prompt'])
        );
    }

    /**
     * Score the answers of one comparison with the chosen judge model. Ids are
     * echoed back with the scores but never shown to the judge.
     */
    public function judge(Request $request): JsonResponse
    {
        // Two grading passes, each possibly retried, run one after another.
        set_time_limit(300);

        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:20000'],
            'preset' => ['required', 'string', Rule::in(array_keys(AnswerJudgeService::PRESETS))],
            'judge' => ['required', 'array'],
            'judge.provider' => ['required', 'string', Rule::in(ModelComparisonService::PROVIDERS)],
            'judge.model' => self::MODEL_RULE,
            'judge.apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'answers' => ['required', 'array', 'min:1', 'max:6'],
            'answers.*.id' => ['required', 'string', 'max:300', 'distinct'],
            'answers.*.text' => ['required', 'string', 'max:100000'],
            'answers.*.latencyMs' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $apiKey = $this->resolveApiKey($validated['judge']['provider'], $validated['judge']['apiKey'] ?? null);
        if ($apiKey === '') {
            return $this->missingKey();
        }

        $answers = array_map(fn (array $answer) => [
            'id' => $answer['id'],
            'text' => $answer['text'],
            'latencyMs' => $answer['latencyMs'] ?? null,
        ], array_values($validated['answers']));

        return response()->json($this->judge->judge(
            $validated['prompt'],
            $answers,
            $validated['judge']['provider'],
            $validated['judge']['model'],
            $apiKey,
            $validated['preset'],
        ));
    }

    /** The browser's key, or for Senopati the server's key when the browser has none. */
    private function resolveApiKey(string $provider, ?string $apiKey): string
    {
        $apiKey = trim($apiKey ?? '');
        if ($apiKey === '' && $provider === 'senopati') {
            $apiKey = trim((string) config('services.senopati.api_key', ''));
        }

        return $apiKey;
    }

    private function missingKey(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'API key untuk provider ini belum diisi.',
        ], 422);
    }
}
