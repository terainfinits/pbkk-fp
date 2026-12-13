<?php

// Fitur: API chat bertoken dan log penggunaan (Manajemen token Sanctum & log UI)
// connect with ../../../routes/web.php, ../../Models/AiChatLog.php, ../../Models/User.php
// connect with ../../../resources/js/pages/ApiTokens.vue

namespace App\Http\Controllers;

use App\Models\AiChatLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $tz = (string) config('app.timezone', 'UTC');

        $tokens = $user->tokens()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities ?? ['*'],
                'last_used_at' => $token->last_used_at?->timezone($tz)->format('Y-m-d H:i:s'),
                'expires_at' => $token->expires_at?->timezone($tz)->format('Y-m-d H:i:s'),
                'expired' => $token->expires_at !== null && $token->expires_at->isPast(),
                'created_at' => $token->created_at?->timezone($tz)->format('Y-m-d H:i:s'),
            ])
            ->values()
            ->all();

        $logsQuery = AiChatLog::query()->where('user_id', $user->id);

        $stats = [
            'total_requests' => (clone $logsQuery)->count(),
            'total_tokens' => (int) (clone $logsQuery)->sum('tokens_consumed'),
            'active_tokens' => count(array_filter($tokens, static fn (array $t): bool => ! $t['expired'])),
            'last_model' => (clone $logsQuery)->latest('id')->value('model_used'),
        ];

        $logs = (clone $logsQuery)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (AiChatLog $log) => [
                'id' => $log->id,
                'prompt' => $log->prompt,
                'ai_response' => $log->ai_response,
                'model_used' => $log->model_used,
                'tokens_consumed' => $log->tokens_consumed,
                'created_at' => $log->created_at?->timezone($tz)->format('Y-m-d H:i:s'),
            ])
            ->values()
            ->all();

        return Inertia::render('ApiTokens', [
            'tokens' => $tokens,
            'logs' => $logs,
            'stats' => $stats,
            'appUrl' => rtrim((string) config('app.url', $request->getSchemeAndHttpHost()), '/'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'expires_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $expiresAt = isset($validated['expires_days'])
            ? now()->addDays((int) $validated['expires_days'])
            : now()->addDays(7);

        $newToken = $request->user()->createToken(
            trim((string) $validated['name']),
            ['*'],
            $expiresAt,
        );

        $tz = (string) config('app.timezone', 'UTC');
        $model = $newToken->accessToken;

        return response()->json([
            'success' => true,
            'plainTextToken' => $newToken->plainTextToken,
            'token' => [
                'id' => $model->id,
                'name' => $model->name,
                'abilities' => $model->abilities ?? ['*'],
                'last_used_at' => null,
                'expires_at' => $model->expires_at?->timezone($tz)->format('Y-m-d H:i:s'),
                'expired' => false,
                'created_at' => $model->created_at?->timezone($tz)->format('Y-m-d H:i:s'),
            ],
        ], 201);
    }

    public function destroy(Request $request, int $token): JsonResponse
    {
        $deleted = $request->user()->tokens()->whereKey($token)->delete();
        abort_unless($deleted > 0, 404, 'Token tidak ditemukan.');

        return response()->json(['success' => true]);
    }
}
