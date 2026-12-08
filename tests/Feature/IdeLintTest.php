<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

it('reports available IDE linters and detects errors with PHPStan, ESLint, Stylelint, and HTMLHint', function () {
    $user = User::factory()->create();
    $dir = storage_path('framework/testing/lint-ide-'.uniqid());
    File::ensureDirectoryExists($dir);

    try {
        file_put_contents($dir.'/bad.php', "<?php\nfunction demo(): int {\n    return \$tidakAda;\n}\n");
        file_put_contents($dir.'/bad.js', "const x = unknownVariable + 1;\nconsole.log(x);\n");
        file_put_contents($dir.'/bad.css', "body {\n  color: #111111;\n  color: #222222;\n}\n");
        file_put_contents($dir.'/bad.html', "<div id=\"a\"></div><div id=\"a\"><span></div>\n");

        $workspaceId = DB::table('workspaces')->insertGetId([
            'path' => $dir,
            'name' => 'Lint Demo',
            'image' => 'none',
            'user_id' => $user->id,
        ]);
        $q = '?project='.$workspaceId;

        $this->actingAs($user);

        // Tools endpoint lists all 4 linters
        $this->getJson('/ide/api/lint/tools'.$q)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('tools.phpstan.available', true)
            ->assertJsonPath('tools.eslint.available', true)
            ->assertJsonPath('tools.stylelint.available', true)
            ->assertJsonPath('tools.htmlhint.available', true);

        // PHPStan catches undefined variable
        $phpRes = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'bad.php'])
            ->assertOk()
            ->assertJsonPath('success', true);
        expect(collect($phpRes->json('diagnostics'))->pluck('source')->all())->toContain('phpstan');

        // PHP syntax check catches parse error on unsaved buffer
        $syntaxRes = $this->postJson('/ide/api/lint/file'.$q, [
            'path' => 'bad.php',
            'content' => "<?php\necho 'missing semicolon'\necho 'next';\n",
        ])->assertOk();
        expect(collect($syntaxRes->json('diagnostics'))->pluck('source')->all())->toContain('php');

        // ESLint catches undefined variable
        $jsRes = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'bad.js'])
            ->assertOk()
            ->assertJsonPath('success', true);
        expect(collect($jsRes->json('diagnostics'))->pluck('source')->all())->toContain('eslint');

        // Stylelint catches duplicate property
        $cssRes = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'bad.css'])
            ->assertOk()
            ->assertJsonPath('success', true);
        expect(collect($cssRes->json('diagnostics'))->pluck('source')->all())->toContain('stylelint');

        // HTMLHint catches duplicate id / mismatched tags
        $htmlRes = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'bad.html'])
            ->assertOk()
            ->assertJsonPath('success', true);
        expect(collect($htmlRes->json('diagnostics'))->pluck('source')->all())->toContain('htmlhint');

        // Project-wide lint aggregates all four sources
        $projRes = $this->postJson('/ide/api/lint/project'.$q)
            ->assertOk()
            ->assertJsonPath('success', true);
        $sources = collect($projRes->json('diagnostics'))->pluck('source')->unique()->values()->all();
        expect($sources)->toContain('phpstan', 'eslint', 'stylelint', 'htmlhint');

        // Path traversal rejected
        $this->postJson('/ide/api/lint/file'.$q, ['path' => '../artisan'])
            ->assertUnprocessable();
    } finally {
        File::deleteDirectory($dir);
    }
});
