<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('supports full interactive Git workflow inside an owned project without touching parent repo', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $dir = storage_path('framework/testing/git-ide-'.uniqid());
    File::ensureDirectoryExists($dir);

    try {
        file_put_contents($dir.'/index.php', "<?php\necho 'hello';\n");
        $workspaceId = DB::table('workspaces')->insertGetId([
            'path' => $dir,
            'name' => 'Git Demo',
            'image' => 'none',
            'user_id' => $user->id,
        ]);
        $q = '?project='.$workspaceId;

        // Another user cannot access this project's Git endpoints
        $this->actingAs($other)
            ->getJson('/ide/api/git/status'.$q)
            ->assertNotFound();

        $this->actingAs($user);

        // Before init: must report initialized = false (must NOT climb to parent repo)
        $this->getJson('/ide/api/git/status'.$q)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('initialized', false);

        // Init repo
        $this->postJson('/ide/api/git/init'.$q)
            ->assertOk()
            ->assertJsonPath('initialized', true)
            ->assertJsonPath('branch', 'main')
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.path', 'index.php')
            ->assertJsonPath('changes.0.untracked', true);

        // Stage & unstage
        $this->postJson('/ide/api/git/stage'.$q, ['path' => 'index.php'])
            ->assertOk()
            ->assertJsonPath('changes.0.staged', true);

        $this->postJson('/ide/api/git/unstage'.$q, ['path' => 'index.php'])
            ->assertOk()
            ->assertJsonPath('changes.0.staged', false);

        // Commit with stageAll
        $this->postJson('/ide/api/git/commit'.$q, [
            'message' => 'Initial commit',
            'stageAll' => true,
        ])
            ->assertOk()
            ->assertJsonPath('isClean', true)
            ->assertJsonCount(1, 'commits')
            ->assertJsonPath('commits.0.message', 'Initial commit');

        // Modify file and inspect diff
        file_put_contents($dir.'/index.php', "<?php\necho 'updated';\n");
        $this->postJson('/ide/api/git/diff'.$q, ['path' => 'index.php', 'staged' => false])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('path', 'index.php')
            ->assertJsonPath('before', "<?php\necho 'hello';\n")
            ->assertJsonPath('after', "<?php\necho 'updated';\n");

        // Discard restores file
        $this->postJson('/ide/api/git/discard'.$q, ['path' => 'index.php'])
            ->assertOk()
            ->assertJsonPath('isClean', true);
        expect(file_get_contents($dir.'/index.php'))->toBe("<?php\necho 'hello';\n");

        // Branch create & checkout
        $this->postJson('/ide/api/git/branch'.$q, ['action' => 'create', 'branch' => 'feat/ui'])
            ->assertOk()
            ->assertJsonPath('branch', 'feat/ui');

        $this->postJson('/ide/api/git/branch'.$q, ['action' => 'checkout', 'branch' => 'main'])
            ->assertOk()
            ->assertJsonPath('branch', 'main');

        // Invalid branch name and path traversal rejected
        $this->postJson('/ide/api/git/branch'.$q, ['action' => 'create', 'branch' => '--evil'])
            ->assertUnprocessable();
        $this->postJson('/ide/api/git/stage'.$q, ['path' => '../secret.txt'])
            ->assertUnprocessable();
    } finally {
        File::deleteDirectory($dir);
    }
});
