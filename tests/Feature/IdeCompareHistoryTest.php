<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Http/Controllers/Api/AgentIde/CompareController.php, ../../app/Models/Comparison.php, ../Support/CompareFixtures.php

use App\Models\User;
use Tests\Support\CompareFixtures;

it('lists only the signed-in user\'s comparisons, newest first', function () {
    $user = User::factory()->create();
    CompareFixtures::comparison(User::factory()->create(), ['gpt::gpt-4o' => CompareFixtures::done('not mine')], 'Someone else');
    $old = CompareFixtures::comparison($user, ['gpt::gpt-4o' => CompareFixtures::done('a')], 'Older prompt');
    CompareFixtures::comparison($user, [
        'gpt::gpt-4o' => CompareFixtures::done('a', 900, ['score' => 82]),
        'senopati::qwen3:14b' => ['status' => 'error'],
    ], 'Newer prompt', ['best_key' => 'gpt::gpt-4o', 'user_pick_key' => 'gpt::gpt-4o']);

    $this->actingAs($user)->getJson('/ide/api/compare')
        ->assertOk()
        ->assertJsonCount(2, 'comparisons')
        ->assertJsonPath('comparisons.0.prompt', 'Newer prompt')
        ->assertJsonPath('comparisons.0.models', ['gpt-4o', 'qwen3:14b'])
        ->assertJsonPath('comparisons.0.answered', 1)
        ->assertJsonPath('comparisons.0.best', ['key' => 'gpt::gpt-4o', 'model' => 'gpt-4o', 'score' => 82])
        ->assertJsonPath('comparisons.0.agrees', true)
        ->assertJsonPath('comparisons.1.id', $old->id);
});

it('reopens and deletes a saved comparison', function () {
    $user = User::factory()->create();
    $comparison = CompareFixtures::comparison($user, ['gpt::gpt-4o' => CompareFixtures::done("```php\necho 1;\n```")]);

    $this->actingAs($user)->getJson("/ide/api/compare/{$comparison->id}")
        ->assertOk()
        ->assertJsonPath('comparison.answers.0.text', "```php\necho 1;\n```")
        ->assertJsonPath('comparison.answers.0.checkable', true);

    $this->actingAs($user)->deleteJson("/ide/api/compare/{$comparison->id}")->assertOk();
    $this->assertDatabaseCount('comparisons', 0);
    $this->assertDatabaseCount('comparison_answers', 0);
});

it("hides another user's comparison", function (string $method, string $suffix) {
    $comparison = CompareFixtures::comparison(User::factory()->create(), ['gpt::gpt-4o' => CompareFixtures::done('a')]);

    $this->actingAs(User::factory()->create())->json($method, "/ide/api/compare/{$comparison->id}{$suffix}", ['key' => 'gpt::gpt-4o'])
        ->assertNotFound();
    $this->assertDatabaseCount('comparisons', 1);
})->with([
    'show' => ['GET', ''],
    'delete' => ['DELETE', ''],
    'vote' => ['POST', '/vote'],
    'check' => ['POST', '/check'],
]);

it('records the user pick and whether the judge agrees', function () {
    $user = User::factory()->create();
    $comparison = CompareFixtures::comparison($user, [
        'gpt::gpt-4o' => CompareFixtures::done('a'),
        'senopati::qwen3:14b' => CompareFixtures::done('b'),
        'gemini::gemini-3.6-flash' => ['status' => 'error'],
    ], attributes: ['best_key' => 'gpt::gpt-4o']);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/vote", ['key' => 'senopati::qwen3:14b'])
        ->assertOk()->assertJsonPath('userPickKey', 'senopati::qwen3:14b')->assertJsonPath('agrees', false);
    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/vote", ['key' => 'gpt::gpt-4o'])
        ->assertJsonPath('agrees', true);
    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/vote", ['key' => 'gemini::gemini-3.6-flash'])
        ->assertUnprocessable()->assertJsonValidationErrors('key');
    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/vote", ['key' => null])
        ->assertJsonPath('userPickKey', null)->assertJsonPath('agrees', null);
});

it('reports per-model stats and how often the judge agrees with the user', function () {
    $user = User::factory()->create();
    CompareFixtures::comparison($user, [
        'gpt::gpt-4o' => CompareFixtures::done('a', 1000, ['score' => 90, 'cost_usd' => 0.002]),
        'senopati::qwen3:14b' => CompareFixtures::done('b', 3000, ['score' => 60]),
    ], attributes: ['best_key' => 'gpt::gpt-4o', 'user_pick_key' => 'gpt::gpt-4o', 'judged_at' => now()]);
    CompareFixtures::comparison($user, [
        'gpt::gpt-4o' => CompareFixtures::done('a', 2000, ['score' => 70, 'cost_usd' => 0.001]),
        'senopati::qwen3:14b' => ['status' => 'error'],
    ], attributes: ['best_key' => 'gpt::gpt-4o', 'user_pick_key' => 'senopati::qwen3:14b', 'judged_at' => now()]);
    CompareFixtures::comparison(User::factory()->create(), ['gpt::gpt-4o' => CompareFixtures::done('x', 1, ['score' => 1])]);

    $response = $this->actingAs($user)->getJson('/ide/api/compare/stats');

    $response->assertOk()
        ->assertJsonPath('totals', ['comparisons' => 2, 'judged' => 2, 'voted' => 2, 'agreed' => 1, 'agreementRate' => 50])
        ->assertJsonPath('models.0.key', 'gpt::gpt-4o')
        ->assertJsonPath('models.0.runs', 2)
        ->assertJsonPath('models.0.avgScore', 80)
        ->assertJsonPath('models.0.avgLatencyMs', 1500)
        ->assertJsonPath('models.0.totalCostUsd', 0.003)
        ->assertJsonPath('models.0.judgeWins', 2)
        ->assertJsonPath('models.0.userPicks', 1)
        ->assertJsonPath('models.1.key', 'senopati::qwen3:14b')
        ->assertJsonPath('models.1.answered', 1)
        ->assertJsonPath('models.1.avgScore', 60)
        ->assertJsonPath('models.1.userPicks', 1);
});
