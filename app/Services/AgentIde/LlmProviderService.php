<?php
// Fitur: Panel chat dan pengaturan model
// connect with ../../../config/services.php, ../../Http/Controllers/Api/AgentIde/ChatController.php

namespace App\Services\AgentIde;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Dispatches a prompt to whichever live LLM provider the user picked.
 * Each provider gets its own small, easy-to-audit method instead of one
 * giant switch statement full of inline HTTP calls.
 */
class LlmProviderService
{
    /**
     * `usage` holds the token counts the provider reported; either side is
     * null when the provider did not send it. `$temperature` overrides each
     * provider's default sampling temperature (null keeps the default).
     *
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    public function dispatch(string $provider, string $model, string $apiKey, string $systemContext, string $prompt, array $history = [], ?float $temperature = null): array
    {
        return match (strtolower($provider)) {
            'gemini' => $this->callGemini($model, $apiKey, $systemContext, $prompt, $temperature),
            'claude' => $this->callClaude($model, $apiKey, $systemContext, $prompt, $temperature),
            'moonshot', 'kimi' => $this->callMoonshot($model, $apiKey, $systemContext, $prompt, $temperature),
            'gpt', 'openai', 'deepseek' => $this->callOpenAiCompatible($provider, $model, $apiKey, $systemContext, $prompt, $temperature),
            'ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud' => $this->callOllama($model, $apiKey, $systemContext, $prompt, $temperature),
            'senopati' => $this->callSenopati($model, $apiKey, $systemContext, $prompt, $temperature),
            default => ['success' => false, 'error' => "Unknown provider: {$provider}"],
        };
    }

    private function callGemini(string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $effectiveModel = $model ?: 'gemini-3.6-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$effectiveModel}:generateContent?key={$apiKey}";

        $payload = [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $systemContext . "\n\nUser Request: " . $prompt]],
            ]],
        ];
        if ($temperature !== null) {
            $payload['generationConfig'] = ['temperature' => $temperature];
        }

        $response = Http::timeout(60)->post($url, $payload);

        if ($response->successful()) {
            $text = $response->json('candidates.0.content.parts.0.text', '');
            return $text !== ''
                ? ['success' => true, 'text' => $text, 'usage' => $this->usage($response, 'usageMetadata.promptTokenCount', 'usageMetadata.candidatesTokenCount')]
                : ['success' => false, 'error' => 'Gemini API returned an empty text response.'];
        }

        return ['success' => false, 'error' => "Gemini API Error ({$response->status()}): " . $this->extractError($response)];
    }

    private function callClaude(string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $response = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ])->timeout(60)->post('https://api.anthropic.com/v1/messages', array_filter([
            'model' => $model ?: 'claude-3-5-sonnet-20241022',
            'max_tokens' => 4096,
            'system' => $systemContext,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'temperature' => $temperature,
        ], fn ($value) => $value !== null));

        if ($response->successful()) {
            return ['success' => true, 'text' => $response->json('content.0.text', ''), 'usage' => $this->usage($response, 'usage.input_tokens', 'usage.output_tokens')];
        }

        return ['success' => false, 'error' => "Claude API Error ({$response->status()}): " . $this->extractError($response)];
    }

    private function callMoonshot(string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(60)->post('https://api.moonshot.cn/v1/chat/completions', [
            'model' => $model ?: 'moonshot-v1-8k',
            'messages' => [
                ['role' => 'system', 'content' => $systemContext],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => $temperature ?? 0.3,
        ]);

        if ($response->successful()) {
            return ['success' => true, 'text' => $response->json('choices.0.message.content', ''), 'usage' => $this->openAiUsage($response)];
        }

        return ['success' => false, 'error' => "Kimi API Error ({$response->status()}): " . $this->extractError($response)];
    }

    private function callOpenAiCompatible(string $provider, string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $baseUrl = $provider === 'deepseek'
            ? 'https://api.deepseek.com/v1/chat/completions'
            : 'https://api.openai.com/v1/chat/completions';

        $effectiveModel = $model ?: 'gpt-4o';
        $payload = [
            'model' => $effectiveModel,
            'messages' => [
                ['role' => 'system', 'content' => $systemContext],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];
        // OpenAI reasoning models (o1, o3, o4-mini, gpt-5…) reject any temperature but the default.
        if ($provider === 'deepseek' || !preg_match('/^(o\d|gpt-5)/i', $effectiveModel)) {
            $payload['temperature'] = $temperature ?? 0.3;
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(60)->post($baseUrl, $payload);

        if ($response->successful()) {
            return ['success' => true, 'text' => $response->json('choices.0.message.content', ''), 'usage' => $this->openAiUsage($response)];
        }

        return ['success' => false, 'error' => ucfirst($provider) . " API Error ({$response->status()}): " . $this->extractError($response)];
    }

    private function callOllama(string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $effectiveModel = $model ?: 'kimi-k2.6';
        $messages = [
            ['role' => 'system', 'content' => $systemContext],
            ['role' => 'user', 'content' => $prompt],
        ];
        $payload = ['model' => $effectiveModel, 'messages' => $messages, 'stream' => false];
        if ($temperature !== null) {
            $payload['options'] = ['temperature' => $temperature];
        }

        if (!empty($apiKey)) {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(90)->post('https://ollama.com/api/chat', $payload);

            if ($response->successful()) {
                $text = $response->json('message.content') ?? $response->json('response') ?? $response->json('choices.0.message.content') ?? '';
                return $text !== ''
                    ? ['success' => true, 'text' => $text, 'usage' => $this->usage($response, 'prompt_eval_count', 'eval_count')]
                    : ['success' => false, 'error' => 'Ollama Cloud API returned an empty text response.'];
            }

            return ['success' => false, 'error' => "Ollama Cloud API Error ({$response->status()}): " . $this->extractError($response)];
        }

        // No API key: fall back to a local Ollama instance if one is running.
        $localResponse = Http::timeout(60)->post('http://localhost:11434/api/chat', $payload);

        if ($localResponse->successful()) {
            $text = $localResponse->json('message.content') ?? $localResponse->json('response') ?? '';
            if ($text !== '') {
                return ['success' => true, 'text' => $text, 'usage' => $this->usage($localResponse, 'prompt_eval_count', 'eval_count')];
            }
        }

        return ['success' => false, 'error' => 'Ollama API key is missing for Ollama Cloud, and local Ollama server is not running on localhost:11434.'];
    }

    /**
     * Senopati ITS LLM Gateway (OpenAI-compatible chat completions endpoint).
     * Default model: qwen3:14b
     * Base URL configurable via env SENOPATI_BASE_URL (defaults to ITS gateway).
     * DNS may fail externally; env override allows private/proxy endpoints.
     */
    private function callSenopati(string $model, string $apiKey, string $systemContext, string $prompt, ?float $temperature = null): array
    {
        $effectiveModel = $model ?: 'qwen3:14b';
        $baseUrl = config('services.senopati.base_url');
        $endpoint = config('services.senopati.endpoint') ?: rtrim($baseUrl, '/') . '/llm-gateway/v1/chat/completions';

        $started = hrtime(true);
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->connectTimeout(10)->timeout(120)->post($endpoint, array_filter([
                'model' => $effectiveModel,
                'messages' => [
                    ['role' => 'system', 'content' => $systemContext],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => $temperature,
            ], fn ($value) => $value !== null));
        } catch (ConnectionException $e) {
            \Illuminate\Support\Facades\Log::warning('Senopati chat', [
                'error' => \App\Services\SenopatiConnection::describe($e),
                'duration_ms' => (int) ((hrtime(true)-$started)/1e6),
            ]);
            return [
                'success' => false,
                'network_error' => true,
                'error' => \App\Services\SenopatiConnection::describe($e),
            ];
        }

        \Illuminate\Support\Facades\Log::info('Senopati chat', [
            'http_status' => $response->status(), 'duration_ms' => (int) ((hrtime(true)-$started)/1e6),
        ]);
        if ($response->successful()) {
            $text = $response->json('choices.0.message.content', '');
            return $text !== ''
                ? ['success' => true, 'text' => $text, 'usage' => $this->openAiUsage($response)]
                : ['success' => false, 'error' => 'Senopati API returned an empty text response.'];
        }

        return ['success' => false, 'error' => "Senopati API Error ({$response->status()}): " . $this->extractError($response)];
    }

    /**
     * @return array{input: ?int, output: ?int}
     */
    private function openAiUsage(Response $response): array
    {
        return $this->usage($response, 'usage.prompt_tokens', 'usage.completion_tokens');
    }

    /**
     * @return array{input: ?int, output: ?int}
     */
    private function usage(Response $response, string $inputPath, string $outputPath): array
    {
        $count = static fn (mixed $value): ?int => is_numeric($value) ? max(0, (int) $value) : null;

        return [
            'input' => $count($response->json($inputPath)),
            'output' => $count($response->json($outputPath)),
        ];
    }

    private function extractError($response): string
    {
        $json = $response->json();
        return $json['error']['message'] ?? $json['error'] ?? $response->body();
    }
}
