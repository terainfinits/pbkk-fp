<?php
// Fitur: Terminal dan eksekusi kode
// connect with ../../app/Models/User.php, ../../routes/web.php

use App\Models\User;
use Symfony\Component\Process\Process;

function dockerSandboxReady(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $proc = new Process(['docker', 'image', 'inspect', '--format', '{{.Id}}', 'sandbox-runner:latest']);
        $proc->setTimeout(5);
        $ready = $proc->run() === 0;
    } catch (\Throwable) {
        $ready = false;
    }

    return $ready;
}

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create());
});

test('ide page loads successfully', function () {
    $response = $this->get(route('ide.index'));
    $response->assertStatus(200);
    $response->assertSee('AgentIdeApp');
});

test('kernels api detects python php node', function () {
    $response = $this->getJson(route('ide.api.kernels'));
    $response->assertStatus(200)
        ->assertJsonStructure(['success', 'kernels']);
});

test('code runner executes python code in kernel', function () {
    if (! dockerSandboxReady()) {
        $this->markTestSkipped('Docker daemon atau image sandbox-runner:latest tidak aktif.');
    }

    $response = $this->postJson(route('ide.api.code.run'), [
        'code' => 'print("Antigravity Python Kernel Test")',
        'language' => 'python'
    ]);

    $response->assertStatus(200)
        ->assertJsonStructure(['success', 'kernel', 'stdout', 'exitCode', 'executionTimeMs'])
        ->assertJsonPath('exitCode', 0);

    expect($response->json('stdout'))->toContain('Antigravity Python Kernel Test');
});

test('code runner executes php code in kernel', function () {
    if (! dockerSandboxReady()) {
        $this->markTestSkipped('Docker daemon atau image sandbox-runner:latest tidak aktif.');
    }

    $response = $this->postJson(route('ide.api.code.run'), [
        'code' => '<?php echo "Antigravity PHP Kernel Test";',
        'language' => 'php'
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('exitCode', 0);

    expect($response->json('stdout'))->toContain('Antigravity PHP Kernel Test');
});

test('code runner rejects unsupported languages before execution', function () {
    $this->postJson(route('ide.api.code.run'), [
        'code' => 'echo "wrong runtime";',
        'language' => 'ruby',
    ])->assertUnprocessable()->assertJsonValidationErrors('language');
});

test('code runner rejects code larger than one mebibyte', function () {
    $this->postJson(route('ide.api.code.run'), [
        'code' => str_repeat('x', 1048577),
        'language' => 'php',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});
