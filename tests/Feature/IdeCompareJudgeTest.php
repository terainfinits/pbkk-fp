<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Http/Controllers/Api/AgentIde/CompareController.php, ../../routes/web.php, ../Support/FakeJudge.php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeJudge;

function judgePayload(array $overrides = []): array
{
    return array_replace_recursive([
        'prompt' => 'Explain the TCP handshake',
        'preset' => 'general',
        'judge' => ['provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-judge'],
        'answers' => [
            ['id' => 'gemini::gemini-3.6-flash', 'text' => 'SYN, SYN-ACK, ACK.', 'latencyMs' => 1200],
            ['id' => 'senopati::qwen3:14b', 'text' => 'It is a handshake.', 'latencyMs' => 7900],
        ],
    ], $overrides);
}

beforeEach(fn () => Http::preventStrayRequests());

it('returns scores, ranks and the best answer for a comparison', function () {
    Http::fake(['api.openai.com/*' => FakeJudge::grading(fn (string $text) => str_contains($text, 'SYN') ? 9 : 4)]);

    $response = $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/judge', judgePayload());

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('judge', ['provider' => 'gpt', 'model' => 'gpt-4o'])
        ->assertJsonPath('preset', 'general')
        ->assertJsonPath('passes', 2)
        ->assertJsonPath('bestId', 'gemini::gemini-3.6-flash')
        ->assertJsonPath('results.0.score', 90)
        ->assertJsonPath('results.0.rank', 1)
        ->assertJsonPath('results.1.id', 'senopati::qwen3:14b')
        ->assertJsonPath('results.1.score', 40)
        ->assertJsonPath('results.1.criteria.correctness.evidence', 'correctness evidence for It is a handshake.');

    // The judge never learns which model wrote which answer.
    Http::assertSent(fn (Request $request) => ! str_contains(json_encode($request->data()), 'qwen3')
        && ! str_contains(json_encode($request->data()), 'gemini'));
});

it('lets Senopati judge with the server key', function () {
    config(['services.senopati.api_key' => 'server-key']);
    Http::fake(['*' => FakeJudge::grading(fn () => 7)]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/judge', judgePayload([
        'judge' => ['provider' => 'senopati', 'model' => 'qwen3:14b', 'apiKey' => null],
    ]))->assertOk()->assertJsonPath('success', true);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer server-key'));
});

it('refuses a judge that has no API key', function () {
    config(['services.senopati.api_key' => null]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/judge', judgePayload([
        'judge' => ['provider' => 'claude', 'model' => 'claude-sonnet-4-20250514', 'apiKey' => ''],
    ]))->assertStatus(422)->assertJsonPath('success', false);

    Http::assertNothingSent();
});

it('returns a judge failure as success=false', function () {
    Http::fake(['*' => FakeJudge::reply('I cannot grade these.')]);

    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/judge', judgePayload())
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['error']);
});

it('validates the judge request before calling anything', function (array $payload, string $field) {
    $this->actingAs(User::factory()->create())->postJson('/ide/api/compare/judge', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'unknown preset' => [judgePayload(['preset' => 'vibes']), 'preset'],
    'unknown judge provider' => [judgePayload(['judge' => ['provider' => 'evil']]), 'judge.provider'],
    'no answers' => [array_merge(judgePayload(), ['answers' => []]), 'answers'],
    'too many answers' => [array_merge(judgePayload(), ['answers' => array_map(fn (int $i) => ['id' => "m{$i}", 'text' => 'x'], range(1, 7))]), 'answers'],
    'duplicate ids' => [array_merge(judgePayload(), ['answers' => [['id' => 'same', 'text' => 'a'], ['id' => 'same', 'text' => 'b']]]), 'answers.0.id'],
    'empty answer' => [array_merge(judgePayload(), ['answers' => [['id' => 'a', 'text' => '']]]), 'answers.0.text'],
]);

it('requires a signed-in user to judge', function () {
    $this->postJson('/ide/api/compare/judge', judgePayload())->assertUnauthorized();
});
