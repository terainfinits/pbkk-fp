<?php

use App\Services\AgentIde\KernelRunnerService;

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
