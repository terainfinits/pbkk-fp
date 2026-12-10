<?php

use App\Services\AgentIde\KernelRunnerService;
use Symfony\Component\Process\Process;

test('kernel rejects a file in a sibling directory with the same prefix', function () {
    $parent = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kernel-path-'.bin2hex(random_bytes(6));
    $root = $parent.DIRECTORY_SEPARATOR.'workspace';
    $sibling = $parent.DIRECTORY_SEPARATOR.'workspace-other';
    mkdir($root, 0777, true);
    mkdir($sibling);
    file_put_contents($sibling.DIRECTORY_SEPARATOR.'secret.php', '<?php echo "outside";');

    try {
        $result = (new KernelRunnerService)->run('', 'php', '../workspace-other/secret.php', $root);
        expect($result)->toBe(['ok' => false, 'error' => 'No code provided to execute.']);
    } finally {
        unlink($sibling.DIRECTORY_SEPARATOR.'secret.php');
        rmdir($sibling);
        rmdir($root);
        rmdir($parent);
    }
});

test('version detection accepts a successful command', function () {
    $method = new ReflectionMethod(KernelRunnerService::class, 'execVersion');
    $version = $method->invoke(new KernelRunnerService, escapeshellarg(PHP_BINARY).' --version');

    expect($version)->toContain('PHP');
});

test('kernel process stops and caps combined output', function () {
    $process = new Process([PHP_BINARY, '-r', "fwrite(STDOUT, str_repeat('o', 70000)); fwrite(STDERR, str_repeat('e', 70000));"]);
    $method = new ReflectionMethod(KernelRunnerService::class, 'execute');
    $result = $method->invoke(new KernelRunnerService, $process);

    expect($result['outputExceeded'])->toBeTrue();
    expect(strlen($result['stdout']) + strlen($result['stderr']))->toBeLessThanOrEqual(65536);
    expect($process->getTimeout())->toBe(30.0);
});
