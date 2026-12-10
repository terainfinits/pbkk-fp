<?php
// Fitur: Panel chat dan pengaturan model
// connect with ../../app/Models/User.php, ../../database/migrations/2026_10_18_100000_create_chat_storage_tables.php, ../../routes/web.php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use RuntimeException;

it('returns and stores the complete multi-file Senopati response through the IDE prompt route', function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $raw = "### [FILE: loader.py]\n```python\nprint('load')\n```\n### [FILE: tests.py]\n```python\nassert True\n```";
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $raw]]]])]);
    $response = $this->actingAs(User::factory()->create())->postJson('/ide/api/agent/prompt', [
        'provider' => 'senopati', 'model' => 'qwen3:14b', 'apiKey' => 'fake-test-key',
        'prompt' => 'Create loader.py and tests.py',
    ]);
    $response->assertOk()->assertJsonPath('success', true)->assertJsonPath('raw', $raw)->assertJsonCount(2, 'files');
    $this->assertDatabaseCount('chat_messages', 2);
});

it('rejects oversized prompt and history before creating a chat session', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/ide/api/agent/prompt', [
        'prompt' => str_repeat('p', 20001),
    ])->assertUnprocessable()->assertJsonValidationErrors('prompt');

    $this->actingAs($user)->postJson('/ide/api/agent/prompt', [
        'prompt' => 'Summarize this history',
        'history' => array_fill(0, 21, ['role' => 'user', 'content' => 'hello']),
    ])->assertUnprocessable()->assertJsonValidationErrors('history');

    $this->actingAs($user)->postJson('/ide/api/agent/prompt', [
        'prompt' => 'Summarize this history',
        'history' => [['role' => 'user', 'content' => str_repeat('h', 8001)]],
    ])->assertUnprocessable()->assertJsonValidationErrors('history');

    $this->actingAs($user)->postJson('/ide/api/agent/prompt', [
        'prompt' => 'Summarize this history',
        'history' => array_fill(0, 20, ['role' => 'user', 'content' => str_repeat('é', 5000)]),
    ])->assertUnprocessable()->assertJsonValidationErrors('history');

    $this->actingAs($user)->postJson('/ide/api/agent/prompt', [
        'prompt' => 'Review this file',
        'currentCode' => str_repeat('c', 1048577),
    ])->assertUnprocessable()->assertJsonValidationErrors('currentCode');

    $this->assertDatabaseCount('chat_sessions', 0);
    $this->assertDatabaseCount('chat_messages', 0);
});

it('does not return internal exception details to the chat client', function () {
    Http::fake(function () {
        throw new RuntimeException('private provider transport detail');
    });

    $this->actingAs(User::factory()->create())->postJson('/ide/api/agent/prompt', [
        'provider' => 'senopati',
        'model' => 'qwen3:14b',
        'apiKey' => 'fake-test-key',
        'prompt' => 'Explain this code',
    ])->assertStatus(500)
        ->assertJsonPath('error', 'Agent processing failed. Please try again.')
        ->assertDontSee('private provider transport detail');
});
