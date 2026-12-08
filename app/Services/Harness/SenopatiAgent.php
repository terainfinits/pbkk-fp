<?php
// Fitur: Harness tugas coding
// connect with ../../../config/chat_ai.php, ../../../config/services.php, ../../Jobs/RunCodingAgent.php

namespace App\Services\Harness;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SenopatiAgent
{
    private ?\Closure $recordBody = null;
    private string $provider = 'senopati';
    private ?string $model = null;
    private ?string $apiKey = null;

    public function configure(?string $provider = null, ?string $model = null, ?string $apiKey = null): self
    {
        $this->provider = $provider && trim($provider) !== '' ? strtolower(trim($provider)) : 'senopati';
        $this->model = $model && trim($model) !== '' ? trim($model) : null;
        $this->apiKey = $apiKey && trim($apiKey) !== '' ? trim($apiKey) : null;

        return $this;
    }

    public function activeApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function recordBodies(\Closure $record): void
    {
        $this->recordBody = $record;
    }

    public function next(array $messages, int $timeout): string
    {
        return match ($this->provider) {
            'gemini' => $this->nextGemini($messages, $timeout),
            'claude' => $this->nextClaude($messages, $timeout),
            'gpt', 'openai' => $this->nextOpenAiCompatible('OpenAI', 'https://api.openai.com/v1/chat/completions', $this->model ?: 'gpt-4o-mini', $messages, $timeout, true),
            'deepseek' => $this->nextOpenAiCompatible('DeepSeek', 'https://api.deepseek.com/v1/chat/completions', $this->model ?: 'deepseek-chat', $messages, $timeout, true),
            'kimi', 'moonshot' => $this->nextOpenAiCompatible('Moonshot Kimi', 'https://api.moonshot.cn/v1/chat/completions', $this->model ?: 'moonshot-v1-8k', $messages, $timeout, false),
            'ollama_cloud', 'ollama' => $this->nextOllama($messages, $timeout),
            default => $this->nextSenopati($messages, $timeout),
        };
    }

    private function nextSenopati(array $messages, int $timeout): string
    {
        $key = $this->apiKey ?: config('services.senopati.api_key');
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException('Isi SENOPATI_API_KEY pada environment server atau masukkan API Key Senopati di menu API Keys.');
        }
        $endpoint = config('services.senopati.endpoint')
            ?: rtrim(config('services.senopati.base_url'), '/').'/llm-gateway/v1/chat/completions';
        if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('SENOPATI_ENDPOINT harus memakai HTTPS.');
        }
        $payload = [
            'model' => $this->model ?: config('chat_ai.senopati_model'),
            'messages' => $messages,
            'stream' => false,
            'temperature' => 0,
            'response_format' => ['type' => 'json_object'],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->recordBody) ($this->recordBody)('request', $body, null);
        try {
            $response = Http::withToken($key)->connectTimeout(min(10, $timeout))->timeout($timeout)
                ->withoutRedirecting()->withBody($body, 'application/json')->post($endpoint);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable(\App\Services\SenopatiConnection::describe($e), 0, $e);
        }
        if ($this->recordBody) ($this->recordBody)('response', $response->body(), $response->status());
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderUnavailable('Senopati sedang sibuk atau gangguan (HTTP '.$response->status().').');
        }
        if (!$response->successful()) {
            throw new RuntimeException('Senopati mengembalikan HTTP '.$response->status().'. Periksa akses API dan model.');
        }
        $text = $response->json('choices.0.message.content');
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Senopati mengembalikan jawaban kosong atau format yang tidak sesuai.');
        }

        return $text;
    }

    private function nextOpenAiCompatible(string $label, string $endpoint, string $model, array $messages, int $timeout, bool $jsonMode): string
    {
        $key = $this->apiKey;
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException("Masukkan API Key {$label} di menu API Keys terlebih dahulu.");
        }
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => false,
        ];
        if (!str_starts_with($model, 'o1') && !str_starts_with($model, 'o3') && !str_starts_with($model, 'o4')) {
            $payload['temperature'] = 0;
        }
        if ($jsonMode && !str_starts_with($model, 'deepseek-reasoner')) {
            $payload['response_format'] = ['type' => 'json_object'];
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->recordBody) ($this->recordBody)('request', $body, null);
        try {
            $response = Http::withToken($key)->connectTimeout(min(10, $timeout))->timeout($timeout)
                ->withoutRedirecting()->withBody($body, 'application/json')->post($endpoint);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable("Koneksi ke {$label} gagal: ".$e->getMessage(), 0, $e);
        }
        if ($this->recordBody) ($this->recordBody)('response', $response->body(), $response->status());
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderUnavailable("{$label} sedang sibuk atau rate-limited (HTTP ".$response->status().').');
        }
        if (!$response->successful()) {
            $msg = $response->json('error.message') ?? $response->status();
            throw new RuntimeException("{$label} mengembalikan HTTP {$response->status()}: {$msg}");
        }
        $text = $response->json('choices.0.message.content');
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException("{$label} mengembalikan jawaban kosong.");
        }

        return $text;
    }

    private function nextGemini(array $messages, int $timeout): string
    {
        $key = $this->apiKey;
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException('Masukkan API Key Google Gemini di menu API Keys terlebih dahulu.');
        }
        $model = $this->model ?: 'gemini-3.5-flash-lite';
        $systemParts = [];
        $contents = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            $content = (string) ($m['content'] ?? '');
            if ($role === 'system') {
                $systemParts[] = $content;
                continue;
            }
            $geminiRole = $role === 'assistant' ? 'model' : 'user';
            if ($contents !== [] && $contents[array_key_last($contents)]['role'] === $geminiRole) {
                $contents[array_key_last($contents)]['parts'][0]['text'] .= "\n\n".$content;
            } else {
                $contents[] = ['role' => $geminiRole, 'parts' => [['text' => $content]]];
            }
        }
        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0,
                'responseMimeType' => 'application/json',
            ],
        ];
        if ($systemParts !== []) {
            $payload['systemInstruction'] = ['parts' => [['text' => implode("\n\n", $systemParts)]]];
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->recordBody) ($this->recordBody)('request', $body, null);
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->connectTimeout(min(10, $timeout))->timeout($timeout)
                ->withoutRedirecting()->withBody($body, 'application/json')->post($endpoint);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('Koneksi ke Google Gemini gagal: '.$e->getMessage(), 0, $e);
        }
        if ($this->recordBody) ($this->recordBody)('response', $response->body(), $response->status());
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderUnavailable('Google Gemini sedang sibuk atau rate-limited (HTTP '.$response->status().').');
        }
        if (!$response->successful()) {
            $msg = $response->json('error.message') ?? $response->status();
            throw new RuntimeException("Google Gemini mengembalikan HTTP {$response->status()}: {$msg}");
        }
        $text = $response->json('candidates.0.content.parts.0.text');
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Google Gemini mengembalikan jawaban kosong.');
        }

        return $text;
    }

    private function nextClaude(array $messages, int $timeout): string
    {
        $key = $this->apiKey;
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException('Masukkan API Key Anthropic Claude di menu API Keys terlebih dahulu.');
        }
        $model = $this->model ?: 'claude-sonnet-4-20250514';
        $systemParts = [];
        $claudeMessages = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            $content = (string) ($m['content'] ?? '');
            if ($role === 'system') {
                $systemParts[] = $content;
                continue;
            }
            $cRole = $role === 'assistant' ? 'assistant' : 'user';
            if ($claudeMessages !== [] && $claudeMessages[array_key_last($claudeMessages)]['role'] === $cRole) {
                $claudeMessages[array_key_last($claudeMessages)]['content'] .= "\n\n".$content;
            } else {
                $claudeMessages[] = ['role' => $cRole, 'content' => $content];
            }
        }
        $payload = [
            'model' => $model,
            'max_tokens' => 4096,
            'temperature' => 0,
            'messages' => $claudeMessages,
        ];
        if ($systemParts !== []) {
            $payload['system'] = implode("\n\n", $systemParts);
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->recordBody) ($this->recordBody)('request', $body, null);
        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ])->connectTimeout(min(10, $timeout))->timeout($timeout)
                ->withoutRedirecting()->withBody($body, 'application/json')->post('https://api.anthropic.com/v1/messages');
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('Koneksi ke Anthropic Claude gagal: '.$e->getMessage(), 0, $e);
        }
        if ($this->recordBody) ($this->recordBody)('response', $response->body(), $response->status());
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderUnavailable('Anthropic Claude sedang sibuk atau rate-limited (HTTP '.$response->status().').');
        }
        if (!$response->successful()) {
            $msg = $response->json('error.message') ?? $response->status();
            throw new RuntimeException("Anthropic Claude mengembalikan HTTP {$response->status()}: {$msg}");
        }
        $text = $response->json('content.0.text');
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Anthropic Claude mengembalikan jawaban kosong.');
        }

        return $text;
    }

    private function nextOllama(array $messages, int $timeout): string
    {
        $isCloud = is_string($this->apiKey) && trim($this->apiKey) !== '';
        $model = $this->model ?: ($isCloud ? 'glm-5.3-flash:cloud' : 'qwen3:14b');
        $endpoint = $isCloud ? 'https://ollama.com/api/chat' : 'http://localhost:11434/api/chat';
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => false,
            'format' => 'json',
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($this->recordBody) ($this->recordBody)('request', $body, null);
        try {
            $req = Http::connectTimeout(min(10, $timeout))->timeout($timeout)->withoutRedirecting();
            if ($isCloud) {
                $req = $req->withToken($this->apiKey);
            }
            $response = $req->withBody($body, 'application/json')->post($endpoint);
        } catch (ConnectionException $e) {
            throw new ProviderUnavailable('Koneksi ke Ollama gagal: '.$e->getMessage(), 0, $e);
        }
        if ($this->recordBody) ($this->recordBody)('response', $response->body(), $response->status());
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderUnavailable('Ollama sedang sibuk atau gangguan (HTTP '.$response->status().').');
        }
        if (!$response->successful()) {
            $msg = $response->json('error') ?? $response->status();
            throw new RuntimeException("Ollama mengembalikan HTTP {$response->status()}: {$msg}");
        }
        $text = $response->json('message.content') ?? $response->json('response') ?? $response->json('choices.0.message.content');
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Ollama mengembalikan jawaban kosong.');
        }

        return $text;
    }
}
