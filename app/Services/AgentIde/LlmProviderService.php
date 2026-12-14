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
            'gemini' => $this->callGemini($model, $apiKey, $systemContext, $prompt, $history, $temperature),
            'claude' => $this->callClaude($model, $apiKey, $systemContext, $prompt, $temperature),
            'moonshot', 'kimi' => $this->callMoonshot($model, $apiKey, $systemContext, $prompt, $temperature),
            'gpt', 'openai', 'deepseek' => $this->callOpenAiCompatible($provider, $model, $apiKey, $systemContext, $prompt, $temperature),
            'ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud' => $this->callOllama($model, $apiKey, $systemContext, $prompt, $temperature),
            'senopati' => $this->callSenopati($model, $apiKey, $systemContext, $prompt, $temperature),
            default => ['success' => false, 'error' => "Unknown provider: {$provider}"],
        };
    }

    private function callGemini(string $model, string $apiKey, string $systemContext, string $prompt, array $history = [], ?float $temperature = null): array
    {
        $effectiveModel = $model ?: 'gemini-3.6-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$effectiveModel}:generateContent?key={$apiKey}";

        $payload = [
            'contents' => $this->buildGeminiContents($systemContext, $prompt, $history),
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

    /**
     * Probe provider connectivity and list available models when supported.
     *
     * @return array{
     *     success: bool,
     *     category: 'ok'|'auth'|'model_missing'|'network'|'provider',
     *     httpStatus: ?int,
     *     message: string,
     *     models: list<string>,
     *     latencyMs: int
     * }
     */
    public function probe(string $provider, string $apiKey, ?string $model = null): array
    {
        $started = hrtime(true);
        $elapsed = static fn (): int => (int) round((hrtime(true) - $started) / 1e6);
        $norm = strtolower(trim($provider));
        $key = trim($apiKey);

        if ($norm === 'senopati' && $key === '') {
            $key = trim((string) config('services.senopati.api_key', ''));
        }

        if ($key === '' && ! in_array($norm, ['ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud'], true)) {
            return [
                'success' => false,
                'category' => 'auth',
                'httpStatus' => null,
                'message' => 'API Key belum diisi.',
                'models' => [],
                'latencyMs' => $elapsed(),
            ];
        }

        try {
            $response = match ($norm) {
                'gemini' => Http::connectTimeout(8)->timeout(15)->get(
                    'https://generativelanguage.googleapis.com/v1beta/models?key='.urlencode($key)
                ),
                'claude' => Http::withHeaders([
                    'x-api-key' => $key,
                    'anthropic-version' => '2023-06-01',
                ])->connectTimeout(8)->timeout(15)->get('https://api.anthropic.com/v1/models'),
                'gpt', 'openai' => Http::withToken($key)->connectTimeout(8)->timeout(15)->get('https://api.openai.com/v1/models'),
                'deepseek' => Http::withToken($key)->connectTimeout(8)->timeout(15)->get('https://api.deepseek.com/v1/models'),
                'kimi', 'moonshot' => Http::withToken($key)->connectTimeout(8)->timeout(15)->get('https://api.moonshot.cn/v1/models'),
                'ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud' => $key !== ''
                    ? Http::withToken($key)->connectTimeout(8)->timeout(15)->get('https://ollama.com/api/tags')
                    : Http::connectTimeout(5)->timeout(10)->get(rtrim((string) config('chat_ai.ollama_url', 'http://localhost:11434'), '/').'/api/tags'),
                'senopati' => Http::withToken($key)->connectTimeout(8)->timeout(15)->get($this->senopatiModelsEndpoint()),
                default => null,
            };
        } catch (ConnectionException $e) {
            return [
                'success' => false,
                'category' => 'network',
                'httpStatus' => null,
                'message' => $norm === 'senopati'
                    ? \App\Services\SenopatiConnection::describe($e)
                    : 'Tidak dapat terhubung ke server provider (timeout / masalah jaringan).',
                'models' => [],
                'latencyMs' => $elapsed(),
            ];
        }

        if ($response === null) {
            return [
                'success' => false,
                'category' => 'provider',
                'httpStatus' => null,
                'message' => "Provider tidak dikenal: {$provider}",
                'models' => [],
                'latencyMs' => $elapsed(),
            ];
        }

        $status = $response->status();
        if (! $response->successful()) {
            $detail = trim($this->extractError($response));
            $category = match (true) {
                in_array($status, [401, 403], true) => 'auth',
                $status === 404 => 'model_missing',
                default => 'provider',
            };
            $friendly = match ($category) {
                'auth' => "API Key ditolak oleh provider (HTTP {$status}).",
                'model_missing' => "Endpoint atau model tidak ditemukan (HTTP {$status}).",
                default => "Provider mengembalikan HTTP {$status}.",
            };

            return [
                'success' => false,
                'category' => $category,
                'httpStatus' => $status,
                'message' => $detail !== '' ? $friendly.' '.mb_substr($detail, 0, 180) : $friendly,
                'models' => [],
                'latencyMs' => $elapsed(),
            ];
        }

        $models = $this->extractModelIds($norm, $response);
        if ($models === [] && $norm === 'senopati') {
            return [
                'success' => false,
                'category' => 'model_missing',
                'httpStatus' => $status,
                'message' => 'Koneksi & API Key valid, tetapi server Senopati mengembalikan daftar model kosong.',
                'models' => [],
                'latencyMs' => $elapsed(),
            ];
        }

        if ($model !== null && trim($model) !== '' && $models !== [] && ! in_array(trim($model), $models, true)) {
            return [
                'success' => true,
                'category' => 'model_missing',
                'httpStatus' => $status,
                'message' => "Terhubung (".count($models)." model tersedia), tetapi model '{$model}' tidak ada dalam daftar.",
                'models' => array_slice($models, 0, 40),
                'latencyMs' => $elapsed(),
            ];
        }

        return [
            'success' => true,
            'category' => 'ok',
            'httpStatus' => $status,
            'message' => $models !== []
                ? 'Koneksi berhasil. '.count($models).' model terdeteksi.'
                : 'Koneksi berhasil.',
            'models' => array_slice($models, 0, 40),
            'latencyMs' => $elapsed(),
        ];
    }

    /**
     * Stream tokens from the selected provider via `$onDelta(string $chunk)`.
     * Falls back seamlessly if the upstream response is standard JSON.
     *
     * @param  callable(string): void  $onDelta
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    public function stream(
        string $provider,
        string $model,
        string $apiKey,
        string $systemContext,
        string $prompt,
        callable $onDelta,
        array $history = [],
        ?float $temperature = null,
    ): array {
        $norm = strtolower(trim($provider));
        $messages = $this->buildMessages($systemContext, $prompt, $history);

        try {
            return match ($norm) {
                'gpt', 'openai', 'deepseek', 'moonshot', 'kimi', 'senopati' => $this->streamOpenAiCompatible($norm, $model, $apiKey, $messages, $onDelta, $temperature),
                'ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud' => $this->streamOllama($model, $apiKey, $messages, $onDelta, $temperature),
                'gemini' => $this->streamGemini($model, $apiKey, $systemContext, $prompt, $history, $onDelta, $temperature),
                default => $this->dispatchAndEmit($provider, $model, $apiKey, $systemContext, $prompt, $onDelta, $history, $temperature),
            };
        } catch (ConnectionException $e) {
            return [
                'success' => false,
                'network_error' => true,
                'error' => $norm === 'senopati'
                    ? \App\Services\SenopatiConnection::describe($e)
                    : 'Gagal terhubung ke server provider.',
            ];
        }
    }

    /**
     * @param  callable(string): void  $onDelta
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    private function dispatchAndEmit(
        string $provider,
        string $model,
        string $apiKey,
        string $systemContext,
        string $prompt,
        callable $onDelta,
        array $history,
        ?float $temperature,
    ): array {
        $result = $this->dispatch($provider, $model, $apiKey, $systemContext, $prompt, $history, $temperature);
        if (! empty($result['success']) && isset($result['text']) && $result['text'] !== '') {
            $onDelta($result['text']);
        }

        return $result;
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  callable(string): void  $onDelta
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    private function streamOpenAiCompatible(
        string $provider,
        string $model,
        string $apiKey,
        array $messages,
        callable $onDelta,
        ?float $temperature,
    ): array {
        [$endpoint, $defaultModel] = match ($provider) {
            'deepseek' => ['https://api.deepseek.com/v1/chat/completions', 'deepseek-chat'],
            'moonshot', 'kimi' => ['https://api.moonshot.cn/v1/chat/completions', 'moonshot-v1-8k'],
            'senopati' => [$this->senopatiChatEndpoint(), 'qwen3:14b'],
            default => ['https://api.openai.com/v1/chat/completions', 'gpt-4o-mini'],
        };

        $effectiveModel = $model ?: $defaultModel;
        $payload = [
            'model' => $effectiveModel,
            'messages' => $messages,
            'stream' => true,
        ];
        if ($temperature !== null && ($provider !== 'gpt' && $provider !== 'openai' || ! preg_match('/^(o\d|gpt-5)/i', $effectiveModel))) {
            $payload['temperature'] = $temperature;
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
            'Accept' => 'text/event-stream, application/json',
        ])->connectTimeout(10)->timeout(120)->withOptions(['stream' => true])->post($endpoint, $payload);

        if (! $response->successful()) {
            return ['success' => false, 'error' => ucfirst($provider)." API Error ({$response->status()}): ".$this->extractError($response)];
        }

        $contentType = strtolower((string) $response->header('Content-Type'));
        if (str_contains($contentType, 'application/json') && ! str_contains($contentType, 'event-stream')) {
            $text = (string) $response->json('choices.0.message.content', '');
            if ($text !== '') {
                $onDelta($text);

                return ['success' => true, 'text' => $text, 'usage' => $this->openAiUsage($response)];
            }

            return ['success' => false, 'error' => ucfirst($provider).' API returned an empty text response.'];
        }

        $full = '';
        $usage = ['input' => null, 'output' => null];
        $this->consumeLines($response, function (string $line) use (&$full, &$usage, $onDelta): void {
            $trimmed = trim($line);
            if (! str_starts_with($trimmed, 'data:')) {
                return;
            }
            $raw = trim(substr($trimmed, 5));
            if ($raw === '' || $raw === '[DONE]') {
                return;
            }
            $json = json_decode($raw, true);
            if (! is_array($json)) {
                return;
            }
            $delta = $json['choices'][0]['delta']['content'] ?? $json['choices'][0]['message']['content'] ?? '';
            if (is_string($delta) && $delta !== '') {
                $full .= $delta;
                $onDelta($delta);
            }
            if (isset($json['usage']) && is_array($json['usage'])) {
                $usage = [
                    'input' => is_numeric($json['usage']['prompt_tokens'] ?? null) ? (int) $json['usage']['prompt_tokens'] : $usage['input'],
                    'output' => is_numeric($json['usage']['completion_tokens'] ?? null) ? (int) $json['usage']['completion_tokens'] : $usage['output'],
                ];
            }
        });

        return $full !== ''
            ? ['success' => true, 'text' => $full, 'usage' => $usage]
            : ['success' => false, 'error' => ucfirst($provider).' API returned an empty streamed response.'];
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  callable(string): void  $onDelta
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    private function streamOllama(string $model, string $apiKey, array $messages, callable $onDelta, ?float $temperature): array
    {
        $effectiveModel = $model ?: 'gemma4:e4b';
        $payload = ['model' => $effectiveModel, 'messages' => $messages, 'stream' => true];
        if ($temperature !== null) {
            $payload['options'] = ['temperature' => $temperature];
        }

        $url = $apiKey !== ''
            ? 'https://ollama.com/api/chat'
            : rtrim((string) config('chat_ai.ollama_url', 'http://localhost:11434'), '/').'/api/chat';

        $pending = Http::connectTimeout(8)->timeout(120)->withOptions(['stream' => true]);
        if ($apiKey !== '') {
            $pending = $pending->withToken($apiKey);
        }

        $response = $pending->post($url, $payload);
        if (! $response->successful()) {
            return ['success' => false, 'error' => "Ollama API Error ({$response->status()}): ".$this->extractError($response)];
        }

        $full = '';
        $usage = ['input' => null, 'output' => null];
        $this->consumeLines($response, function (string $line) use (&$full, &$usage, $onDelta): void {
            $trimmed = trim($line);
            if ($trimmed === '') {
                return;
            }
            $json = json_decode($trimmed, true);
            if (! is_array($json)) {
                return;
            }
            $delta = $json['message']['content'] ?? $json['response'] ?? '';
            if (is_string($delta) && $delta !== '') {
                $full .= $delta;
                $onDelta($delta);
            }
            if (is_numeric($json['prompt_eval_count'] ?? null)) {
                $usage['input'] = (int) $json['prompt_eval_count'];
            }
            if (is_numeric($json['eval_count'] ?? null)) {
                $usage['output'] = (int) $json['eval_count'];
            }
        });

        return $full !== ''
            ? ['success' => true, 'text' => $full, 'usage' => $usage]
            : ['success' => false, 'error' => 'Ollama returned an empty streamed response.'];
    }

    /**
     * @param  callable(string): void  $onDelta
     * @return array{success: bool, text?: string, usage?: array{input: ?int, output: ?int}, error?: string, network_error?: bool}
     */
    private function streamGemini(string $model, string $apiKey, string $systemContext, string $prompt, array $history = [], ?callable $onDelta = null, ?float $temperature = null): array
    {
        $effectiveModel = $model ?: 'gemini-3.6-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$effectiveModel}:streamGenerateContent?alt=sse&key=".urlencode($apiKey);

        $payload = [
            'contents' => $this->buildGeminiContents($systemContext, $prompt, $history),
        ];
        if ($temperature !== null) {
            $payload['generationConfig'] = ['temperature' => $temperature];
        }

        $response = Http::connectTimeout(10)->timeout(120)->withOptions(['stream' => true])->post($url, $payload);
        if (! $response->successful()) {
            return ['success' => false, 'error' => "Gemini API Error ({$response->status()}): ".$this->extractError($response)];
        }

        $full = '';
        $usage = ['input' => null, 'output' => null];
        $this->consumeLines($response, function (string $line) use (&$full, &$usage, $onDelta): void {
            $trimmed = trim($line);
            if (! str_starts_with($trimmed, 'data:')) {
                return;
            }
            $json = json_decode(trim(substr($trimmed, 5)), true);
            if (! is_array($json)) {
                return;
            }
            $delta = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
            if (is_string($delta) && $delta !== '') {
                $full .= $delta;
                $onDelta($delta);
            }
            if (isset($json['usageMetadata']) && is_array($json['usageMetadata'])) {
                if (is_numeric($json['usageMetadata']['promptTokenCount'] ?? null)) {
                    $usage['input'] = (int) $json['usageMetadata']['promptTokenCount'];
                }
                if (is_numeric($json['usageMetadata']['candidatesTokenCount'] ?? null)) {
                    $usage['output'] = (int) $json['usageMetadata']['candidatesTokenCount'];
                }
            }
        });

        return $full !== ''
            ? ['success' => true, 'text' => $full, 'usage' => $usage]
            : ['success' => false, 'error' => 'Gemini API returned an empty streamed response.'];
    }

    /**
     * @param  callable(string): void  $onLine
     */
    private function consumeLines(Response $response, callable $onLine): void
    {
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        while (! $body->eof()) {
            $chunk = $body->read(1024);
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $nl);
                $buffer = substr($buffer, $nl + 1);
                $onLine($line);
            }
        }

        if ($buffer !== '') {
            $onLine($buffer);
        }
    }

    /**
     * @return list<array{role: string, parts: list<array{text: string}>}>
     */
    private function buildGeminiContents(string $systemContext, string $prompt, array $history): array
    {
        $contents = [];
        foreach ($history as $item) {
            if (! is_array($item)) {
                continue;
            }
            $role = match ($item['role'] ?? '') {
                'assistant' => 'model',
                'user' => 'user',
                default => null,
            };
            $content = is_string($item['content'] ?? null) ? trim($item['content']) : '';
            if ($role !== null && $content !== '') {
                $contents[] = ['role' => $role, 'parts' => [['text' => $content]]];
            }
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $systemContext."\n\nUser Request: ". $prompt]]];

        return $contents;
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function buildMessages(string $systemContext, string $prompt, array $history): array
    {
        $messages = [['role' => 'system', 'content' => $systemContext]];
        foreach ($history as $item) {
            if (! is_array($item)) {
                continue;
            }
            $role = in_array($item['role'] ?? '', ['user', 'assistant'], true) ? $item['role'] : null;
            $content = is_string($item['content'] ?? null) ? trim($item['content']) : '';
            if ($role !== null && $content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        return $messages;
    }

    private function senopatiChatEndpoint(): string
    {
        $baseUrl = (string) config('services.senopati.base_url', 'https://senopati.lab-alpro.com');

        return (string) (config('services.senopati.endpoint') ?: rtrim($baseUrl, '/').'/llm-gateway/v1/chat/completions');
    }

    private function senopatiModelsEndpoint(): string
    {
        $endpoint = $this->senopatiChatEndpoint();
        if (str_ends_with($endpoint, '/chat/completions')) {
            return substr($endpoint, 0, -strlen('/chat/completions')).'/models';
        }
        $baseUrl = (string) config('services.senopati.base_url', 'https://senopati.lab-alpro.com');

        return rtrim($baseUrl, '/').'/llm-gateway/v1/models';
    }

    /**
     * @return list<string>
     */
    private function extractModelIds(string $provider, Response $response): array
    {
        $json = $response->json();
        if (! is_array($json)) {
            return [];
        }

        if ($provider === 'gemini' && isset($json['models']) && is_array($json['models'])) {
            $out = [];
            foreach ($json['models'] as $item) {
                $name = is_array($item) ? (string) ($item['name'] ?? '') : '';
                if ($name !== '') {
                    $out[] = preg_replace('/^models\//', '', $name) ?? $name;
                }
            }

            return array_values(array_unique($out));
        }

        if (in_array($provider, ['ollama', 'ollama_cloud', 'ollama-cloud', 'ollamacloud'], true) && isset($json['models']) && is_array($json['models'])) {
            $out = [];
            foreach ($json['models'] as $item) {
                $name = is_array($item) ? (string) ($item['name'] ?? $item['model'] ?? '') : '';
                if ($name !== '') {
                    $out[] = $name;
                }
            }

            return array_values(array_unique($out));
        }

        if (isset($json['data']) && is_array($json['data'])) {
            $out = [];
            foreach ($json['data'] as $item) {
                $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
                if ($id !== '') {
                    $out[] = $id;
                }
            }

            return array_values(array_unique($out));
        }

        return [];
    }

    private function extractError($response): string
    {
        $json = $response->json();
        return $json['error']['message'] ?? $json['error'] ?? $response->body();
    }
}
