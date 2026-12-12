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
    private const MAX_POST_BYTES = 65536; // Batas data POST form / JSON
    private const IMAGE = 'ide-preview-php:local';

    /** @return array{ok: bool, output?: string, status?: int, content_type?: string, error?: string} */
    public function runPhp(string $workspacePath, string $filePath, Request $request): array
    {
        $root = realpath($workspacePath);
        $entry = realpath($filePath);
        $rootPrefix = $root ? rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';

        if (!$root || !$entry || !is_file($entry) || !str_starts_with($entry, $rootPrefix)) {
            return ['ok' => false, 'error' => 'Preview file is outside the workspace.'];
        }

        $query = (string) $request->getQueryString();
        if (strlen($query) > self::MAX_QUERY_BYTES) {
            return ['ok' => false, 'error' => 'Preview query is too large.'];
        }

        // Ambil data POST/JSON dan raw body untuk php://input
        $rawContent = '';
        $postData = [];
        $method = strtoupper($request->method());

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $rawContent = (string) $request->getContent();
            if (strlen($rawContent) > self::MAX_POST_BYTES) {
                return ['ok' => false, 'error' => 'Preview request body is too large.'];
            }

            $postData = $request->input();
            if (empty($postData) && $rawContent !== '') {
                $decoded = json_decode($rawContent, true);
                if (is_array($decoded)) {
                    $postData = $decoded;
                }
            }
            if (strlen(json_encode($postData)) > self::MAX_POST_BYTES) {
                return ['ok' => false, 'error' => 'Preview POST data is too large.'];
            }
        }

        $relative = ltrim(str_replace('\\', '/', substr($entry, strlen($root))), '/');
        $container = 'ide-preview-' . bin2hex(random_bytes(8));
        $metaDelimiter = '___IDE_PREVIEW_META_' . bin2hex(random_bytes(8)) . '___';

        // Bootstrap PHP dengan dukungan php://input, status code, dan header Content-Type
        $bootstrap = <<<'PHP'
            error_reporting(E_ALL);
            ini_set('display_errors', '1');

            set_error_handler(function($severity, $message, $file, $line) {
                if (!(error_reporting() & $severity)) { return; }
                throw new ErrorException($message, 0, $severity, $file, $line);
            });

            // Sediakan php://input agar file_get_contents('php://input') terbaca di CLI
            class IdePhpInputStream {
                public $context;
                private int $pos = 0;
                private static string $raw = '';

                public static function init(string $raw): void {
                    self::$raw = $raw;
                }

                public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
                    if ($path !== 'php://input') {
                        return false;
                    }
                    $this->pos = 0;
                    return true;
                }

                public function stream_read(int $count): string {
                    $chunk = substr(self::$raw, $this->pos, $count);
                    $this->pos += strlen($chunk);
                    return $chunk;
                }

                public function stream_eof(): bool {
                    return $this->pos >= strlen(self::$raw);
                }

                public function stream_stat(): array {
                    return ['size' => strlen(self::$raw)];
                }

                public function stream_seek(int $offset, int $whence = SEEK_SET): bool {
                    $len = strlen(self::$raw);
                    $newPos = match ($whence) {
                        SEEK_SET => $offset,
                        SEEK_CUR => $this->pos + $offset,
                        SEEK_END => $len + $offset,
                        default => -1,
                    };
                    if ($newPos < 0 || $newPos > $len) {
                        return false;
                    }
                    $this->pos = $newPos;
                    return true;
                }

                public function stream_tell(): int {
                    return $this->pos;
                }
            }

            $rawBodyB64 = (string) getenv('IDE_PREVIEW_RAW_BODY');
            $rawBody = $rawBodyB64 !== '' ? (base64_decode($rawBodyB64, true) ?: '') : '';
            if ($rawBody !== '') {
                IdePhpInputStream::init($rawBody);
                @stream_wrapper_unregister('php');
                @stream_wrapper_register('php', IdePhpInputStream::class);
            }

            parse_str((string) getenv('IDE_PREVIEW_QUERY'), $_GET);
            $rawPost = (string) getenv('IDE_PREVIEW_POST');
            $_POST = $rawPost !== '' ? json_decode($rawPost, true) : [];
            if (!is_array($_POST)) { $_POST = []; }

            $_COOKIE = [];
            $_REQUEST = array_merge($_GET, $_POST);

            $entry = (string) getenv('IDE_PREVIEW_ENTRY');
            $uri = (string) getenv('IDE_PREVIEW_URI');
            $method = (string) getenv('IDE_PREVIEW_METHOD');
            $contentType = (string) getenv('IDE_PREVIEW_CONTENT_TYPE');

            $_SERVER = array_replace($_SERVER, [
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => $uri,
                'QUERY_STRING' => (string) getenv('IDE_PREVIEW_QUERY'),
                'CONTENT_TYPE' => $contentType,
                'HTTP_CONTENT_TYPE' => $contentType,
                'CONTENT_LENGTH' => (string) strlen($rawBody),
                'SCRIPT_FILENAME' => $entry,
                'SCRIPT_NAME' => '/' . basename($entry),
                'PHP_SELF' => '/' . basename($entry),
                'DOCUMENT_ROOT' => '/workspace',
                'SERVER_NAME' => 'preview.local',
                'HTTP_HOST' => 'preview.local',
                'SERVER_PORT' => '80',
                'SERVER_PROTOCOL' => 'HTTP/1.1',
            ]);

            chdir(dirname($entry));

            ob_start();
            $statusCode = 200;
            $detectedContentType = '';

            try {
                include $entry;
                $code = http_response_code();
                if (is_int($code) && $code >= 100 && $code <= 599) {
                    $statusCode = $code;
                }
                foreach (headers_list() as $hdr) {
                    if (stripos($hdr, 'Content-Type:') === 0) {
                        $detectedContentType = trim(substr($hdr, strlen('Content-Type:')));
                    }
                }
            } catch (\Throwable $e) {
                if (ob_get_level() > 0) {
                    ob_clean();
                }
                if (stripos($contentType, 'application/json') !== false) {
                    $statusCode = 500;
                    $detectedContentType = 'application/json; charset=UTF-8';
                    echo json_encode([
                        'error' => $e->getMessage(),
                        'file' => basename($e->getFile()),
                        'line' => $e->getLine(),
                    ]);
                } else {
                    echo '<div style="background:#ffebee;color:#c62828;padding:15px;border:1px solid #ef9a9a;font-family:sans-serif;margin:10px;border-radius:4px;">';
                    echo '<h3>Terjadi Error pada Preview PHP:</h3>';
                    echo '<p><b>Pesan:</b> ' . htmlspecialchars($e->getMessage()) . '</p>';
                    echo '<p><b>File:</b> ' . htmlspecialchars($e->getFile()) . ' (Baris ' . $e->getLine() . ')</p>';
                    echo '</div>';
                }
            }

            $bodyOutput = (string) ob_get_clean();
            $meta = json_encode([
                'status' => $statusCode,
                'content_type' => $detectedContentType,
            ]);
            echo $bodyOutput . getenv('IDE_PREVIEW_META_DELIM') . $meta;
            PHP;

        $process = new Process([
            'docker', 'run', '--rm', '--name', $container,
            '--pull=never', '--network=none', '--memory=128m', '--cpus=0.5', '--pids-limit=32',
            '--mount', 'type=bind,source=' . $root . ',target=/workspace',
            '--workdir=/workspace',
            '--env=IDE_PREVIEW_ENTRY',
            '--env=IDE_PREVIEW_QUERY',
            '--env=IDE_PREVIEW_POST',
            '--env=IDE_PREVIEW_RAW_BODY',
            '--env=IDE_PREVIEW_CONTENT_TYPE',
            '--env=IDE_PREVIEW_URI',
            '--env=IDE_PREVIEW_METHOD',
            '--env=IDE_PREVIEW_META_DELIM',
            self::IMAGE,
            'php', '-d', 'max_execution_time=8', '-d', 'memory_limit=96M',
            '-d', 'display_errors=1', '-r', $bootstrap,
        ]);

        $process->setEnv([
            'IDE_PREVIEW_ENTRY' => '/workspace/' . $relative,
            'IDE_PREVIEW_QUERY' => $query,
            'IDE_PREVIEW_POST' => !empty($postData) ? json_encode($postData) : '',
            'IDE_PREVIEW_RAW_BODY' => $rawContent !== '' ? base64_encode($rawContent) : '',
            'IDE_PREVIEW_CONTENT_TYPE' => (string) $request->header('Content-Type', ''),
            'IDE_PREVIEW_URI' => $request->getRequestUri(),
            'IDE_PREVIEW_METHOD' => $method,
            'IDE_PREVIEW_META_DELIM' => $metaDelimiter,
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
                Log::warning('Unable to remove PHP preview container.', ['error' => $e->getMessage()]);
            }
        }

        if ($timedOut || $outputExceeded || !$process->isSuccessful()) {
            return ['ok' => false, 'error' => $timedOut ? 'PHP preview exceeded its time limit.' : 'PHP preview failed.'];
        }

        $status = 200;
        $contentType = '';
        $delimPos = strrpos($output, $metaDelimiter);

        if ($delimPos !== false) {
            $metaJson = substr($output, $delimPos + strlen($metaDelimiter));
            $output = substr($output, 0, $delimPos);
            $meta = json_decode($metaJson, true);
            if (is_array($meta)) {
                $status = isset($meta['status']) && is_int($meta['status']) ? $meta['status'] : 200;
                $contentType = isset($meta['content_type']) && is_string($meta['content_type']) ? $meta['content_type'] : '';
            }
        }

        return [
            'ok' => true,
            'output' => $output,
            'status' => $status,
            'content_type' => $contentType,
        ];
    }
}
