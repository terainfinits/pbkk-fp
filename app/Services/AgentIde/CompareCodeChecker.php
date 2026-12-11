<?php
// Fitur: Mode bandingkan model
// connect with ./LintService.php, ./KernelRunnerService.php, ../../Models/ComparisonAnswer.php
// connect with ../../Http/Controllers/Api/AgentIde/CompareController.php

namespace App\Services\AgentIde;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Objective checks for compare mode: the largest code block in an answer is
 * linted and, for Python, JavaScript and PHP, run in the Docker sandbox
 * (no network, limited memory and CPU, 30 s timeout).
 *
 * A check the environment could not perform (sandbox missing, a package the
 * sandbox does not have, a script waiting for input) is "skipped" and does
 * not count, so an answer is never penalised for the IDE's setup.
 */
class CompareCodeChecker
{
    /** Fence language => file extension the linter understands. */
    private const LINT_EXTENSIONS = [
        'php' => 'php', 'javascript' => 'js', 'js' => 'js', 'jsx' => 'jsx', 'mjs' => 'mjs',
        'css' => 'css', 'html' => 'html', 'htm' => 'html',
    ];

    private const LINT_TOOLS = ['php' => 'phpstan', 'js' => 'eslint', 'jsx' => 'eslint', 'mjs' => 'eslint', 'css' => 'stylelint', 'html' => 'htmlhint'];

    /** Fence language => kernel language. */
    private const RUN_LANGUAGES = [
        'python' => 'python', 'py' => 'python', 'python3' => 'python',
        'javascript' => 'javascript', 'js' => 'javascript', 'node' => 'javascript',
        'php' => 'php',
    ];

    private const RUNTIME_LABELS = ['python' => 'Python', 'javascript' => 'Node.js', 'php' => 'PHP'];

    /** Failures caused by the sandbox rather than the code. */
    private const ENVIRONMENT_ERRORS = '/ModuleNotFoundError|No module named|Cannot find module|ERR_MODULE_NOT_FOUND|EOFError|Unable to find image|Cannot connect to the Docker daemon|permission denied while trying to connect|docker: /i';

    public function __construct(private LintService $lint, private KernelRunnerService $kernel)
    {
    }

    /**
     * The largest fenced code block in a language that can be linted or run.
     *
     * @return array{language: string, code: string}|null
     */
    public static function pickBlock(string $text): ?array
    {
        preg_match_all('/```([\w+#.-]*)[^\n]*\n(.*?)```/s', $text, $matches, PREG_SET_ORDER);

        $best = null;
        foreach ($matches as $match) {
            $language = strtolower($match[1]);
            $code = rtrim($match[2]);
            if (trim($code) === '' || (! isset(self::LINT_EXTENSIONS[$language]) && ! isset(self::RUN_LANGUAGES[$language]))) {
                continue;
            }
            if ($best === null || strlen($code) > strlen($best['code'])) {
                $best = ['language' => $language, 'code' => $code];
            }
        }

        return $best;
    }

    /**
     * @return array{checks: list<array{id: string, label: string, status: string, detail: string}>, score: ?int}
     */
    public function check(string $text): array
    {
        $block = self::pickBlock($text);
        if ($block === null) {
            return ['checks' => [], 'score' => null];
        }

        $checks = [];
        if (isset(self::LINT_EXTENSIONS[$block['language']])) {
            $checks[] = $this->lintCheck($block);
        }
        if (isset(self::RUN_LANGUAGES[$block['language']])) {
            $checks[] = $this->runCheck($block);
        }

        $counted = array_filter($checks, fn (array $check) => $check['status'] !== 'skipped');
        $passed = array_filter($counted, fn (array $check) => $check['status'] === 'pass');

        return [
            'checks' => $checks,
            'score' => $counted === [] ? null : (int) round(100 * count($passed) / count($counted)),
        ];
    }

    /**
     * One line per check, for the judge prompt.
     *
     * @param  list<array{id?: string, label: string, status: string, detail: string}>  $checks
     */
    public static function describe(array $checks): string
    {
        return implode('; ', array_map(
            fn (array $check) => "{$check['label']}: ".match ($check['status']) {
                'pass' => 'passed',
                'fail' => 'FAILED ('.$check['detail'].')',
                default => 'not run',
            },
            $checks,
        ));
    }

    /**
     * @param  array{language: string, code: string}  $block
     * @return array{id: string, label: string, status: string, detail: string}
     */
    private function lintCheck(array $block): array
    {
        $extension = self::LINT_EXTENSIONS[$block['language']];
        $tool = self::LINT_TOOLS[$extension];
        $toolInfo = $this->lint->tools()[$tool] ?? ['available' => false, 'label' => $tool];
        $label = 'Lint ('.($extension === 'php' ? 'php -l + PHPStan' : $toolInfo['label']).')';

        // php -l always works; the other linters need their package installed.
        if ($extension !== 'php' && ! $toolInfo['available']) {
            return ['id' => 'lint', 'label' => $label, 'status' => 'skipped', 'detail' => "{$toolInfo['label']} tidak terpasang di server."];
        }

        try {
            $diagnostics = $this->lint->lintFile("compare-check.{$extension}", $this->prepare($block));
        } catch (Throwable $e) {
            Log::warning('Compare lint check failed', ['exception' => $e::class]);

            return ['id' => 'lint', 'label' => $label, 'status' => 'skipped', 'detail' => 'Linter gagal dijalankan.'];
        }

        $errors = array_values(array_filter($diagnostics, fn (array $d) => $d['severity'] === 'error'));
        if ($errors === []) {
            $warnings = count($diagnostics);

            return ['id' => 'lint', 'label' => $label, 'status' => 'pass', 'detail' => $warnings > 0 ? "Lolos, {$warnings} peringatan." : 'Tidak ada masalah.'];
        }

        return [
            'id' => 'lint',
            'label' => $label,
            'status' => 'fail',
            'detail' => count($errors).' error · baris '.$errors[0]['line'].': '.Str::limit($errors[0]['message'], 160),
        ];
    }

    /**
     * @param  array{language: string, code: string}  $block
     * @return array{id: string, label: string, status: string, detail: string}
     */
    private function runCheck(array $block): array
    {
        $language = self::RUN_LANGUAGES[$block['language']];
        $label = 'Jalan di sandbox ('.self::RUNTIME_LABELS[$language].')';

        try {
            $result = $this->kernel->run($this->prepare($block), $language, '', base_path());
        } catch (Throwable $e) {
            Log::warning('Compare run check failed', ['exception' => $e::class]);

            return ['id' => 'run', 'label' => $label, 'status' => 'skipped', 'detail' => 'Sandbox tidak dapat dijalankan.'];
        }

        if (! empty($result['ok'])) {
            $ms = isset($result['executionTimeMs']) ? ' dalam '.round((float) $result['executionTimeMs']).' ms' : '';

            return ['id' => 'run', 'label' => $label, 'status' => 'pass', 'detail' => "Selesai tanpa error{$ms}."];
        }

        $stderr = trim((string) ($result['stderr'] ?? ''));
        $error = trim((string) ($result['error'] ?? ''));
        $exitCode = $result['exitCode'] ?? null;

        // Exit codes 125–127 come from Docker itself, not from the code.
        if ((is_int($exitCode) && $exitCode >= 125) || preg_match(self::ENVIRONMENT_ERRORS, $stderr.' '.$error)) {
            return [
                'id' => 'run',
                'label' => $label,
                'status' => 'skipped',
                'detail' => 'Tidak dihitung: sandbox belum siap, atau kode butuh paket/input yang tidak tersedia.',
            ];
        }

        // The last line of a traceback names the error, e.g. "NameError: name 'x' is not defined".
        $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr !== '' ? $stderr : $error))));
        $message = $lines === [] ? 'Gagal dijalankan.' : end($lines);

        return ['id' => 'run', 'label' => $label, 'status' => 'fail', 'detail' => Str::limit($message, 160)];
    }

    /**
     * PHP snippets often omit the opening tag, and without it PHP echoes the
     * source instead of running it.
     *
     * @param  array{language: string, code: string}  $block
     */
    private function prepare(array $block): string
    {
        if ($block['language'] === 'php' && ! preg_match('/^\s*<\?php/', $block['code'])) {
            return "<?php\n".$block['code'];
        }

        return $block['code'];
    }
}
