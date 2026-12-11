<?php
// Fitur: Harness tugas coding
// connect with ../../app/Http/Controllers/HarnessController.php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function historyRun(User $user, string $status = 'applied'): int
{
    $workspace = DB::table('workspaces')->insertGetId([
        'user_id' => $user->id, 'path' => sys_get_temp_dir(), 'name' => 'p', 'image' => 'none',
    ]);
    $run = DB::table('agent_runs')->insertGetId([
        'workspace_id' => $workspace, 'status' => $status, 'task' => 'Prompt asli', 'base' => 'folder',
        'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
    ]);
    DB::table('run_events')->insert(['agent_run_id' => $run, 'kind' => 'result', 'message' => 'Tes lulus.']);

    return $run;
}

test('rename changes only the history title', function () {
    $user = User::factory()->create();
    $run = historyRun($user);
    $before = (array) DB::table('agent_runs')->find($run);

    $this->actingAs($user)->patchJson("/ide/api/harness/runs/$run", ['title' => 'Nama baru'])->assertNoContent();

    expect((array) DB::table('agent_runs')->find($run))->toBe(array_replace($before, ['title' => 'Nama baru']));
    $this->getJson("/ide/api/harness/runs/$run")->assertJsonPath('task', 'Prompt asli')->assertJsonCount(1, 'events');
    $this->getJson('/ide/api/harness/workspaces/'.$before['workspace_id'].'/runs')
        ->assertJsonPath('data.0.title', 'Nama baru');

    $this->patchJson("/ide/api/harness/runs/$run", ['title' => ''])->assertNoContent();
    expect(DB::table('agent_runs')->where('id', $run)->value('title'))->toBeNull();
    $this->patchJson("/ide/api/harness/runs/$run", ['title' => str_repeat('a', 121)])->assertUnprocessable();
});

test('delete removes one task and its events', function () {
    $user = User::factory()->create();
    $run = historyRun($user);
    $other = historyRun($user);

    $this->actingAs($user)->deleteJson("/ide/api/harness/runs/$run")->assertNoContent();

    expect(DB::table('agent_runs')->pluck('id')->all())->toBe([$other])
        ->and(DB::table('run_events')->pluck('agent_run_id')->all())->toBe([$other]);
});

test('running tasks cannot be deleted', function (string $status) {
    $user = User::factory()->create();
    $run = historyRun($user, $status);

    $this->actingAs($user)->deleteJson("/ide/api/harness/runs/$run")->assertConflict();

    expect(DB::table('agent_runs')->where('id', $run)->exists())->toBeTrue();
})->with(['queued', 'running', 'cancelling', 'deciding']);

test('other users cannot rename or delete', function () {
    $run = historyRun(User::factory()->create());

    $this->actingAs(User::factory()->create());
    $this->patchJson("/ide/api/harness/runs/$run", ['title' => 'x'])->assertNotFound();
    $this->deleteJson("/ide/api/harness/runs/$run")->assertNotFound();
});
