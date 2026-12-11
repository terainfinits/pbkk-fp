<?php

namespace App\Services\AgentIde;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** Runs project PHP previews in a disposable, restricted Docker container. */
class ProjectPreviewRunner
{
    private const TIMEOUT_SECONDS = 10;
    private const MAX_OUTPUT_BYTES = 1048576;
    private const MAX_QUERY_BYTES = 8192;
    private const IMAGE = 'ide-preview-php:local';

    /** @return array{ok: bool, output?: string, error?: string} */
    public function runPhp(string $workspacePath, string $filePath, Request $request): array
    {
        $root = realpath($workspacePath);
        $entry = realpath($filePath);
        $rootPrefix = $root ? rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : '';

        if (!$root || !$entry || !is_file($entry) || !str_starts_with($entry, $rootPrefix)) {
            return ['ok' => false, 'error' => 'Preview file is outside the workspace.'];
        }

        $query = (string) $request->getQueryString();
        if (strlen($query) > self::MAX_QUERY_BYTES) {
            return ['ok' => false, 'error' => 'Preview query is too large.'];
        }

        $relative = ltrim(str_replace('\\', '/', substr($entry, strlen($root))), '/');
        $container = 'ide-preview-'.bin2hex(random_bytes(8));
        $bootstrap = <<<'PHP'
parse_str((string) getenv('IDE_PREVIEW_QUERY'), $_GET);
$_POST = [];
$_COOKIE = [];
$_REQUEST = $_GET;
$entry = (string) getenv('IDE_PREVIEW_ENTRY');
$uri = (string) getenv('IDE_PREVIEW_URI');
$_SERVER = array_replace($_SERVER, [
    'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => $uri,
    'QUERY_STRING' => (string) getenv('IDE_PREVIEW_QUERY'),
    'SCRIPT_FILENAME' => $entry,
    'SCRIPT_NAME' => '/'.basename($entry),
    'PHP_SELF' => '/'.basename($entry),
    'DOCUMENT_ROOT' => '/workspace',
    'SERVER_NAME' => 'preview.local',
    'HTTP_HOST' => 'preview.local',
    'SERVER_PORT' => '80',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
]);
include $entry;
PHP;

        $process = new Process([
            'docker', 'run', '--rm', '--name', $container,
            '--pull=never', '--network=none', '--memory=128m', '--cpus=0.5', '--pids-limit=32',
            '--read-only', '--tmpfs', '/tmp:rw,noexec,nosuid,size=16m',
            '--cap-drop=ALL', '--security-opt=no-new-privileges', '--user=65534:65534',
            '--mount', 'type=bind,source='.$root.',target=/workspace,readonly',
            '--workdir=/workspace',
            '--env=IDE_PREVIEW_ENTRY', '--env=IDE_PREVIEW_QUERY', '--env=IDE_PREVIEW_URI',
            self::IMAGE,
            'php', '-d', 'max_execution_time=8', '-d', 'memory_limit=96M',
            '-d', 'display_errors=0', '-r', $bootstrap,
        ]);
        $process->setEnv([
            'IDE_PREVIEW_ENTRY' => '/workspace/'.$relative,
            'IDE_PREVIEW_QUERY' => $query,
            'IDE_PREVIEW_URI' => $request->getRequestUri(),
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS)->disableOutput();

        $output = '';
        $outputBytes = 0;
        $outputExceeded = false;
        $timedOut = false;

        try {
            $process->run(function (string $type, string $buffer) use ($process, &$output, &$outputBytes, &$outputExceeded): void {
                $remaining = max(0, self::MAX_OUTPUT_BYTES - $outputBytes);
                if ($type === Process::OUT) {
                    $output .= substr($buffer, 0, $remaining);
                }
                $outputBytes += strlen($buffer);
                if ($outputBytes > self::MAX_OUTPUT_BYTES) {
                    $outputExceeded = true;
                    $process->stop(0);
                }
            });
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        } catch (\Throwable $e) {
            Log::warning('PHP project preview runner failed.', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'PHP preview runner is unavailable.'];
        } finally {
            $cleanup = new Process(['docker', 'rm', '-f', $container]);
            try {
                $cleanup->setTimeout(5)->run();
            } catch (\Throwable $e) {
                Log::warning('Unable to remove PHP preview container.', [
                    'container' => $container,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($timedOut || $outputExceeded || !$process->isSuccessful()) {
            Log::warning('PHP project preview stopped.', [
                'container' => $container,
                'timed_out' => $timedOut,
                'output_exceeded' => $outputExceeded,
            ]);

            return ['ok' => false, 'error' => $timedOut
                ? 'PHP preview exceeded its time limit.'
                : ($outputExceeded ? 'PHP preview output exceeded its limit.' : 'PHP preview failed.')];
        }

        return ['ok' => true, 'output' => $output];
    }
}
