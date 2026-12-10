<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Http/Controllers/Api/AgentIde/CompareController.php, ../../app/Services/AgentIde/ModelComparisonService.php, ../../routes/web.php

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('returns one model answer with latency and token usage', function () {
    Http::preventStrayRequests();
    Http::fake(['api.openai.com/*' => Http::response([
        'choices' => [['message' => ['content' => "  Use **SYN**, SYN-ACK, ACK.  "]]],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 120],
    ])]);

    $response = $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-test', 'prompt' => 'Explain the TCP handshake',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('provider', 'gpt')
        ->assertJsonPath('model', 'gpt-4o')
        ->assertJsonPath('text', 'Use **SYN**, SYN-ACK, ACK.')
        ->assertJsonPath('error', null)
        ->assertJsonPath('usage.input', 40)
        ->assertJsonPath('usage.output', 120);
    expect($response->json('latencyMs'))->toBeInt()->toBeGreaterThanOrEqual(0);

    Http::assertSent(fn (Request $request) => $request['messages'][0]['content'] === config('chat_ai.compare_system_prompt')
        && $request['messages'][1]['content'] === 'Explain the TCP handshake');
});

it('skips a model that has no API key instead of calling the provider', function (string $provider) {
    Http::preventStrayRequests();
    config(['services.senopati.api_key' => null]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => $provider, 'model' => 'some-model', 'prompt' => 'hello',
    ])->assertStatus(422)->assertJsonPath('success', false);

    Http::assertNothingSent();
})->with(['gemini', 'ollama_cloud', 'senopati']);

it('uses the server Senopati key when the browser has none', function () {
    Http::preventStrayRequests();
    config(['services.senopati.api_key' => 'server-key']);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => 'senopati', 'model' => 'qwen3:14b', 'prompt' => 'hello',
    ])->assertOk()->assertJsonPath('success', true);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer server-key'));
});

it('returns a provider error on the card without echoing the API key', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'API key sk-leaky is invalid']], 401)]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-leaky', 'prompt' => 'hello',
    ])->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('text', null)
        ->assertJsonPath('error', 'Gpt API Error (401): API key [redacted] is invalid')
        ->assertDontSee('sk-leaky');
});

it('hides transport details when the provider cannot be reached', function () {
    Http::fake(function () {
        throw new ConnectionException('cURL error 28 for https://generativelanguage.googleapis.com/x?key=AIza-secret');
    });

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => 'gemini', 'model' => 'gemini-3.6-flash', 'apiKey' => 'AIza-secret', 'prompt' => 'hello',
    ])->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('error', 'Tidak dapat terhubung ke provider (jaringan atau timeout).')
        ->assertDontSee('AIza-secret');
});

it('treats an empty answer as a failed run', function () {
    Http::fake(['*' => Http::response(['content' => [['text' => '   ']]])]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', [
        'provider' => 'claude', 'model' => 'claude-sonnet-4-20250514', 'apiKey' => 'sk-ant-test', 'prompt' => 'hello',
    ])->assertOk()->assertJsonPath('success', false)->assertJsonPath('text', null);
});

it('validates provider, model and prompt before calling anything', function (array $payload, string $field) {
    Http::preventStrayRequests();

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/run', $payload + [
        'provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-test', 'prompt' => 'hello',
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'unknown provider' => [['provider' => 'evil'], 'provider'],
    'model with query characters' => [['model' => 'gpt-4o?x=1'], 'model'],
    'blank prompt' => [['prompt' => '   '], 'prompt'],
    'oversized prompt' => [['prompt' => str_repeat('p', 20001)], 'prompt'],
]);

it('requires a signed-in user', function () {
    $this->postJson('/ide/api/compare/run', [
        'provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-test', 'prompt' => 'hello',
    ])->assertUnauthorized();
});
