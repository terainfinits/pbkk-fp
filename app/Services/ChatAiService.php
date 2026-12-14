<?php
// Fitur: API chat bertoken dan log penggunaan
// connect with ../../config/chat_ai.php, ../../config/services.php, ../Http/Controllers/Api/ChatAiController.php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ChatAiService
{
    public function reply(string $prompt): array
    {
        $messages = [
            ['role' => 'system', 'content' => config('chat_ai.system_prompt')],
            ['role' => 'user', 'content' => $prompt],
        ];
        $model = config('chat_ai.ollama_model');
        try {
            $response = Http::connectTimeout(3)->timeout(60)->post(rtrim(config('chat_ai.ollama_url'), '/').'/api/chat', [
                'model' => $model, 'messages' => $messages, 'stream' => false,
            ]);
        } catch (ConnectionException) {
            $response = null;
        }

        if ($response === null || $response->serverError()) {
            abort_unless(filled(config('services.senopati.api_key')), 503, 'LLM service unavailable.');
            $model = config('chat_ai.senopati_model');
            try {
                $response = Http::withToken(config('services.senopati.api_key'))
                    ->connectTimeout(5)->timeout(90)
                    ->post(rtrim(config('services.senopati.base_url'), '/').'/llm-gateway/v1/chat/completions', [
                        'model' => $model, 'messages' => $messages, 'stream' => false,
                    ]);
            } catch (ConnectionException) {
                abort(503, 'LLM service unavailable.');
            }
            $text = $response->json('choices.0.message.content');
            $tokens = $response->json('usage.total_tokens');
        } else {
            $text = $response->json('message.content');
            $tokens = $response->json('prompt_eval_count') !== null && $response->json('eval_count') !== null
                ? $response->json('prompt_eval_count') + $response->json('eval_count') : null;
        }

        abort_unless($response->successful() && is_string($text) && trim($text) !== '', 502, 'Invalid response from LLM provider.');

        return ['ai_response' => $text, 'model_used' => $response->json('model') ?: $model, 'tokens_consumed' => $tokens];
    }

    /**
     * Stream tokens via `$onDelta(string $chunk)` from Ollama with fallback to Senopati.
     *
     * @param  callable(string): void  $onDelta
     * @return array{ai_response: string, model_used: string, tokens_consumed: ?int}
     */
    public function streamReply(string $prompt, callable $onDelta): array
    {
        $messages = [
            ['role' => 'system', 'content' => config('chat_ai.system_prompt')],
            ['role' => 'user', 'content' => $prompt],
        ];

        $model = (string) config('chat_ai.ollama_model');
        $response = null;
        try {
            $response = Http::connectTimeout(3)->timeout(90)->withOptions(['stream' => true])
                ->post(rtrim((string) config('chat_ai.ollama_url'), '/').'/api/chat', [
                    'model' => $model,
                    'messages' => $messages,
                    'stream' => true,
                ]);
        } catch (ConnectionException) {
            $response = null;
        }

        $usedSenopati = false;
        if ($response === null || $response->serverError()) {
            abort_unless(filled(config('services.senopati.api_key')), 503, 'LLM service unavailable.');
            $usedSenopati = true;
            $model = (string) config('chat_ai.senopati_model');
            $endpoint = config('services.senopati.endpoint')
                ?: rtrim((string) config('services.senopati.base_url'), '/').'/llm-gateway/v1/chat/completions';
            try {
                $response = Http::withToken((string) config('services.senopati.api_key'))
                    ->connectTimeout(5)->timeout(120)->withOptions(['stream' => true])
                    ->post($endpoint, [
                        'model' => $model,
                        'messages' => $messages,
                        'stream' => true,
                    ]);
            } catch (ConnectionException) {
                abort(503, 'LLM service unavailable.');
            }
        }

        abort_unless($response->successful(), 502, 'Invalid response from LLM provider.');

        $text = '';
        $reportedModel = $model;
        $tokens = null;
        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        $handleLine = function (string $line) use ($usedSenopati, &$text, &$reportedModel, &$tokens, $onDelta): void {
            $trimmed = trim($line);
            if ($trimmed === '') {
                return;
            }
            if ($usedSenopati) {
                if (str_starts_with($trimmed, 'data:')) {
                    $trimmed = trim(substr($trimmed, 5));
                }
                if ($trimmed === '' || $trimmed === '[DONE]') {
                    return;
                }
                $json = json_decode($trimmed, true);
                if (! is_array($json)) {
                    return;
                }
                $delta = $json['choices'][0]['delta']['content'] ?? $json['choices'][0]['message']['content'] ?? '';
                if (is_string($delta) && $delta !== '') {
                    $text .= $delta;
                    $onDelta($delta);
                }
                if (is_string($json['model'] ?? null) && $json['model'] !== '') {
                    $reportedModel = $json['model'];
                }
                if (is_numeric($json['usage']['total_tokens'] ?? null)) {
                    $tokens = (int) $json['usage']['total_tokens'];
                }

                return;
            }

            $json = json_decode($trimmed, true);
            if (! is_array($json)) {
                return;
            }
            $delta = $json['message']['content'] ?? '';
            if (is_string($delta) && $delta !== '') {
                $text .= $delta;
                $onDelta($delta);
            }
            if (is_string($json['model'] ?? null) && $json['model'] !== '') {
                $reportedModel = $json['model'];
            }
            if (is_numeric($json['prompt_eval_count'] ?? null) && is_numeric($json['eval_count'] ?? null)) {
                $tokens = (int) $json['prompt_eval_count'] + (int) $json['eval_count'];
            }
        };

        while (! $body->eof()) {
            $chunk = $body->read(1024);
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
            while (($nl = strpos($buffer, "\n")) !== false) {
                $handleLine(substr($buffer, 0, $nl));
                $buffer = substr($buffer, $nl + 1);
            }
        }
        if ($buffer !== '') {
            $handleLine($buffer);
        }

        abort_unless(trim($text) !== '', 502, 'Invalid response from LLM provider.');

        return ['ai_response' => $text, 'model_used' => $reportedModel, 'tokens_consumed' => $tokens];
    }
}
