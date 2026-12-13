<?php
// Fitur: Panel chat dan pengaturan model
// connect with ../../../../../config/services.php, ../../../../../routes/web.php, ../../../../Models/ChatMessage.php
// connect with ../../../../Models/ChatSession.php, ../../../../Services/AgentIde/AgentContextBuilder.php, ../../../../Services/AgentIde/AgentResponseFormatter.php
// connect with ../../../../Services/AgentIde/FallbackAgentResponder.php, ../../../../Services/AgentIde/LlmProviderService.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Models\ChatSession;
use App\Services\AgentIde\AgentContextBuilder;
use App\Services\AgentIde\AgentResponseFormatter;
use App\Services\AgentIde\FallbackAgentResponder;
use App\Services\AgentIde\LlmProviderService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    private const MAX_CURRENT_CODE_BYTES = 1048576;

    public function __construct(
        private AgentContextBuilder $contextBuilder,
        private LlmProviderService $llm,
        private AgentResponseFormatter $formatter,
        private FallbackAgentResponder $fallback,
    ) {
    }

    /**
     * Connect to the chosen LLM provider (or fall back to the built-in
     * canned engine when no API key is present) and return a structured
     * agentic response for the chatbot UI, storing conversation in database.
     */
    public function prompt(Request $request)
    {
        // PHP on Windows counts time spent waiting for the provider as execution time.
        set_time_limit(150);
        $validated = $request->validate([
            'provider' => ['sometimes', 'nullable', 'string', 'max:80'],
            'model' => ['sometimes', 'nullable', 'string', 'max:200'],
            'apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'prompt' => ['required', 'string', 'max:20000'],
            'targetDirectory' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'targetFile' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'currentCode' => ['bail', 'sometimes', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::MAX_CURRENT_CODE_BYTES) {
                    $fail('Current code must not exceed 1 MiB.');
                }
            }],
            'history' => ['bail', 'sometimes', 'array', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                if (!is_array($value)) {
                    return;
                }
                $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
                if ($encoded === false || strlen($encoded) > 163840) {
                    $fail('Ukuran total riwayat chat maksimal 160 KiB.');
                    return;
                }
                foreach ($value as $message) {
                    if (!is_array($message)
                        || !is_string($message['role'] ?? null)
                        || mb_strlen($message['role']) > 40
                        || !is_string($message['content'] ?? null)
                        || mb_strlen($message['content']) > 8000) {
                        $fail('Riwayat harus berisi pesan dengan role dan isi teks; isi maksimal 8.000 karakter.');
                        return;
                    }
                }
            }],
            'sessionId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'session_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $provider = $validated['provider'] ?? 'ollama_cloud';
        $model = $validated['model'] ?? 'kimi-k2.7-code';
        $prompt = $validated['prompt'];
        $apiKey = $validated['apiKey'] ?? '';
        $targetDirectory = $validated['targetDirectory'] ?? '';
        $targetFile = $validated['targetFile'] ?? '';
        $currentCode = $validated['currentCode'] ?? '';
        $history = $validated['history'] ?? [];
        $sessionId = $validated['sessionId'] ?? $validated['session_id'] ?? null;

        if (empty(trim($prompt))) {
            return response()->json(['success' => false, 'error' => 'Prompt cannot be empty'], 400);
        }

        // default API key for Senopati (env config only, no hardcoded secrets)
        if (empty($apiKey) && $provider === 'senopati') {
            $apiKey = config('services.senopati.api_key', '');
        }

        $files = app(\App\Services\AgentIde\FileExplorerService::class);
        $files->safeNewPath($targetFile ?? '');
        if ($targetFile && !$request->has('currentCode')) {
            $currentCode = $files->readFile($targetFile)['content'] ?? '';
        }
        $files->safeNewPath($targetDirectory ?? '');

        // 1. Resolve or create chat session
        $session = null;
        if ($sessionId) {
            $session = ChatSession::where('user_id', $request->user()->id)->where('workspace_id', app(\App\Services\AgentIde\Projects::class)->current()?->id)->find($sessionId);
        }

        if ($sessionId && !$session) {
            return response()->json(['success' => false, 'error' => 'Chat session not found.'], 404);
        }

        if (!$session) {
            $title = Str::limit(trim($prompt), 35, '...');
            $session = ChatSession::create([
                'workspace_id' => app(\App\Services\AgentIde\Projects::class)->current()?->id,
                'user_id' => $request->user()->id,
                'title' => $title,
                'provider' => $provider,
                'model' => $model,
            ]);
        } else {
            $session->update([
                'provider' => $provider,
                'model' => $model,
            ]);
            $session->touch();
        }

        // 2. Persist user message
        $session->messages()->create([
            'role' => 'user',
            'content' => $prompt,
        ]);

        $systemContext = $this->contextBuilder->build($targetDirectory, $targetFile, $currentCode);

        try {
            $formatted = null;

            if (!empty($apiKey)) {
                $response = $this->llm->dispatch($provider, $model, $apiKey, $systemContext, $prompt, $history);

                if (!$response['success']) {
                    if (empty($response['network_error'])) {
                        return response()->json(['success' => false, 'error' => $response['error'] ?? 'Live API call failed'], 400);
                    }

                    $notice = $response['error'] . ' Jawaban generator lokal.';
                    $formatted = $this->fallback->generate($prompt, $provider, $model, $targetFile, $targetDirectory, $notice);
                    $formatted['fallbackNotice'] = $notice;
                } else {
                    $formatted = $this->formatter->format($response['text'], $provider, $model, $targetFile, $targetDirectory, $prompt);
                }
            } else {
                $formatted = $this->fallback->generate($prompt, $provider, $model, $targetFile, $targetDirectory);
                $formatted['fallbackNotice'] = 'Jawaban generator lokal.';
            }

            // 3. Persist assistant response
            if (!empty($formatted['success'])) {
                $session->messages()->create([
                    'role' => 'assistant',
                    'content' => $formatted['explanation'] ?? '',
                    'metadata' => [
                        'fallbackNotice' => $formatted['fallbackNotice'] ?? null,
                        'raw' => $formatted['raw'] ?? '',
                        'files' => $formatted['files'] ?? [],
                        'code' => $formatted['code'] ?? null,
                        'language' => $formatted['language'] ?? null,
                        'targetPath' => $formatted['targetPath'] ?? null,
                        'steps' => $formatted['steps'] ?? [],
                    ],
                ]);
            }

            $formatted['sessionId'] = $session->id;
            $formatted['sessionTitle'] = $session->title;

            return response()->json($formatted);
        } catch (\Throwable $e) {
            Log::error('Agent prompt error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Agent processing failed. Please try again.',
            ], 500);
        }
    }

    /**
     * Test provider API key connectivity and discover available models.
     */
    public function testConnection(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'max:80'],
            'apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'model' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $result = $this->llm->probe(
            (string) $validated['provider'],
            (string) ($validated['apiKey'] ?? ''),
            isset($validated['model']) ? (string) $validated['model'] : null,
        );

        return response()->json($result);
    }

}
