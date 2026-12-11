<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Http/Controllers/Api/AgentIde/CompareController.php, ../../routes/web.php, ../Support/FakeJudge.php
// connect with ../Support/CompareFixtures.php

use App\Models\Comparison;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\CompareFixtures;
use Tests\Support\FakeJudge;

beforeEach(fn () => Http::preventStrayRequests());

function answeredComparison(User $user, array $extra = []): Comparison
{
    return CompareFixtures::comparison($user, [
        'gemini::gemini-3.6-flash' => CompareFixtures::done('SYN, SYN-ACK, ACK.', 1200, $extra['gemini'] ?? []),
        'senopati::qwen3:14b' => CompareFixtures::done('It is a handshake.', 7900, $extra['senopati'] ?? []),
        'claude::claude-sonnet-4-20250514' => ['status' => 'error', 'error' => 'Claude API Error (401)'],
    ]);
}

function judgeRequest(array $overrides = []): array
{
    return array_replace([
        'preset' => 'general',
        'judge' => ['provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk-judge'],
    ], $overrides);
}

it('scores the answered models, saves the ranking and hides model names from the judge', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user);
    Http::fake(['api.openai.com/*' => FakeJudge::grading(fn (string $text) => str_contains($text, 'SYN') ? 9 : 4)]);

    $response = $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest());

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('comparison.bestId', 'gemini::gemini-3.6-flash')
        ->assertJsonPath('comparison.preset', 'general')
        ->assertJsonPath('comparison.judges.0.model', 'gpt-4o')
        ->assertJsonPath('comparison.judges.0.passes', 2)
        ->assertJsonPath('comparison.answers.0.score', 90)
        ->assertJsonPath('comparison.answers.0.rank', 1)
        ->assertJsonPath('comparison.answers.1.score', 40)
        ->assertJsonPath('comparison.answers.1.criteria.correctness.evidence', 'correctness evidence for It is a handshake.')
        ->assertJsonPath('comparison.answers.2.score', null);
    $this->assertDatabaseHas('comparisons', ['id' => $comparison->id, 'best_key' => 'gemini::gemini-3.6-flash']);

    // Only the two answered models are graded, and the judge never learns which model wrote which.
    Http::assertSent(fn (Request $request) => count(FakeJudge::answersIn($request)) === 2
        && ! str_contains(json_encode($request->data()), 'qwen3')
        && ! str_contains(json_encode($request->data()), 'gemini'));
});

it('blends saved code checks into the final score', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user, [
        'gemini' => ['checks' => [['id' => 'run', 'label' => 'Jalan di sandbox (Python)', 'status' => 'fail', 'detail' => 'NameError']], 'checks_score' => 0],
    ]);
    Http::fake(['*' => FakeJudge::grading(fn () => 8)]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest())
        ->assertJsonPath('comparison.bestId', 'senopati::qwen3:14b')
        ->assertJsonPath('comparison.answers.0.judgeScore', 80)
        ->assertJsonPath('comparison.answers.0.checksScore', 0)
        ->assertJsonPath('comparison.answers.0.score', 48);

    Http::assertSent(fn (Request $request) => str_contains(FakeJudge::userMessage($request), 'FAILED (NameError)'));
});

it('accepts custom rubric weights that add up to 100', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user);
    Http::fake(['*' => FakeJudge::grading(fn () => ['correctness' => 6, 'completeness' => 1, 'instruction_following' => 1, 'clarity' => 1])]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest([
        'preset' => 'custom',
        'weights' => ['correctness' => 100, 'completeness' => 0, 'instruction_following' => 0, 'clarity' => 0],
    ]))->assertOk()
        ->assertJsonPath('comparison.weights.correctness', 100)
        ->assertJsonPath('comparison.answers.0.score', 60);
});

it('scores with a second judge from another provider', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user);
    Http::fake([
        'api.openai.com/*' => FakeJudge::grading(fn () => 9),
        'api.anthropic.com/*' => FakeJudge::grading(fn () => 5, 'claude'),
    ]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest([
        'secondJudge' => ['provider' => 'claude', 'model' => 'claude-sonnet-4-20250514', 'apiKey' => 'sk-ant'],
    ]))->assertOk()
        ->assertJsonPath('comparison.judges.1.model', 'claude-sonnet-4-20250514')
        ->assertJsonPath('comparison.answers.0.score', 70)
        ->assertJsonPath('comparison.answers.0.lowConfidence', true);
});

it('lets Senopati judge with the server key', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user);
    config(['services.senopati.api_key' => 'server-key']);
    Http::fake(['*' => FakeJudge::grading(fn () => 7)]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest([
        'judge' => ['provider' => 'senopati', 'model' => 'qwen3:14b', 'apiKey' => null],
    ]))->assertOk()->assertJsonPath('success', true);

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer server-key'));
});

it('returns a judge failure without changing saved scores', function () {
    $user = User::factory()->create();
    $comparison = answeredComparison($user, ['gemini' => ['score' => 77]]);
    Http::fake(['*' => FakeJudge::reply('I cannot grade these.')]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest())
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['error']);
    $this->assertDatabaseHas('comparison_answers', ['key' => 'gemini::gemini-3.6-flash', 'score' => 77]);
});

it('refuses to judge without a usable judge or answers', function (array $request, string $setup) {
    $user = User::factory()->create();
    config(['services.senopati.api_key' => null]);
    $comparison = $setup === 'no answers'
        ? CompareFixtures::comparison($user, ['gpt::gpt-4o' => ['status' => 'error']])
        : answeredComparison($user);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest($request))
        ->assertStatus(422)->assertJsonPath('success', false);
    Http::assertNothingSent();
})->with([
    'judge without key' => [['judge' => ['provider' => 'claude', 'model' => 'claude-sonnet-4-20250514', 'apiKey' => '']], 'answers'],
    'senopati without server key' => [['judge' => ['provider' => 'senopati', 'model' => 'qwen3:14b']], 'answers'],
    'nothing answered yet' => [[], 'no answers'],
]);

it('validates the judge request', function (array $request, string $field) {
    $user = User::factory()->create();
    $comparison = answeredComparison($user);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest($request))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    Http::assertNothingSent();
})->with([
    'unknown preset' => [['preset' => 'vibes'], 'preset'],
    'custom weights missing' => [['preset' => 'custom'], 'weights'],
    'custom weights not adding to 100' => [['preset' => 'custom', 'weights' => ['correctness' => 50, 'completeness' => 20, 'instruction_following' => 20, 'clarity' => 20]], 'weights'],
    'unknown judge provider' => [['judge' => ['provider' => 'evil', 'model' => 'x']], 'judge.provider'],
    'second judge identical to the first' => [['secondJudge' => ['provider' => 'gpt', 'model' => 'gpt-4o', 'apiKey' => 'sk']], 'secondJudge'],
]);

it("refuses to judge another user's comparison", function () {
    $comparison = answeredComparison(User::factory()->create());

    $this->actingAs(User::factory()->create())->postJson("/ide/api/compare/{$comparison->id}/judge", judgeRequest())
        ->assertNotFound();
    Http::assertNothingSent();
});
