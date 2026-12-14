<?php
// Fitur: Harness tugas coding dengan siklus dinamis dan contoh format valid
// connect with ../../config/queue.php, ../../database/migrations/2026_11_14_000000_create_harness_tables.php
// connect with ../Http/Controllers/HarnessController.php, ../Services/Harness/Repository.php, ../Services/Harness/SenopatiAgent.php
// connect with ../Services/Harness/Tools.php

namespace App\Jobs;

use App\Services\Harness\AgentAction;
use App\Services\Harness\Repository;
use App\Services\Harness\Tools;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use App\Services\Harness\SenopatiAgent;
use RuntimeException;
use Throwable;

class RunCodingAgent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 620;
    public bool $failOnTimeout = true;

    public function __construct(public int $runId) {}

    private function row()
    {
        return DB::table('agent_runs')->where('id', $this->runId);
    }

    private int $turn = 0;
    private string $activity = 'run';
    private ?string $runtimeApiKey = null;

    private function redactSecrets(string $text): string
    {
        foreach ([config('services.senopati.api_key'), $this->runtimeApiKey] as $key) {
            if (is_string($key) && $key !== '') {
                $text = str_replace($key, '[redacted]', $text);
            }
        }
        return (string) preg_replace('/Authorization\s*[:=][^\r\n]*/i', '[redacted]', $text);
    }

    private function event(string $kind, string $message, ?int $code = null, ?int $duration = null): void
    {
        $message = $this->redactSecrets($message);
        DB::table('run_events')->insert(['agent_run_id' => $this->runId, 'kind' => $kind,
            'time_ms' => (int) (microtime(true) * 1000), 'turn' => $this->turn, 'activity' => $this->activity,
            'duration_ms' => $duration, 'message' => mb_scrub(substr($message, 0, 14000)), 'exit_code' => $code]);
    }

    private function trace(string $kind, string $text): void
    {
        $text = preg_replace('~<think>.*?(?:</think>|$)~is', '[disembunyikan]', $text);
        $text = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=:-]+/i', 'Bearer [redacted]', $text);
        $text = preg_replace('/((?:api[_-]?key|password|access[_-]?token|client[_-]?secret)["\']?\s*[:=]\s*["\']?)[^\s"\',}]+/i', '$1[redacted]', $text);
        if (strlen($text) > 13500) {
            $text = mb_strcut($text, 0, 13500, 'UTF-8')."\n[Rekaman dipotong]";
        }
        $this->event($kind, $text);
    }

    private function dockerAvailable(?string $image): bool
    {
        if (!$image || $image === 'none') {
            return false;
        }
        try {
            return (new \Symfony\Component\Process\Process(['docker', 'image', 'inspect', '--format', '{{.Id}}', $image]))
                ->setTimeout(5)->run() === 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Membersihkan teks model dari teks bebas atau blok markdown agar menjadi JSON valid.
     */
    private function sanitizeRawJson(string $raw): string
    {
        $clean = trim($raw);
        if (str_starts_with($clean, '```')) {
            $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean);
            $clean = preg_replace('/\s*```$/', '', $clean);
            $clean = trim($clean);
        }

        if (!str_starts_with($clean, '{')) {
            $firstBrace = strpos($clean, '{');
            $lastBrace = strrpos($clean, '}');
            if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                $clean = trim(substr($clean, $firstBrace, ($lastBrace - $firstBrace) + 1));
            }
        }

        return $clean;
    }

    public function handle(Repository $repo, Tools $tools): void
    {
        if (!$this->row()->where('status', 'queued')->update(['status' => 'running', 'stop_reason' => null, 'updated_at' => now()])) {
            return;
        }
        $run = $this->row()->first();
        $space = DB::table('workspaces')->find($run->workspace_id);
        $deadline = time() + 600;
        $check = function () use ($deadline) {
            if (time() >= $deadline || $this->row()->value('status') !== 'running') {
                throw new RuntimeException('Run dibatalkan atau waktu habis.');
            }
        };

        try {
            $discarded = false;
            $dir = $repo->checkout($run, $space);
            $skipDocker = (bool) config('services.ide_runner_optional') && !$this->dockerAvailable($space->image);
            $images = ['test' => $space->image] + json_decode($space->extra_checks ?? '[]', true);

            // --- SYSTEM PROMPT DENGAN CONTOH VALID & ATURAN KRITIS ---
            $system = "STRICT RULE: Output EXACTLY ONE valid JSON object per turn. NO preamble, NO markdown code blocks, NO explanatory text.\n";
            $system .= "PERAN ANDA: Anda adalah AI Agent Coding profesional yang bertugas membantu pengguna untuk merancang, membuat, memperbaiki, atau memodifikasi kode di dalam repositori proyek ini dengan akurat dan bersih.\n\n";
            $system .= "Tersedia tools dan contoh formatnya:\n";
            $system .= "1. {\"tool\":\"list\", \"progress\":\"...\"}\n";
            $system .= "2. {\"tool\":\"search\", \"text\":\"keyword\", \"progress\":\"...\"}\n";
            $system .= "3. {\"tool\":\"read\", \"path\":\"file.txt\", \"start\":1, \"count\":100, \"progress\":\"...\"}\n";
            $system .= "4. {\"tool\":\"plan\", \"goal\":\"...\", \"files\":[\"file.txt\"], \"steps\":[\"langkah 1\", \"langkah 2\"], \"criteria\":[{\"description\":\"syarat 1\",\"check\":\"manual\"}], \"progress\":\"...\"}\n";
            $system .= "5. {\"tool\":\"edit\", \"path\":\"file.txt\", \"old\":\"\", \"new\":\"isi file...\", \"progress\":\"...\"} (Gunakan old:\"\" untuk buat file baru)\n";
            $system .= "6. {\"tool\":\"test\", \"progress\":\"...\"}\n";
            $system .= "7. {\"tool\":\"finish\", \"summary\":\"...\", \"evidence\":[\"bukti 1\"], \"progress\":\"...\"}\n\n";
            $system .= "ATURAN KRITIS:\n";
            $system .= "- \"steps\" pada plan WAJIB berupa array string: [\"langkah 1\", \"langkah 2\"].\n";
            $system .= "- \"criteria\" pada plan WAJIB berupa array objek: [{\"description\": \"...\", \"check\": \"manual\"}].\n";
            $system .= "- Jumlah item \"evidence\" pada finish WAJIB sama persis dengan jumlah \"criteria\" pada plan.\n";
            $system .= "SIKLUS KERJA: 1. Inspeksi file. 2. Kirim plan awal. 3. Eksekusi aksi (edit/search/test). 4. Update plan jika perlu. 5. Selesaikan dengan finish jika kriteria tercapai.";

            $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $run->task]];
            if ($run->clarifications) {
                $messages[] = ['role' => 'user', 'content' => $run->clarifications];
            }

            $this->row()->update(['phase' => 'planning']);
            $plan = $evidence = null;
            $inspected = false;
            $invalid = 0;
            $status = 'review';
            $reason = 'step_limit';
            $revision = hash('sha256', $repo->patch($dir));

            if (in_array('AGENTS.md', $tools->files($dir), true)) {
                $messages[] = ['role' => 'user', 'content' => "Repository instructions:\n".$tools->read($dir, 'AGENTS.md')];
            }

            $failedTests = 0;
            $testCode = null;
            $testState = 'not_run';
            $hasChanges = false;

            $agent = app(SenopatiAgent::class);
            if (!empty($run->api_key_encrypted)) {
                try {
                    $this->runtimeApiKey = \Illuminate\Support\Facades\Crypt::decryptString($run->api_key_encrypted);
                } catch (Throwable) {
                    $this->runtimeApiKey = null;
                }
            }
            $agent->configure($run->provider ?? 'senopati', $run->model ?? null, $this->runtimeApiKey);

            $agent->recordBodies(function (string $direction, string $body, ?int $status) {
                $body = $this->redactSecrets($body);
                $directory = storage_path('app/private/harness-transcripts/'.$this->runId);
                File::ensureDirectoryExists($directory);
                File::put($directory.'/'.$this->activity.'-'.$direction.'.txt', $body);
                $this->event('raw_'.$direction, $direction === 'request' ? 'Request HTTP ke model' : 'Response HTTP '.$status);
            });

            $recorded = 0;
            for ($step = 0; $step < 30; $step++) {
                $check();
                $instruction = !$inspected ? 'Inspeksi repo atau buat plan awal.' :
                    (!$plan ? 'Kirim plan Anda menggunakan tool {"tool":"plan", ...} dengan format steps dan criteria yang valid.' :
                    'Lanjutkan siklus aksi (edit/read/test), update plan jika perlu, atau panggil finish jika selesai.');

                $this->turn = $step + 1;
                $this->activity = 'provider-'.bin2hex(random_bytes(6));
                $request = [...$messages, ['role' => 'user', 'content' => $instruction]];

                foreach (array_slice($messages, $recorded) as $message) {
                    $this->trace('trace_message', $message['role']."\n".$message['content']);
                }
                $recorded = count($messages);
                $this->trace('trace_instruction', $instruction);

                for ($attempt = 1; ; $attempt++) {
                    $started = hrtime(true);
                    $this->event('provider_wait', $attempt === 1 ? 'Menunggu respons model' : "Menunggu respons model (percobaan $attempt)");
                    try {
                        $raw = $agent->next($request, max(1, min(120, $deadline - time())));
                        break;
                    } catch (Throwable $e) {
                        $elapsed = (int) ((hrtime(true)-$started)/1e6);
                        if ($e instanceof \App\Services\Harness\ProviderUnavailable && $attempt < 3 && $deadline - time() > 30) {
                            $this->event('provider_retry', $e->getMessage().' Mencoba lagi.', null, $elapsed);
                            $check();
                            sleep(min(5 * $attempt, 10));
                            continue;
                        }
                        $this->event('provider_failed', $e->getMessage(), null, $elapsed);
                        throw $e;
                    }
                }

                $this->event('provider_done', 'Respons model diterima', null, (int) ((hrtime(true)-$started)/1e6));
                $this->trace('trace_reply', $raw);
                $this->activity = 'action-'.bin2hex(random_bytes(6));
                $check();

                try {
                    $sanitizedRaw = $this->sanitizeRawJson($raw);
                    $a = AgentAction::parse($sanitizedRaw, array_keys($images));
                    $tool = $a['tool'];
                    $path = $a['path'] ?? '';

                    $label = match ($tool) {
                        'read' => "Membaca $path", 'edit' => "Mengedit $path", 'patch' => 'Menerapkan patch',
                        'list' => 'Memeriksa daftar file', 'search' => 'Mencari teks dalam repository',
                        'plan' => 'Memperbarui / Menyusun rencana', 'ask' => 'Meminta klarifikasi',
                        'finish' => 'Memeriksa syarat selesai', 'test' => 'Menjalankan tes di Docker',
                    };
                    $this->event('requested', $a['progress'] ?? $label);

                    if ($tool === 'ask') {
                        $this->row()->update(['question' => $a['question']]);
                        $this->event('completed', 'Menunggu jawaban pengguna');
                        $reason = 'question';
                        $status = 'awaiting_input';
                        break;
                    }

                    if ($tool === 'plan') {
                        $plan = $a;
                        $this->row()->update(['plan' => json_encode($plan), 'phase' => 'coding']);
                        $result = 'Rencana berhasil diperbarui/diterima. Lanjutkan aksi berikutnya.';
                    }
                    elseif ($tool === 'finish') {
                        if (!$plan) {
                            throw new RuntimeException('Susun plan terlebih dahulu sebelum finish.');
                        }
                        if (isset($a['evidence']) && isset($plan['criteria']) && count($a['evidence']) !== count($plan['criteria'])) {
                            throw new RuntimeException('Jumlah evidence harus sama persis dengan jumlah criteria dalam plan.');
                        }
                        $evidence = $a;
                        $manual = $plan ? in_array('manual', array_column($plan['criteria'] ?? [], 'check'), true) : true;

                        if ($skipDocker || $testState === 'passed' || $testState === 'skipped') {
                            $status = $manual ? 'review' : 'verified';
                            $reason = $manual ? 'manual_check_required' : 'completed';
                            $this->event('completed', 'Tugas selesai dan diverifikasi.');
                            break;
                        }
                        $status = 'review';
                        $reason = 'completed_review';
                        $this->event('completed', 'Selesai untuk ditinjau.');
                        break;
                    }
                    else {
                        if (in_array($tool, ['read', 'list', 'search'], true)) {
                            $inspected = true;
                        }

                        $result = match ($tool) {
                            'list' => implode("\n", $tools->files($dir)),
                            'search' => $tools->search($dir, $a['text'] ?? ''),
                            'read' => $tools->read($dir, $a['path'] ?? '', $a['start'] ?? 1, $a['count'] ?? 250),
                            'patch' => $repo->applyToolPatch($dir, $a['patch'] ?? ''),
                            'edit' => $tools->edit($dir, $a['path'], (string) ($a['old'] ?? ''), $a['new']),
                            'test' => null,
                            default => throw new RuntimeException("Tool tidak dikenal: {$tool}"),
                        };

                        if (in_array($tool, ['patch', 'edit'], true)) {
                            $livePatch = $repo->patch($dir);
                            $revision = hash('sha256', $livePatch);
                            $hasChanges = $livePatch !== '';
                            $liveChanges = json_encode($repo->changes($dir), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                            $this->row()->update(['revision' => $revision, 'checks' => null, 'patch' => $livePatch, 'changes' => $liveChanges]);
                            $testCode = null;
                            $testState = 'not_run';
                            $result = 'Perubahan file berhasil diterapkan ke worktree.';
                        }

                        if ($tool === 'test') {
                            if ($skipDocker) {
                                $result = 'Docker runner tidak tersedia (mode opsional/tanpa Docker). Tes dilewati.';
                                $testState = 'skipped';
                            } else {
                                $this->row()->update(['phase' => 'testing']);
                                $snapshot = $dir.'-snapshot';
                                File::ensureDirectoryExists($snapshot);
                                try {
                                    $repo->git($dir, ['checkout-index', '--all', '--prefix='.str_replace('\\', '/', $snapshot).'/']);
                                    $checks = [];
                                    $revisionCode = 0;
                                    $result = '';
                                    foreach ($images as $name => $image) {
                                        $check();
                                        $runner = clone $space;
                                        $runner->image = $image;
                                        [$code, $output] = $tools->test($snapshot, $runner, $run->id, $check);
                                        $checkStatus = $code === null ? 'skipped' : ($code === 0 ? 'passed' : 'failed');
                                        $checks[$name] = ['revision' => $revision, 'exit_code' => $code, 'status' => $checkStatus];
                                        $this->event('test', "$name exit_code=$code\n".substr($output, -4000), $code);
                                        $result .= "$name exit_code=$code\n".substr($output, -4000)."\n";
                                        if ($code !== null && $code !== 0) {
                                            $revisionCode = $code;
                                        }
                                    }
                                    $testCode = $revisionCode;
                                    $testState = $testCode === 0 ? 'passed' : 'failed';
                                    $this->row()->update(['revision' => $revision, 'checks' => json_encode($checks), 'phase' => 'coding']);
                                } finally {
                                    File::deleteDirectory($snapshot);
                                }
                            }
                        }
                    }

                    $this->event('completed', "$label berhasil dieksekusi.");
                    $invalid = 0;
                } catch (Throwable $e) {
                    $result = 'Tool error: '.$e->getMessage().' (Pastikan output turn ini HANYA berupa objek JSON murni tanpa teks bebas).';
                    $this->event('tool_error', $result);
                    if (++$invalid >= 4) {
                        $reason = 'invalid_actions';
                        break;
                    }
                }

                $this->trace('trace_result', (string) $result);
                $messages[] = ['role' => 'assistant', 'content' => substr((string) $raw, 0, 12000)];
                $messages[] = ['role' => 'user', 'content' => mb_scrub(substr((string) $result, 0, 12000))];
            }

            $check();
            $patch = $repo->patch($dir);
            $changes = $repo->changes($dir);
            $repo->discard($space, $this->runId);
            $discarded = true;

            $changesJson = json_encode($changes, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $resultPayload = [
                'status' => $status, 'patch' => $patch,
                'phase' => $status === 'awaiting_input' ? 'planning' : 'review', 'revision' => $revision,
                'stop_reason' => $reason, 'evidence' => $evidence ? json_encode($evidence) : null,
                'changes' => $changesJson
            ];

            $this->row()->where('status', 'running')->update($resultPayload);

        } catch (Throwable $e) {
            $this->failed($e);
        } finally {
            $this->row()->where('status', 'cancelling')->update(['status' => 'cancelled', 'stop_reason' => 'cancelled', 'active' => null]);
            if ($this->row()->value('status') !== 'awaiting_input') {
                $this->row()->update(['api_key_encrypted' => null]);
            }
            if (!$discarded) {
                $repo->discard($space, $this->runId);
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        if ($this->row()->whereIn('status', ['running', 'queued'])->update(['status' => 'failed', 'active' => null])) {
            $this->event('error', $e?->getMessage() ?? 'Worker terputus.');
        }
    }
}
