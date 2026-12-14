<?php

// Fitur: API chat bertoken dan log penggunaan (SSE Streaming)
// connect with ../../../../routes/api.php, ../../../Models/AiChatLog.php, ../../../Services/ChatAiService.php
// connect with ../../Requests/ChatAiRequest.php, ../Controller.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChatAiRequest;
use App\Models\AiChatLog;
use App\Services\ChatAiService;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ChatAiStreamController extends Controller
{
    public function __invoke(ChatAiRequest $request, ChatAiService $service): StreamedResponse
    {
        $prompt = (string) $request->validated('prompt');
        $userId = (int) $request->user()->id;

        return response()->stream(function () use ($prompt, $userId, $service): void {
            $emit = static function (string $event, array $data): void {
                echo "event: {$event}\n";
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            try {
                $answer = $service->streamReply($prompt, static function (string $chunk) use ($emit): void {
                    $emit('delta', ['text' => $chunk]);
                });

                $log = AiChatLog::create([
                    'user_id' => $userId,
                    'prompt' => $prompt,
                    ...$answer,
                ]);

                $emit('done', [
                    'status' => 'success',
                    'data' => [
                        'session_id' => $log->id,
                        'model_used' => $log->model_used,
                        'prompt' => $log->prompt,
                        'ai_response' => $log->ai_response,
                        'tokens_consumed' => $log->tokens_consumed,
                        'timestamp' => $log->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    ],
                ]);
            } catch (HttpExceptionInterface $e) {
                $emit('error', [
                    'status' => 'error',
                    'code' => $e->getStatusCode(),
                    'message' => $e->getMessage() ?: 'LLM service error.',
                ]);
            } catch (\Throwable) {
                $emit('error', [
                    'status' => 'error',
                    'code' => 500,
                    'message' => 'Streaming failed.',
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }
}
