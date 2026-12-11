<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Services/AgentIde/CompareCodeChecker.php, ../../app/Services/AgentIde/KernelRunnerService.php, ../../app/Services/AgentIde/LintService.php

use App\Models\User;
use App\Services\AgentIde\CompareCodeChecker;
use App\Services\AgentIde\KernelRunnerService;
use App\Services\AgentIde\LintService;
use Mockery\MockInterface;
use Tests\Support\CompareFixtures;

function fakeKernel(array $result, ?Closure $inspect = null): void
{
    test()->mock(KernelRunnerService::class, function (MockInterface $kernel) use ($result, $inspect) {
        $kernel->shouldReceive('run')->andReturnUsing(function (string $code, string $language) use ($result, $inspect) {
            $inspect?->__invoke($code, $language);

            return $result;
        });
    });
}

function fakeLint(array $diagnostics, bool $available = true): void
{
    test()->mock(LintService::class, function (MockInterface $lint) use ($diagnostics, $available) {
        $lint->shouldReceive('tools')->andReturn(collect(['phpstan' => 'PHPStan', 'eslint' => 'ESLint', 'stylelint' => 'Stylelint', 'htmlhint' => 'HTMLHint'])
            ->map(fn (string $label) => ['available' => $available, 'label' => $label, 'extensions' => []])->all());
        $lint->shouldReceive('lintFile')->andReturn($diagnostics);
    });
}

it('picks the largest code block in a language it can check', function () {
    $text = "Install:\n```bash\npip install x\n```\nCode:\n```python\nprint(1)\nprint(2)\n```\n```js\nconsole.log(1)\n```\n```rust\nfn main() { println!(\"a much longer block that cannot be checked\"); }\n```";

    expect(CompareCodeChecker::pickBlock($text))->toBe(['language' => 'python', 'code' => "print(1)\nprint(2)"])
        ->and(CompareCodeChecker::pickBlock('No code here.'))->toBeNull()
        ->and(CompareCodeChecker::pickBlock("```python\n   \n```"))->toBeNull();
});

it('has nothing to score when the answer has no checkable code', function () {
    expect(app(CompareCodeChecker::class)->check('Just prose.'))->toBe(['checks' => [], 'score' => null]);
});

it('passes Python code that runs cleanly in the sandbox', function () {
    fakeKernel(['ok' => true, 'exitCode' => 0, 'stderr' => '', 'executionTimeMs' => 812.4]);

    $result = app(CompareCodeChecker::class)->check("```python\nprint('ok')\n```");

    expect($result['score'])->toBe(100)
        ->and($result['checks'])->toHaveCount(1)
        ->and($result['checks'][0])->toMatchArray(['id' => 'run', 'status' => 'pass', 'detail' => 'Selesai tanpa error dalam 812 ms.']);
});

it('reports the error line when the code crashes', function () {
    fakeKernel(['ok' => false, 'exitCode' => 1, 'stderr' => "Traceback (most recent call last):\n  File \"<stdin>\", line 1\nNameError: name 'x' is not defined\n"]);

    $result = app(CompareCodeChecker::class)->check("```py\nprint(x)\n```");

    expect($result['score'])->toBe(0)
        ->and($result['checks'][0])->toMatchArray(['status' => 'fail', 'detail' => "NameError: name 'x' is not defined"]);
});

it('does not count failures caused by the sandbox setup', function (array $kernelResult) {
    fakeKernel($kernelResult);

    $result = app(CompareCodeChecker::class)->check("```python\nimport numpy\n```");

    expect($result['score'])->toBeNull()
        ->and($result['checks'][0]['status'])->toBe('skipped');
})->with([
    'missing package' => [['ok' => false, 'exitCode' => 1, 'stderr' => "ModuleNotFoundError: No module named 'numpy'"]],
    'waits for input' => [['ok' => false, 'exitCode' => 1, 'stderr' => 'EOFError: EOF when reading a line']],
    'sandbox image missing' => [['ok' => false, 'exitCode' => 125, 'stderr' => 'Unable to find image sandbox-runner:latest locally']],
]);

it('lints and runs PHP, adding the opening tag the snippet left out', function () {
    $ran = null;
    fakeKernel(['ok' => true, 'exitCode' => 0, 'stderr' => ''], function (string $code) use (&$ran) {
        $ran = $code;
    });
    fakeLint([['line' => 3, 'severity' => 'error', 'message' => 'Undefined variable: $y']]);

    $result = app(CompareCodeChecker::class)->check("```php\necho \$x;\n```");

    expect($result['score'])->toBe(50)
        ->and($result['checks'][0])->toMatchArray(['id' => 'lint', 'status' => 'fail', 'detail' => '1 error · baris 3: Undefined variable: $y'])
        ->and($result['checks'][1])->toMatchArray(['id' => 'run', 'status' => 'pass'])
        ->and($ran)->toStartWith("<?php\necho");
});

it('counts lint warnings as a pass', function () {
    fakeKernel(['ok' => true, 'exitCode' => 0]);
    fakeLint([['line' => 1, 'severity' => 'warning', 'message' => 'unused']]);

    $result = app(CompareCodeChecker::class)->check("```javascript\nconst a = 1;\n```");

    expect($result['checks'][0])->toMatchArray(['status' => 'pass', 'detail' => 'Lolos, 1 peringatan.']);
});

it('skips a linter that is not installed', function () {
    fakeLint([], available: false);

    $result = app(CompareCodeChecker::class)->check("```css\nbody { color: red; }\n```");

    expect($result)->toBe(['checks' => [[
        'id' => 'lint', 'label' => 'Lint (Stylelint)', 'status' => 'skipped', 'detail' => 'Stylelint tidak terpasang di server.',
    ]], 'score' => null]);
});

it('catches a real PHP syntax error with php -l', function () {
    fakeKernel(['ok' => true, 'exitCode' => 0]);

    $result = app(CompareCodeChecker::class)->check("```php\n<?php\nfunction broken( {\n```");

    expect($result['checks'][0])->toMatchArray(['id' => 'lint', 'status' => 'fail']);
});

it('summarises checks for the judge', function () {
    expect(CompareCodeChecker::describe([
        ['label' => 'Lint (ESLint)', 'status' => 'pass', 'detail' => ''],
        ['label' => 'Jalan di sandbox (Node.js)', 'status' => 'fail', 'detail' => 'TypeError: x is not a function'],
        ['label' => 'Lint (PHPStan)', 'status' => 'skipped', 'detail' => ''],
    ]))->toBe('Lint (ESLint): passed; Jalan di sandbox (Node.js): FAILED (TypeError: x is not a function); Lint (PHPStan): not run');
});

it('saves check results through the check endpoint', function () {
    fakeKernel(['ok' => true, 'exitCode' => 0]);
    $user = User::factory()->create();
    $comparison = CompareFixtures::comparison($user, [
        'gpt::gpt-4o' => CompareFixtures::done("```python\nprint(1)\n```"),
        'senopati::qwen3:14b' => ['status' => 'error'],
    ]);

    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/check", ['key' => 'gpt::gpt-4o'])
        ->assertOk()
        ->assertJsonPath('answer.checksScore', 100)
        ->assertJsonPath('answer.checks.0.status', 'pass');
    $this->actingAs($user)->postJson("/ide/api/compare/{$comparison->id}/check", ['key' => 'senopati::qwen3:14b'])
        ->assertStatus(422);
});
