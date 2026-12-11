<?php
// Fitur: Harness tugas coding
// connect with ../../../database/migrations/2026_11_14_000000_create_harness_tables.php, ../../../routes/harness.php, ../../Jobs/RunCodingAgent.php
// connect with ../../Services/Harness/Repository.php, ./Controller.php

namespace App\Http\Controllers;

use App\Jobs\RunCodingAgent;
use App\Services\Harness\Repository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class HarnessController extends Controller
{
    public function index(Request $request)
    {
        $uid = $request->user()->id;
        $spaces = DB::table('workspaces')
            ->where(function ($q) use ($uid) {
                $q->where('user_id', $uid)
                    ->orWhereIn('id', DB::table('project_members')->where('user_id', $uid)->select('workspace_id'));
            })
            ->get(['id', 'name']);
        foreach ($spaces as $space) {
            $space->latest = DB::table('agent_runs')->where('workspace_id', $space->id)->max('id');
        }
        return response()->json($spaces);
    }

    public function startFolder(Request $request, Repository $repo)
    {
        return $this->start($request, app(\App\Services\AgentIde\Projects::class)->folderWorkspace(), $repo);
    }

    public function start(Request $request, int $workspace, Repository $repo)
    {
        $validated = $request->validate([
            'task' => 'required|string|max:8000',
            'provider' => 'nullable|string|in:senopati,gemini,gpt,claude,deepseek,kimi,ollama_cloud',
            'model' => 'nullable|string|max:120',
            'api_key' => 'nullable|string|max:500',
        ]);
        $task = $validated['task'];
        $provider = $validated['provider'] ?? 'senopati';
        $model = isset($validated['model']) && trim($validated['model']) !== '' ? trim($validated['model']) : null;
        $apiKey = isset($validated['api_key']) && trim($validated['api_key']) !== '' ? trim($validated['api_key']) : null;
        if (!in_array($provider, ['senopati', 'ollama_cloud'], true) && $apiKey === null) {
            abort(422, 'Masukkan API Key untuk provider ini di menu API Keys terlebih dahulu.');
        }
        $encryptedKey = $apiKey !== null ? Crypt::encryptString($apiKey) : null;
        $space = app(\App\Services\AgentIde\Projects::class)->accessibleWorkspace($workspace);
        abort_unless($space, 404);
        $reason = app(\App\Services\AgentIde\Projects::class)->reason($space->path, $space->image);
        abort_if($reason !== null, 409, $reason ?? '');
        try {
            $base = \App\Services\Harness\FolderWorkspace::matches($space->path) ? 'folder' : $repo->cleanHead($space->path);
        } catch (\RuntimeException $e) {
            abort(409, $e->getMessage());
        }
        try {
            $id = DB::transaction(function () use ($workspace, $task, $base, $provider, $model, $encryptedKey) {
                DB::table('agent_runs')->where('workspace_id', $workspace)
                    ->where('status', 'review')->where('active', true)
                    ->where(fn ($query) => $query->whereNull('patch')->orWhere('patch', ''))
                    ->update(['active' => null]);

                $id = DB::table('agent_runs')->insertGetId([
                    'workspace_id' => $workspace,
                    'task' => $task,
                    'provider' => $provider,
                    'model' => $model,
                    'api_key_encrypted' => $encryptedKey,
                    'base' => $base,
                    'active' => true,
                    'status' => 'queued',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('run_events')->insert(['agent_run_id' => $id, 'kind' => 'queued', 'message' => 'Menunggu worker',
                    'time_ms' => (int) (microtime(true)*1000), 'activity' => 'queue']);
                $this->enqueue($id);
                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Selesaikan run aktif terlebih dahulu.');
        }
        return response()->json(['id' => $id, 'workspace' => $workspace], 202);
    }

    private function enqueue(int $id): void
    {
        $connection = config('queue.harness_mode') === 'local' ? 'database' : config('queue.default');
        RunCodingAgent::dispatch($id)->onConnection($connection)->onQueue('harness')->afterCommit();
        DB::afterCommit(fn () => app(\App\Services\Harness\WorkerLauncher::class)->wake($id));
    }

    public function history(Request $request, int $workspace)
    {
        abort_unless(app(\App\Services\AgentIde\Projects::class)->accessibleWorkspace($workspace), 404);
        return response()->json(DB::table('agent_runs')->where('workspace_id', $workspace)->orderByDesc('id')
            ->simplePaginate(20, ['id', 'title', 'task', 'status']));
    }

    /** Ganti nama di riwayat saja; prompt, langkah, dan hasil tugas tidak diubah. */
    public function rename(Request $request, int $run)
    {
        $this->owned($request, $run);
        $title = $request->validate(['title' => 'present|nullable|string|max:120'])['title'];
        // updated_at sengaja tidak disentuh: dipakai untuk mendeteksi worker yang macet.
        DB::table('agent_runs')->where('id', $run)->update(['title' => $title]);

        return response()->noContent();
    }

    public function destroy(Request $request, int $run, Repository $repo)
    {
        $row = DB::transaction(function () use ($request, $run) {
            $this->owned($request, $run);
            $row = DB::table('agent_runs')->where('id', $run)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if(in_array($row->status, ['queued', 'running', 'cancelling', 'deciding'], true),
                409, 'Tugas masih berjalan. Batalkan dan tunggu sampai berhenti sebelum menghapus.');
            DB::table('run_events')->where('agent_run_id', $run)->delete();
            DB::table('agent_runs')->where('id', $run)->delete();

            return $row;
        });

        File::deleteDirectory(storage_path('app/private/harness-transcripts/'.$run));
        $space = DB::table('workspaces')->find($row->workspace_id);
        // Sisa worktree tidak boleh menggagalkan penghapusan yang sudah tersimpan.
        rescue(fn () => $repo->discard($space, $run));

        return response()->noContent();
    }

    private function owned(Request $request, int $id): object
    {
        $uid = $request->user()->id;
        $run = DB::table('agent_runs')->join('workspaces', 'workspaces.id', '=', 'agent_runs.workspace_id')
            ->where('agent_runs.id', $id)
            ->where(function ($q) use ($uid) {
                $q->where('workspaces.user_id', $uid)
                    ->orWhereIn('workspaces.id', DB::table('project_members')->where('user_id', $uid)->select('workspace_id'));
            })
            ->select('agent_runs.*', 'workspaces.path')->first();
        abort_unless($run, 404);
        return $run;
    }

    public function body(Request $request, int $run, int $event)
    {
        $this->owned($request, $run);
        $row = DB::table('run_events')->where('agent_run_id', $run)
            ->whereIn('kind', ['raw_request', 'raw_response'])->find($event);
        abort_unless($row && preg_match('/^provider-[a-f0-9]{12}$/D', $row->activity), 404);
        $path = storage_path('app/private/harness-transcripts/'.$run.'/'.$row->activity.'-'.substr($row->kind, 4).'.txt');
        abort_unless(is_file($path), 404);
        return response()->file($path, ['Content-Type'=>'text/plain; charset=UTF-8',
            'X-Content-Type-Options'=>'nosniff', 'Cache-Control'=>'private, no-store']);
    }

    public function show(Request $request, int $run)
    {
        $row = $this->owned($request, $run);
        if (app(\App\Services\Harness\WorkerLauncher::class)->missing($row)) {
            $row->stop_reason = 'worker_launch_failed';
        }
        return response()->json(['id' => $run, 'status' => $row->status, 'task' => $row->task,
            'provider' => $row->provider ?? 'senopati', 'model' => $row->model ?? null, 'patch' => $row->patch,
            'plan' => json_decode($row->plan ?? 'null'), 'checks' => json_decode($row->checks ?? '{}'),
            'evidence' => json_decode($row->evidence ?? 'null'), 'revision' => $row->revision,
            'question' => $row->question, 'phase' => $row->phase, 'stop_reason' => $row->stop_reason,
            'changes' => json_decode($row->changes ?? '[]'),
            'events' => DB::table('run_events')->where('agent_run_id', $run)->where('id', '>', $request->integer('after'))
                ->orderBy('id')->get(['id', 'kind', 'message', 'exit_code', 'time_ms', 'turn', 'activity', 'duration_ms'])]);
    }

    public function action(Request $request, int $run, string $action, Repository $repo)
    {
        return DB::transaction(function () use ($request, $run, $action, $repo) {
            $row = $this->owned($request, $run);
            $query = DB::table('agent_runs')->where('id', $run);
            if ($action === 'retry-worker') {
                abort_unless(config('queue.harness_mode') === 'local' && $row->status === 'queued'
                    && ($row->stop_reason === 'worker_launch_failed' || app(\App\Services\Harness\WorkerLauncher::class)->missing($row)), 409);
                $query->where('status','queued')->update(['stop_reason'=>null, 'phase'=>null, 'updated_at'=>now()]);
                DB::afterCommit(fn () => app(\App\Services\Harness\WorkerLauncher::class)->wake($run));
                return response()->noContent();
            }
            if ($action === 'cancel') {
                if ($query->where('status', 'queued')->update(['status' => 'cancelled', 'stop_reason' => 'cancelled', 'active' => null])) {
                    return response()->noContent();
                }
                abort_unless(DB::table('agent_runs')->where('id', $run)->where('status', 'running')->update(['status' => 'cancelling']), 409);
                return response()->noContent();
            }
            if ($action === 'answer') {
                $answer = $request->validate(['answer' => 'required|string|max:4000'])['answer'];
                abort_unless($query->where('status', 'awaiting_input')->update([
                    'clarifications' => $row->clarifications."\n".$row->question."\n".$answer,
                    'question' => null, 'stop_reason' => null, 'status' => 'queued', 'updated_at' => now(),
                ]), 409);
                DB::table('run_events')->insert(['agent_run_id' => $run, 'kind' => 'queued', 'message' => 'Menunggu worker',
                    'time_ms' => (int) (microtime(true)*1000), 'activity' => 'queue']);
                $this->enqueue($run);
                return response()->noContent();
            }
            $allowed = $action === 'apply'
                ? (config('services.ide_runner_optional') ? ['verified', 'review'] : ['verified'])
                : ['verified', 'review', 'conflict', 'awaiting_input'];
            abort_unless($query->whereIn('status', $allowed)->update(['status' => 'deciding']), 409);
            if ($action === 'apply') {
                try {
                    $partialFiles = $request->input('files');
                    if (is_array($partialFiles)) {
                        $changesMap = [];
                        foreach (json_decode($row->changes ?? '[]', true) ?: [] as $chg) {
                            if (is_array($chg) && isset($chg['path'])) {
                                $changesMap[$chg['path']] = $chg;
                            }
                        }
                        $root = realpath($row->path);
                        if (!$root) {
                            throw new \RuntimeException('Workspace tidak ditemukan.');
                        }
                        $lock = fopen(storage_path('framework/folder-'.hash('sha256', $root).'.lock'), 'c');
                        if (!$lock || !flock($lock, LOCK_EX)) {
                            throw new \RuntimeException('Workspace sedang digunakan.');
                        }
                        try {
                            foreach ($partialFiles as $item) {
                                $relPath = is_array($item) ? (string) ($item['path'] ?? '') : '';
                                $content = is_array($item) ? ($item['content'] ?? null) : null;
                                if ($relPath === '' || !is_string($content) || !array_key_exists($relPath, $changesMap)) {
                                    throw new \RuntimeException('Daftar perubahan parsial tidak valid.');
                                }
                                if (str_contains($relPath, '..') || str_starts_with($relPath, '/')) {
                                    throw new \RuntimeException('Path tidak valid.');
                                }
                                $changeMeta = $changesMap[$relPath];
                                $wasNew = ($changeMeta['before'] ?? null) === null || ($changeMeta['before'] ?? '') === '';
                                $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relPath);
                                // Skip creating an empty 0-byte file if the user rejected all hunks of a newly proposed file.
                                if ($wasNew && $content === '' && !file_exists($target)) {
                                    continue;
                                }
                                $parent = dirname($target);
                                \Illuminate\Support\Facades\File::ensureDirectoryExists($parent);
                                $realParent = realpath($parent);
                                if (!$realParent || ($realParent !== $root && !str_starts_with($realParent, $root.DIRECTORY_SEPARATOR))) {
                                    throw new \RuntimeException('Target file di luar workspace.');
                                }
                                if (file_put_contents($target, $content) === false) {
                                    throw new \RuntimeException("Gagal menulis file {$relPath}.");
                                }
                            }
                        } finally {
                            flock($lock, LOCK_UN);
                            fclose($lock);
                        }
                    } else {
                        if ($row->revision !== hash('sha256', (string) $row->patch)) {
                            throw new \RuntimeException('Patch berubah.');
                        }
                        if ($row->base === 'folder') {
                            app(\App\Services\Harness\FolderWorkspace::class)->apply($repo, $row);
                        } elseif ($repo->cleanHead($row->path) !== $row->base) {
                            throw new \RuntimeException('HEAD berubah.');
                        }
                        if ($row->base !== 'folder' && $row->patch) {
                            $repo->git($row->path, ['apply', '--whitespace=nowarn', '-'], $row->patch);
                        }
                    }
                } catch (\RuntimeException $e) {
                    DB::table('agent_runs')->where('id', $run)->update(['status' => 'conflict']);
                    return response()->json(['message' => $row->base === 'folder' ? $e->getMessage() : 'Workspace berubah atau patch tidak dapat diterapkan.'], 409);
                }
            }
            DB::table('agent_runs')->where('id', $run)->update(['status' => $action === 'apply' ? 'applied' : 'rejected', 'active' => null]);
            return response()->noContent();
        });
    }
}
