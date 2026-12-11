<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Http/Controllers/Api/AgentIde/CompareController.php, ../../app/Services/AgentIde/ModelComparisonService.php, ../../routes/web.php
// connect with ../Support/CompareFixtures.php

use App\Models\Comparison;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\CompareFixtures;

beforeEach(fn () => Http::preventStrayRequests());

function pendingComparison(User $user, string $key = 'gpt::gpt-4o'): Comparison
{
    return CompareFixtures::comparison($user, [$key => []]);
}

it('creates a comparison with one pending answer per model', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->postJson('/ide/api/compare', [
        'prompt' => 'Explain the TCP handshake',
        'models' => [['provider' => 'gpt', 'model' => 'gpt-4o'], ['provider' => 'senopati', 'model' => 'qwen3:14b']],
    ]);

    $response->assertCreated()
        ->assertJsonPath('comparison.prompt', 'Explain the TCP handshake')
        ->assertJsonPath('comparison.answers.0.key', 'gpt::gpt-4o')
        ->assertJsonPath('comparison.answers.1.key', 'senopati::qwen3:14b')
        ->assertJsonPath('comparison.answers.1.status', 'pending');
    $this->assertDatabaseCount('comparison_answers', 2);
    Http::assertNothingSent();
});

it('validates a new comparison', function (array $payload, string $field) {
    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare', $payload + [
        'prompt' => 'hello', 'models' => [['provider' => 'gpt', 'model' => 'gpt-4o']],
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('comparisons', 0);
})->with([
    'blank prompt' => [['prompt' => '   '], 'prompt'],
    'oversized prompt' => [['prompt' => str_repeat('p', 20001)], 'prompt'],
    'no models' => [['models' => []], 'models'],
    'too many models' => [['models' => array_map(fn (int $i) => ['provider' => 'gpt', 'model' => "m{$i}"], range(1, 7))], 'models'],
    'same model twice' => [['models' => [['provider' => 'gpt', 'model' => 'gpt-4o'], ['provider' => 'gpt', 'model' => 'gpt-4o']]], 'models'],
    'unknown provider' => [['models' => [['provider' => 'evil', 'model' => 'x']]], 'models.0.provider'],
    'model with query characters' => [['models' => [['provider' => 'gpt', 'model' => 'gpt-4o?x=1']]], 'models.0.model'],
]);

it('runs one model and saves its answer with latency, usage and cost', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user);
    config(['chat_ai.prices' => ['gpt-4o' => ['input' => 2.5, 'output' => 10]]]);
    Http::fake(['api.openai.com/*' => Http::response([
        'choices' => [['message' => ['content' => "  Use **SYN**, SYN-ACK, ACK.\n\n```python\nprint('hi')\n```  "]]],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 120],
    ])]);

    $response = $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'gpt::gpt-4o', 'apiKey' => 'sk-test']);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('answer.status', 'done')
        ->assertJsonPath('answer.text', "Use **SYN**, SYN-ACK, ACK.\n\n```python\nprint('hi')\n```")
        ->assertJsonPath('answer.usage', ['input' => 40, 'output' => 120])
        ->assertJsonPath('answer.costUsd', 0.0013)
        ->assertJsonPath('answer.checkable', true);
    expect($response->json('answer.latencyMs'))->toBeInt();
    $this->assertDatabaseHas('comparison_answers', ['key' => 'gpt::gpt-4o', 'status' => 'done', 'input_tokens' => 40]);
    Http::assertSent(fn (Request $request) => $request['messages'][0]['content'] === config('chat_ai.compare_system_prompt')
        && $request['messages'][1]['content'] === 'Explain the TCP handshake');
});

it('skips a model that has no API key instead of calling the provider', function (string $key) {
    $user = User::factory()->create();
    $comparison = pendingComparison($user, $key);
    config(['services.senopati.api_key' => null]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => $key])
        ->assertStatus(422)
        ->assertJsonPath('answer.status', 'error');

    Http::assertNothingSent();
})->with(['gemini::gemini-3.6-flash', 'ollama_cloud::gemma4:12b', 'senopati::qwen3:14b']);

it('uses the server Senopati key when the browser has none', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user, 'senopati::qwen3:14b');
    config(['services.senopati.api_key' => 'server-key']);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'senopati::qwen3:14b'])
        ->assertOk()->assertJsonPath('success', true);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer server-key'));
});

it('saves a provider error on the answer without echoing the API key', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user);
    Http::fake(['*' => Http::response(['error' => ['message' => 'API key sk-leaky is invalid']], 401)]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'gpt::gpt-4o', 'apiKey' => 'sk-leaky'])
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('answer.status', 'error')
        ->assertJsonPath('answer.error', 'Gpt API Error (401): API key [redacted] is invalid')
        ->assertDontSee('sk-leaky');
    $this->assertDatabaseMissing('comparison_answers', ['error' => 'Gpt API Error (401): API key sk-leaky is invalid']);
});

it('hides transport details when the provider cannot be reached', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user, 'gemini::gemini-3.6-flash');
    Http::fake(function () {
        throw new ConnectionException('cURL error 28 for https://generativelanguage.googleapis.com/x?key=AIza-secret');
    });

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'gemini::gemini-3.6-flash', 'apiKey' => 'AIza-secret'])
        ->assertOk()
        ->assertJsonPath('answer.error', 'Tidak dapat terhubung ke provider (jaringan atau timeout).')
        ->assertDontSee('AIza-secret');
});

it('treats an empty answer as a failed run', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user, 'claude::claude-sonnet-4-20250514');
    Http::fake(['*' => Http::response(['content' => [['text' => '   ']]])]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'claude::claude-sonnet-4-20250514', 'apiKey' => 'sk-ant-test'])
        ->assertOk()->assertJsonPath('success', false)->assertJsonPath('answer.text', null);
});

it('clears old scores when a model is run again', function () {
    $user = User::factory()->create();
    $comparison = CompareFixtures::comparison($user, ['gpt::gpt-4o' => CompareFixtures::done('old', 900, ['score' => 80, 'checks_score' => 100])]);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'new']]]])]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'gpt::gpt-4o', 'apiKey' => 'sk-test'])
        ->assertJsonPath('answer.text', 'new')
        ->assertJsonPath('answer.score', null)
        ->assertJsonPath('answer.checksScore', null);
});

it('only runs models that belong to the comparison', function () {
    $user = User::factory()->create();
    $comparison = pendingComparison($user);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'claude::other', 'apiKey' => 'sk-test'])
        ->assertNotFound();
    Http::assertNothingSent();
});

it("refuses to run another user's comparison", function () {
    $comparison = pendingComparison(User::factory()->create());

    $this->actingAs(User::factory()->create())->postJson("/ide/api/compare/{$comparison->id}/run", ['key' => 'gpt::gpt-4o', 'apiKey' => 'sk-test'])
        ->assertNotFound();
    Http::assertNothingSent();
});

it('requires a signed-in user', function () {
    $this->postJson('/ide/api/compare', ['prompt' => 'hello', 'models' => [['provider' => 'gpt', 'model' => 'gpt-4o']]])
        ->assertUnauthorized();
});
