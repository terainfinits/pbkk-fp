<?php

// Fitur: Linter kode IDE (PHPStan, ESLint, Stylelint, HTMLHint, Python)
// connect with ../../Http/Controllers/Api/AgentIde/LintController.php, ./FileExplorerService.php

namespace App\Services\AgentIde;

use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

class LintService
{
    private const IGNORED_DIRS = ['.git', 'vendor', 'node_modules', '.gemini', 'storage'];

    private const MAX_PROJECT_FILES = 60;

    public function __construct(private FileExplorerService $files) {}

    /**
     * @return array<string, array{available: bool, label: string, extensions: list<string>}>
     */
    public function tools(): array
    {
        return [
            'phpstan' => [
                'available' => is_file(base_path('vendor/phpstan/phpstan/phpstan.phar')),
                'label' => 'PHPStan',
                'extensions' => ['php'],
            ],
            'eslint' => [
                'available' => is_file(base_path('node_modules/eslint/bin/eslint.js')),
                'label' => 'ESLint',
                'extensions' => ['js', 'mjs', 'cjs', 'jsx'],
            ],
            'stylelint' => [
                'available' => is_file(base_path('node_modules/stylelint/bin/stylelint.mjs')),
                'label' => 'Stylelint',
                'extensions' => ['css'],
            ],
            'htmlhint' => [
                'available' => is_file(base_path('node_modules/htmlhint/bin/htmlhint')),
                'label' => 'HTMLHint',
                'extensions' => ['html', 'htm'],
            ],
            'python' => [
                'available' => $this->pythonBinary() !== null,
                'label' => 'Python',
                'extensions' => ['py'],
            ],
        ];
    }

    /**
     * @return list<array{file: string, line: int, column: int, endLine?: int, endColumn?: int, severity: string, source: string, rule: string, message: string}>
     */
    public function lintFile(string $relativePath, ?string $content = null): array
    {
        [$clean, $absolute] = $this->files->safeNewPath($relativePath);
        $clean = str_replace('\\', '/', $clean);
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));

        if (! in_array($ext, ['php', 'js', 'mjs', 'cjs', 'jsx', 'css', 'html', 'htm', 'py'], true)) {
            return [];
        }

        $tempDir = null;
        $targetPath = $absolute;

        try {
            if ($content !== null) {
                $tempDir = storage_path('framework/cache/ide-lint/'.bin2hex(random_bytes(8)));
                File::ensureDirectoryExists($tempDir);
                $basename = basename($clean) ?: 'buffer.'.$ext;
                $targetPath = $tempDir.DIRECTORY_SEPARATOR.$basename;
                File::put($targetPath, $content);
            } elseif (! is_file($targetPath)) {
                return [];
            }

            return match ($ext) {
                'php' => $this->lintPhp([$clean => $targetPath]),
                'js', 'mjs', 'cjs', 'jsx' => $this->lintEslint([$clean => $targetPath]),
                'css' => $this->lintStylelint([$clean => $targetPath]),
                'html', 'htm' => $this->lintHtmlHint([$clean => $targetPath]),
                'py' => $this->lintPython([$clean => $targetPath]),
            };
        } finally {
            if ($tempDir !== null && is_dir($tempDir)) {
                File::deleteDirectory($tempDir);
            }
        }
    }

    /**
     * @return list<array{file: string, line: int, column: int, endLine?: int, endColumn?: int, severity: string, source: string, rule: string, message: string}>
     */
    public function lintProject(): array
    {
        $root = realpath($this->files->basePath());
        if (! $root || ! is_dir($root)) {
            return [];
        }

        $grouped = [
            'php' => [],
            'js' => [],
            'css' => [],
            'html' => [],
            'py' => [],
        ];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $total = 0;
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($total >= self::MAX_PROJECT_FILES) {
                break;
            }
            if (! $item->isFile()) {
                continue;
            }
            $full = $item->getRealPath();
            if (! $full || ! str_starts_with($full, $root.DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($full, strlen($root) + 1));
            $segments = explode('/', $relative);
            if (array_intersect($segments, self::IGNORED_DIRS) !== []) {
                continue;
            }

            $ext = strtolower($item->getExtension());
            if ($ext === 'php') {
                $grouped['php'][$relative] = $full;
                $total++;
            } elseif (in_array($ext, ['js', 'mjs', 'cjs', 'jsx'], true)) {
                $grouped['js'][$relative] = $full;
                $total++;
            } elseif ($ext === 'css') {
                $grouped['css'][$relative] = $full;
                $total++;
            } elseif (in_array($ext, ['html', 'htm'], true)) {
                $grouped['html'][$relative] = $full;
                $total++;
            } elseif ($ext === 'py') {
                $grouped['py'][$relative] = $full;
                $total++;
            }
        }

        $diagnostics = [];
        if ($grouped['php'] !== []) {
            $diagnostics = array_merge($diagnostics, $this->lintPhp($grouped['php']));
        }
        if ($grouped['js'] !== []) {
            $diagnostics = array_merge($diagnostics, $this->lintEslint($grouped['js']));
        }
        if ($grouped['css'] !== []) {
            $diagnostics = array_merge($diagnostics, $this->lintStylelint($grouped['css']));
        }
        if ($grouped['html'] !== []) {
            $diagnostics = array_merge($diagnostics, $this->lintHtmlHint($grouped['html']));
        }
        if ($grouped['py'] !== []) {
            $diagnostics = array_merge($diagnostics, $this->lintPython($grouped['py']));
        }

        usort($diagnostics, fn (array $a, array $b) => [$a['file'], $a['line'], $a['column']] <=> [$b['file'], $b['line'], $b['column']]);

        return $diagnostics;
    }

    /**
     * @param  array<string, string>  $fileMap  relative => absolute
     * @return list<array{file: string, line: int, column: int, severity: string, source: string, rule: string, message: string}>
     */
    private function lintPhp(array $fileMap): array
    {
        $php = $this->phpBinary();
        $diagnostics = [];
        $validForStan = [];

        // Step 1: fast syntax check via `php -l`
        foreach ($fileMap as $relative => $absolute) {
            $proc = new Process([$php, '-l', $absolute]);
            $proc->setTimeout(10)->run();
            if ($proc->getExitCode() !== 0) {
                $out = trim($proc->getErrorOutput().' '.$proc->getOutput());
                $line = 1;
                if (preg_match('/on line (\d+)/i', $out, $m)) {
                    $line = max(1, (int) $m[1]);
                }
                $cleanMsg = preg_replace('/\s+in\s+.+?\s+on line \d+/i', '', $out) ?? $out;
                $cleanMsg = trim(preg_replace('/^(PHP\s+)?(Parse|Fatal)\s+error:\s*/i', '', $cleanMsg) ?? $cleanMsg);
                $diagnostics[] = [
                    'file' => $relative,
                    'line' => $line,
                    'column' => 1,
                    'severity' => 'error',
                    'source' => 'php',
                    'rule' => 'syntax-error',
                    'message' => $cleanMsg !== '' ? $cleanMsg : 'PHP syntax error',
                ];
            } else {
                $validForStan[$relative] = $absolute;
            }
        }

        // Step 2: static analysis via PHPStan
        $phar = base_path('vendor/phpstan/phpstan/phpstan.phar');
        $config = base_path('resources/linters/phpstan-ide.neon');
        if ($validForStan === [] || ! is_file($phar)) {
            return $diagnostics;
        }

        $reverseMap = $this->buildReverseMap($validForStan);
        $args = [
            $php,
            $phar,
            'analyse',
            '--no-progress',
            '--error-format=json',
            '--memory-limit=256M',
        ];
        if (is_file($config)) {
            $args[] = '--configuration='.$config;
        }
        foreach ($validForStan as $absolute) {
            $args[] = $absolute;
        }

        $proc = new Process($args, base_path());
        $proc->setTimeout(25)->run();

        $json = $this->decodeJson($proc->getOutput());
        if (! is_array($json)) {
            return $diagnostics;
        }

        // Standard PHPStan JSON format: { files: { path: { messages: [...] } } }
        if (isset($json['files']) && is_array($json['files'])) {
            foreach ($json['files'] as $reportedPath => $info) {
                if (! is_array($info) || ! isset($info['messages']) || ! is_array($info['messages'])) {
                    continue;
                }
                $relative = $this->matchRelativePath((string) $reportedPath, $reverseMap);
                foreach ($info['messages'] as $msg) {
                    if (! is_array($msg)) {
                        continue;
                    }
                    $diagnostics[] = [
                        'file' => $relative,
                        'line' => max(1, (int) ($msg['line'] ?? 1)),
                        'column' => 1,
                        'severity' => 'error',
                        'source' => 'phpstan',
                        'rule' => (string) ($msg['identifier'] ?? 'phpstan'),
                        'message' => (string) ($msg['message'] ?? 'PHPStan error'),
                    ];
                }
            }
        }

        // Agent-aware / PAO JSON format: { error_details: { path: [ { line, message, identifier } ] } }
        if (isset($json['error_details']) && is_array($json['error_details'])) {
            foreach ($json['error_details'] as $reportedPath => $messages) {
                if (! is_array($messages)) {
                    continue;
                }
                $relative = $this->matchRelativePath((string) $reportedPath, $reverseMap);
                foreach ($messages as $msg) {
                    if (! is_array($msg)) {
                        continue;
                    }
                    $diagnostics[] = [
                        'file' => $relative,
                        'line' => max(1, (int) ($msg['line'] ?? 1)),
                        'column' => 1,
                        'severity' => 'error',
                        'source' => 'phpstan',
                        'rule' => (string) ($msg['identifier'] ?? 'phpstan'),
                        'message' => (string) ($msg['message'] ?? 'PHPStan error'),
                    ];
                }
            }
        }

        return $diagnostics;
    }

    /**
     * @param  array<string, string>  $fileMap  relative => absolute
     * @return list<array{file: string, line: int, column: int, endLine?: int, endColumn?: int, severity: string, source: string, rule: string, message: string}>
     */
    private function lintEslint(array $fileMap): array
    {
        $bin = base_path('node_modules/eslint/bin/eslint.js');
        $config = base_path('resources/linters/eslint.config.mjs');
        if (! is_file($bin)) {
            return [];
        }

        $reverseMap = $this->buildReverseMap($fileMap);
        $args = [
            $this->nodeBinary(),
            $bin,
            '--no-config-lookup',
            '--config', $config,
            '--format', 'json',
            ...array_values($fileMap),
        ];

        $proc = new Process($args, base_path());
        $proc->setTimeout(20)->run();

        $json = $this->decodeJson($proc->getOutput());
        if (! is_array($json)) {
            return [];
        }

        $diagnostics = [];
        foreach ($json as $entry) {
            if (! is_array($entry) || ! isset($entry['messages']) || ! is_array($entry['messages'])) {
                continue;
            }
            $relative = $this->matchRelativePath((string) ($entry['filePath'] ?? ''), $reverseMap);
            foreach ($entry['messages'] as $msg) {
                if (! is_array($msg)) {
                    continue;
                }
                $item = [
                    'file' => $relative,
                    'line' => max(1, (int) ($msg['line'] ?? 1)),
                    'column' => max(1, (int) ($msg['column'] ?? 1)),
                    'severity' => ((int) ($msg['severity'] ?? 2)) >= 2 ? 'error' : 'warning',
                    'source' => 'eslint',
                    'rule' => (string) ($msg['ruleId'] ?? 'parse-error'),
                    'message' => (string) ($msg['message'] ?? 'ESLint issue'),
                ];
                if (isset($msg['endLine'])) {
                    $item['endLine'] = max($item['line'], (int) $msg['endLine']);
                }
                if (isset($msg['endColumn'])) {
                    $item['endColumn'] = max(1, (int) $msg['endColumn']);
                }
                $diagnostics[] = $item;
            }
        }

        return $diagnostics;
    }

    /**
     * @param  array<string, string>  $fileMap  relative => absolute
     * @return list<array{file: string, line: int, column: int, endLine?: int, endColumn?: int, severity: string, source: string, rule: string, message: string}>
     */
    private function lintStylelint(array $fileMap): array
    {
        $bin = base_path('node_modules/stylelint/bin/stylelint.mjs');
        $config = base_path('resources/linters/.stylelintrc.json');
        if (! is_file($bin)) {
            return [];
        }

        $reverseMap = $this->buildReverseMap($fileMap);
        $args = [
            $this->nodeBinary(),
            $bin,
            '--config', $config,
            '--formatter', 'json',
            ...array_values($fileMap),
        ];

        $proc = new Process($args, base_path());
        $proc->setTimeout(20)->run();

        // Stylelint v16+ writes JSON formatter output to stdout or stderr depending on version/flags.
        $raw = trim($proc->getOutput()) !== '' ? $proc->getOutput() : $proc->getErrorOutput();
        $json = $this->decodeJson($raw);
        if (! is_array($json)) {
            return [];
        }

        $diagnostics = [];
        foreach ($json as $entry) {
            if (! is_array($entry) || ! isset($entry['warnings']) || ! is_array($entry['warnings'])) {
                continue;
            }
            $relative = $this->matchRelativePath((string) ($entry['source'] ?? ''), $reverseMap);
            foreach ($entry['warnings'] as $warn) {
                if (! is_array($warn)) {
                    continue;
                }
                $rule = (string) ($warn['rule'] ?? 'stylelint');
                $text = (string) ($warn['text'] ?? 'Stylelint issue');
                $text = preg_replace('/\s*\('.preg_quote($rule, '/').'\)\s*$/', '', $text) ?? $text;
                $item = [
                    'file' => $relative,
                    'line' => max(1, (int) ($warn['line'] ?? 1)),
                    'column' => max(1, (int) ($warn['column'] ?? 1)),
                    'severity' => ($warn['severity'] ?? 'error') === 'warning' ? 'warning' : 'error',
                    'source' => 'stylelint',
                    'rule' => $rule,
                    'message' => trim($text),
                ];
                if (isset($warn['endLine'])) {
                    $item['endLine'] = max($item['line'], (int) $warn['endLine']);
                }
                if (isset($warn['endColumn'])) {
                    $item['endColumn'] = max(1, (int) $warn['endColumn']);
                }
                $diagnostics[] = $item;
            }
        }

        return $diagnostics;
    }

    /**
     * @param  array<string, string>  $fileMap  relative => absolute
     * @return list<array{file: string, line: int, column: int, severity: string, source: string, rule: string, message: string}>
     */
    private function lintHtmlHint(array $fileMap): array
    {
        $bin = base_path('node_modules/htmlhint/bin/htmlhint');
        $config = base_path('resources/linters/.htmlhintrc');
        if (! is_file($bin)) {
            return [];
        }

        $reverseMap = $this->buildReverseMap($fileMap);
        $args = [
            $this->nodeBinary(),
            $bin,
            '--config', $config,
            '--format', 'json',
            ...array_values($fileMap),
        ];

        $proc = new Process($args, base_path());
        $proc->setTimeout(20)->run();

        $json = $this->decodeJson($proc->getOutput());
        if (! is_array($json)) {
            return [];
        }

        $diagnostics = [];
        foreach ($json as $entry) {
            if (! is_array($entry) || ! isset($entry['messages']) || ! is_array($entry['messages'])) {
                continue;
            }
            $relative = $this->matchRelativePath((string) ($entry['file'] ?? ''), $reverseMap);
            foreach ($entry['messages'] as $msg) {
                if (! is_array($msg)) {
                    continue;
                }
                $ruleId = is_array($msg['rule'] ?? null)
                    ? (string) ($msg['rule']['id'] ?? 'htmlhint')
                    : (string) ($msg['rule'] ?? 'htmlhint');
                $diagnostics[] = [
                    'file' => $relative,
                    'line' => max(1, (int) ($msg['line'] ?? 1)),
                    'column' => max(1, (int) ($msg['col'] ?? 1)),
                    'severity' => ($msg['type'] ?? 'error') === 'warning' ? 'warning' : 'error',
                    'source' => 'htmlhint',
                    'rule' => $ruleId,
                    'message' => (string) ($msg['message'] ?? 'HTMLHint issue'),
                ];
            }
        }

        return $diagnostics;
    }

    /**
     * Syntax & AST check for Python files using the system Python interpreter.
     *
     * @param  array<string, string>  $fileMap  relative => absolute
     * @return list<array{file: string, line: int, column: int, severity: string, source: string, rule: string, message: string}>
     */
    private function lintPython(array $fileMap): array
    {
        $python = $this->pythonBinary();
        if ($python === null) {
            return [];
        }

        $script = <<<'PY'
import ast, json, sys
issues = []
for path in sys.argv[1:]:
    try:
        with open(path, 'r', encoding='utf-8', errors='replace') as fh:
            src = fh.read()
        ast.parse(src, filename=path)
    except SyntaxError as exc:
        issues.append({
            'file': path,
            'line': max(1, int(exc.lineno or 1)),
            'column': max(1, int(exc.offset or 1)),
            'rule': type(exc).__name__,
            'message': str(exc.msg or 'Python syntax error'),
        })
print(json.dumps(issues))
PY;

        $reverseMap = $this->buildReverseMap($fileMap);
        $proc = new Process([$python, '-c', $script, ...array_values($fileMap)], base_path());
        $proc->setTimeout(15)->run();

        $json = $this->decodeJson($proc->getOutput());
        if (! is_array($json)) {
            return [];
        }

        $diagnostics = [];
        foreach ($json as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $diagnostics[] = [
                'file' => $this->matchRelativePath((string) ($entry['file'] ?? ''), $reverseMap),
                'line' => max(1, (int) ($entry['line'] ?? 1)),
                'column' => max(1, (int) ($entry['column'] ?? 1)),
                'severity' => 'error',
                'source' => 'python',
                'rule' => (string) ($entry['rule'] ?? 'SyntaxError'),
                'message' => (string) ($entry['message'] ?? 'Python syntax error'),
            ];
        }

        return $diagnostics;
    }

    private ?string $cachedPython = null;

    private bool $pythonChecked = false;

    private function pythonBinary(): ?string
    {
        if ($this->pythonChecked) {
            return $this->cachedPython;
        }
        $this->pythonChecked = true;

        $candidates = PHP_OS_FAMILY === 'Windows' ? ['python', 'python3'] : ['python3', 'python'];
        foreach ($candidates as $bin) {
            $proc = new Process([$bin, '--version']);
            try {
                if ($proc->setTimeout(4)->run() === 0) {
                    $this->cachedPython = $bin;

                    return $bin;
                }
            } catch (\Throwable) {
                // try next candidate
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $fileMap
     * @return array<string, string>
     */
    private function buildReverseMap(array $fileMap): array
    {
        $reverse = [];
        foreach ($fileMap as $relative => $absolute) {
            $normalized = $this->normalizeKey($absolute);
            $reverse[$normalized] = $relative;
            $real = realpath($absolute);
            if ($real) {
                $reverse[$this->normalizeKey($real)] = $relative;
            }
        }

        return $reverse;
    }

    /**
     * @param  array<string, string>  $reverseMap
     */
    private function matchRelativePath(string $reportedPath, array $reverseMap): string
    {
        $key = $this->normalizeKey($reportedPath);
        if (isset($reverseMap[$key])) {
            return $reverseMap[$key];
        }
        $real = realpath($reportedPath);
        if ($real && isset($reverseMap[$this->normalizeKey($real)])) {
            return $reverseMap[$this->normalizeKey($real)];
        }
        if (count($reverseMap) === 1) {
            return array_values($reverseMap)[0];
        }

        return basename($reportedPath);
    }

    private function normalizeKey(string $path): string
    {
        $norm = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($norm) : $norm;
    }

    private function decodeJson(string $raw): mixed
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if ($decoded !== null) {
            return $decoded;
        }
        // Fallback: extract first JSON array/object if CLI printed leading warnings
        $firstObj = strpos($trimmed, '{');
        $firstArr = strpos($trimmed, '[');
        $start = match (true) {
            $firstObj === false => $firstArr,
            $firstArr === false => $firstObj,
            default => min($firstObj, $firstArr),
        };
        if ($start === false) {
            return null;
        }

        return json_decode(substr($trimmed, $start), true);
    }

    private function phpBinary(): string
    {
        $bin = PHP_BINARY;
        $base = strtolower(basename($bin));
        if (str_starts_with($base, 'php') && ! str_contains($base, 'fpm') && ! str_contains($base, 'cgi')) {
            return $bin;
        }

        $candidate = dirname($bin).DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');

        return is_file($candidate) ? $candidate : 'php';
    }

    private function nodeBinary(): string
    {
        return 'node';
    }
}
