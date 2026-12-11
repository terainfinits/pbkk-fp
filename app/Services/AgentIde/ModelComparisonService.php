<?php
// Fitur: Mode bandingkan model
// connect with ./LlmProviderService.php, ../../Http/Controllers/Api/AgentIde/CompareController.php, ../../../config/chat_ai.php

namespace App\Services\AgentIde;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one model for compare mode. The browser calls this once per selected
 * model in parallel, so a slow or failing model never holds up the others.
 */
class ModelComparisonService
{
    /** Provider ids the IDE's model picker uses. */
    public const PROVIDERS = ['senopati', 'gemini', 'gpt', 'claude', 'deepseek', 'kimi', 'ollama_cloud'];

    public function __construct(private LlmProviderService $llm)
    {
    }

    /**
     * @return array{success: bool, provider: string, model: string, text: ?string, error: ?string, latencyMs: int, usage: array{input: ?int, output: ?int}, costUsd: ?float}
     */
    public function run(string $provider, string $model, string $apiKey, string $prompt): array
    {
        $started = hrtime(true);

        try {
            $response = $this->llm->dispatch($provider, $model, $apiKey, (string) config('chat_ai.compare_system_prompt'), $prompt);
        } catch (ConnectionException) {
            $response = ['success' => false, 'error' => 'Tidak dapat terhubung ke provider (jaringan atau timeout).'];
        } catch (Throwable $e) {
            // Only the class is logged: transport messages can contain the request URL, and Gemini puts the key there.
            Log::warning('Compare run failed', ['provider' => $provider, 'model' => $model, 'exception' => $e::class]);
            $response = ['success' => false, 'error' => 'Provider gagal memproses permintaan.'];
        }

        $latencyMs = (int) round((hrtime(true) - $started) / 1e6);
        $text = trim((string) ($response['text'] ?? ''));
        $success = !empty($response['success']) && $text !== '';
        $usage = [
            'input' => $response['usage']['input'] ?? null,
            'output' => $response['usage']['output'] ?? null,
        ];

        return [
            'success' => $success,
            'provider' => $provider,
            'model' => $model,
            'text' => $success ? $text : null,
            'error' => $success ? null : self::cleanError($response['error'] ?? 'Provider mengembalikan jawaban kosong.', $apiKey),
            'latencyMs' => $latencyMs,
            'usage' => $usage,
            'costUsd' => $success ? self::cost($model, $usage) : null,
        ];
    }

    /**
     * Estimated cost from the price table in config/chat_ai.php, or null when
     * the model has no configured price or the provider sent no token counts.
     *
     * @param  array{input: ?int, output: ?int}  $usage
     */
    public static function cost(string $model, array $usage): ?float
    {
        $price = config('chat_ai.prices', [])[$model] ?? null;
        if (! is_array($price) || $usage['input'] === null || $usage['output'] === null) {
            return null;
        }

        return round(($usage['input'] * (float) ($price['input'] ?? 0) + $usage['output'] * (float) ($price['output'] ?? 0)) / 1_000_000, 6);
    }

    /** Short, tag-free provider error with the caller's API key redacted. */
    public static function cleanError(mixed $error, string $apiKey): string
    {
        $message = is_string($error) ? $error : (json_encode($error) ?: 'Provider error');
        if ($apiKey !== '') {
            $message = str_replace($apiKey, '[redacted]', $message);
        }

        return Str::limit(trim(strip_tags($message)), 300);
    }
}
