<?php
// Fitur: Terminal dan eksekusi kode
// connect with ../../Http/Controllers/Api/AgentIde/KernelController.php

namespace App\Services\AgentIde;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Detects Docker availability and executes arbitrary code snippets
 * inside an isolated Alpine container, with cross-platform safety for Windows & Linux/macOS.
 */
class KernelRunnerService
{
    public const MAX_CODE_BYTES = 1048576;

    private const MAX_OUTPUT_BYTES = 65536;
    private const TIMEOUT_SECONDS = 30;

    private const RUNTIMES = [
        'python' => ['cmd' => 'python3', 'name' => 'Python 3 Kernel'],
        'py' => ['cmd' => 'python3', 'name' => 'Python 3 Kernel'],
        'javascript' => ['cmd' => 'node', 'name' => 'Node.js Kernel'],
        'js' => ['cmd' => 'node', 'name' => 'Node.js Kernel'],
        'node' => ['cmd' => 'node', 'name' => 'Node.js Kernel'],
        'typescript' => ['cmd' => 'node', 'name' => 'Node.js Kernel'],
        'ts' => ['cmd' => 'node', 'name' => 'Node.js Kernel'],
        'php' => ['cmd' => 'php', 'name' => 'PHP Kernel'],
        'shell' => ['cmd' => 'sh', 'name' => 'Shell Kernel'],
        'sh' => ['cmd' => 'sh', 'name' => 'Shell Kernel'],
        'bash' => ['cmd' => 'bash', 'name' => 'Bash Kernel'],
    ];

    private string $dockerImage = 'sandbox-runner:latest';

    public function detectKernels(): array
    {
        $dockerAvailable = $this->execVersion('docker --version');

        return [
            'python' => [
                'name' => 'Python 3 Kernel (Docker)',
                'available' => !empty($dockerAvailable),
                'version' => 'Alpine Python 3',
                'executable' => 'docker',
            ],
            'php' => [
                'name' => 'PHP Kernel (Docker)',
                'available' => !empty($dockerAvailable),
                'version' => 'Alpine PHP',
                'executable' => 'docker',
            ],
            'node' => [
                'name' => 'Node.js Kernel (Docker)',
                'available' => !empty($dockerAvailable),
                'version' => 'Alpine Node.js',
                'executable' => 'docker',
            ],
        ];
    }

    public function supportedLanguages(): array
    {
        return array_keys(self::RUNTIMES);
    }

    // Many Linux distributions ship only `python3`; Windows usually exposes `python`.
    private function pythonExecutable(): string
    {
        return $this->execVersion('python3 --version') ? 'python3' : 'python';
    }

    private function execVersion(string $command): ?string
    {
        try {
            $output = [];
            $returnVar = 1;
            exec($command . ' 2>&1', $output, $returnVar);
            if ($returnVar === 0 && !empty($output)) {
                return trim(implode("\n", $output));
            }
        } catch (\Throwable) {
            // Docker not available
        }
        return null;
    }

    public function run(string $code, string $language, string $filePath, string $basePath): array
    {
        if (empty($code) && !empty($filePath)) {
            $root = realpath($basePath);
            $fullPath = $root ? realpath($root . DIRECTORY_SEPARATOR . $filePath) : false;
            if ($fullPath && str_starts_with($fullPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) && is_file($fullPath)) {
                $code = file_get_contents($fullPath);
                $language = $language ?: pathinfo($fullPath, PATHINFO_EXTENSION);
            }
        }

        if (empty(trim($code))) {
            return ['ok' => false, 'error' => 'No code provided to execute.'];
        }

        // Normalize Windows CRLF to Linux LF line endings
        $code = str_replace(["\r\n", "\r"], "\n", $code);

        $runtime = $this->resolveRuntime(strtolower($language));
        $startTime = microtime(true);
        $container = 'laravel-kernel-'.bin2hex(random_bytes(8));

        // Build Docker command with resource restrictions and non-interactive stream handling
        $process = new Process([
            'docker', 'run', '--rm', '--name', $container, '-i', '--network', 'none',
            '--memory=258m', '--cpus=0.5', $this->dockerImage, $runtime['cmd'],
        ]);
        $process->setInput($code);
        try {
            $result = $this->execute($process);
            $executionTimeMs = round((microtime(true) - $startTime) * 1000, 2);
        } finally {
            $cleanup = new Process(['docker', 'rm', '-f', $container]);
            try {
                $cleanup->setTimeout(5)->run();
                if (!$cleanup->isSuccessful() && !str_contains(strtolower($cleanup->getErrorOutput()), 'no such container')) {
                    Log::warning('Unable to remove kernel container.', ['container' => $container, 'error' => $cleanup->getErrorOutput()]);
                }
            } catch (\Throwable $e) {
                Log::warning('Unable to remove kernel container.', ['container' => $container, 'error' => $e->getMessage()]);
            }
        }
        $stdout = $result['stdout'];
        $stderr = $result['stderr'];
        $exitCode = $result['exitCode'];

        if ($result['timedOut'] || $result['outputExceeded']) {
            return [
                'ok' => false,
                'error' => $result['timedOut']
                    ? 'Execution timed out after '.self::TIMEOUT_SECONDS.' seconds.'
                    : 'Execution output exceeded the 64 KiB limit.',
                'kernel' => $runtime['name'],
                'executable' => 'docker ('.$runtime['cmd'].')',
                'language' => $language ?: 'text',
                'stdout' => $stdout,
                'stderr' => $stderr,
                'exitCode' => $exitCode,
                'executionTimeMs' => $executionTimeMs,
            ];
        }

        // If Python threw an EOFError due to blocking input calls, format it cleanly in stderr
        if ($exitCode !== 2 && str_contains($stderr, 'EOFError')) {
            $stderr .= "\n[Hint]: Interactive scripts using input() are not supported in automated non-interactive code runners.";
        }

        return [
            'ok' => $exitCode === 0,
            'error' => $exitCode !== 0 ? ($stderr ?: 'Execution failed') : null,
            'kernel' => $runtime['name'],
            'executable' => 'docker (' . $runtime['cmd'] . ')',
            'language' => $language ?: 'text',
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $exitCode,
            'executionTimeMs' => $executionTimeMs,
        ];
    }

    private function resolveRuntime(string $language): array
    {
        return self::RUNTIMES[$language] ?? throw new InvalidArgumentException('Unsupported kernel language.');
    }

    private function execute(Process $process): array
    {
        $stdout = '';
        $stderr = '';
        $outputBytes = 0;
        $timedOut = false;
        $outputExceeded = false;

        $process->setTimeout(self::TIMEOUT_SECONDS)->disableOutput();
        try {
            $process->run(function (string $type, string $buffer) use ($process, &$stdout, &$stderr, &$outputBytes, &$outputExceeded): void {
                $remaining = max(0, self::MAX_OUTPUT_BYTES - $outputBytes);
                $captured = substr($buffer, 0, $remaining);
                if ($type === Process::OUT) {
                    $stdout .= $captured;
                } else {
                    $stderr .= $captured;
                }
                $outputBytes += strlen($buffer);
                if ($outputBytes > self::MAX_OUTPUT_BYTES) {
                    $outputExceeded = true;
                    $process->stop(0);
                }
            });
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $process->getExitCode() ?? 1,
            'timedOut' => $timedOut,
            'outputExceeded' => $outputExceeded,
        ];
    }
}
