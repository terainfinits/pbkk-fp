<?php
// Fitur: Mode bandingkan model
// connect with ../../../../../routes/web.php, ../../../../Models/Comparison.php, ../../../../Models/ComparisonAnswer.php
// connect with ../../../../Services/AgentIde/ModelComparisonService.php, ../../../../Services/AgentIde/AnswerJudgeService.php
// connect with ../../../../Services/AgentIde/CompareCodeChecker.php, ../../Controller.php

namespace App\Http\Controllers\Api\AgentIde;

use App\Http\Controllers\Controller;
use App\Models\Comparison;
use App\Models\ComparisonAnswer;
use App\Services\AgentIde\AnswerJudgeService;
use App\Services\AgentIde\CompareCodeChecker;
use App\Services\AgentIde\ModelComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Compare mode: one prompt, several models. A comparison is created first,
 * then the browser runs each model in parallel, runs the code checks in
 * parallel, and finally asks for the judge's scores. Everything is saved so
 * the user can reopen past comparisons, vote, and see per-model stats.
 */
class CompareController extends Controller
{
    private const MODEL_RULE = ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._:\/-]+$/'];

    private const MAX_MODELS = 6;

    private const HISTORY_LIMIT = 30;

    public function __construct(
        private ModelComparisonService $comparison,
        private AnswerJudgeService $judge,
        private CompareCodeChecker $checker,
    ) {
    }

    /** The user's recent comparisons, newest first. */
    public function index(Request $request): JsonResponse
    {
        $comparisons = Comparison::where('user_id', $request->user()->id)
            ->with('answers')
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        return response()->json([
            'success' => true,
            'comparisons' => $comparisons->map(fn (Comparison $comparison) => $comparison->summary())->all(),
        ]);
    }

    /** Creates a comparison with one pending answer per model. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:20000'],
            'models' => ['required', 'array', 'min:1', 'max:'.self::MAX_MODELS],
            'models.*.provider' => ['required', 'string', Rule::in(ModelComparisonService::PROVIDERS)],
            'models.*.model' => self::MODEL_RULE,
        ]);

        $models = [];
        foreach ($validated['models'] as $model) {
            $models["{$model['provider']}::{$model['model']}"] = ['provider' => $model['provider'], 'model' => $model['model']];
        }
        if (count($models) !== count($validated['models'])) {
            throw ValidationException::withMessages(['models' => 'Setiap model hanya boleh dipilih sekali.']);
        }

        $comparison = DB::transaction(function () use ($request, $validated, $models) {
            $comparison = Comparison::create(['user_id' => $request->user()->id, 'prompt' => $validated['prompt']]);
            $position = 0;
            foreach ($models as $key => $model) {
                $comparison->answers()->create([
                    'position' => $position++,
                    'key' => $key,
                    'provider' => $model['provider'],
                    'model' => $model['model'],
                ]);
            }

            return $comparison;
        });

        return response()->json(['success' => true, 'comparison' => $comparison->load('answers')->toApi()], 201);
    }

    public function show(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);

        return response()->json(['success' => true, 'comparison' => $comparison->load('answers')->toApi()]);
    }

    public function destroy(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);
        $comparison->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Sends the prompt to one model of the comparison and saves its answer with
     * latency, token usage and estimated cost. A provider failure is still a
     * 200 with success=false, so the compare view can show it on that card.
     */
    public function run(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);
        // PHP on Windows counts time spent waiting for the provider as execution time.
        set_time_limit(150);

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:300'],
            'apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        $answer = $this->findAnswer($comparison, $validated['key']);

        // A model without a key is skipped, never faked with local Ollama or the canned responder.
        $apiKey = $this->resolveApiKey($answer->provider, $validated['apiKey'] ?? null);
        if ($apiKey === '') {
            $answer->resetScores();
            $answer->update(['status' => 'error', 'text' => null, 'error' => 'API key untuk provider ini belum diisi.']);

            return response()->json(['success' => false, 'error' => $answer->error, 'answer' => $answer->toApi()], 422);
        }

        $result = $this->comparison->run($answer->provider, $answer->model, $apiKey, $comparison->prompt);
        $answer->resetScores();
        $answer->update([
            'status' => $result['success'] ? 'done' : 'error',
            'text' => $result['text'],
            'error' => $result['error'],
            'latency_ms' => $result['latencyMs'],
            'input_tokens' => $result['usage']['input'],
            'output_tokens' => $result['usage']['output'],
            'cost_usd' => $result['costUsd'],
        ]);

        return response()->json(['success' => $result['success'], 'error' => $result['error'], 'answer' => $answer->toApi()]);
    }

    /** Lints and runs the answer's main code block, and saves the results. */
    public function check(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);
        // Lint plus a sandbox run with its own 30 s timeout.
        set_time_limit(120);

        $validated = $request->validate(['key' => ['required', 'string', 'max:300']]);
        $answer = $this->findAnswer($comparison, $validated['key']);
        if ($answer->status !== 'done') {
            return response()->json(['success' => false, 'error' => 'Model ini belum memberi jawaban untuk diperiksa.'], 422);
        }

        $result = $this->checker->check((string) $answer->text);
        $answer->update(['checks' => $result['checks'], 'checks_score' => $result['score']]);

        return response()->json(['success' => true, 'answer' => $answer->toApi()]);
    }

    /**
     * Scores every answered model with one or two judges, blending in the code
     * checks, and saves the ranking. Ids go back with the scores but are never
     * shown to the judges.
     */
    public function judge(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);
        // Up to two judges, two passes each, each pass possibly retried once.
        set_time_limit(600);

        $presets = array_keys(AnswerJudgeService::PRESETS);
        $validated = $request->validate([
            'preset' => ['required', 'string', Rule::in([...$presets, 'custom'])],
            'weights' => ['required_if:preset,custom', 'array'],
            ...collect(AnswerJudgeService::CRITERIA)->mapWithKeys(fn (string $c) => [
                "weights.{$c}" => ['required_if:preset,custom', 'integer', 'min:0', 'max:100'],
            ])->all(),
            'judge' => ['required', 'array'],
            'judge.provider' => ['required', 'string', Rule::in(ModelComparisonService::PROVIDERS)],
            'judge.model' => self::MODEL_RULE,
            'judge.apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'secondJudge' => ['sometimes', 'nullable', 'array'],
            'secondJudge.provider' => ['required_with:secondJudge', 'string', Rule::in(ModelComparisonService::PROVIDERS)],
            'secondJudge.model' => ['required_with:secondJudge', ...array_slice(self::MODEL_RULE, 1)],
            'secondJudge.apiKey' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);

        $weights = $validated['preset'] === 'custom'
            ? array_map('intval', array_intersect_key($validated['weights'], array_flip(AnswerJudgeService::CRITERIA)))
            : AnswerJudgeService::PRESETS[$validated['preset']];
        if (array_sum($weights) !== 100) {
            throw ValidationException::withMessages(['weights' => 'Total bobot rubrik harus 100.']);
        }

        $judges = [];
        foreach (array_filter([$validated['judge'], $validated['secondJudge'] ?? null]) as $judge) {
            $apiKey = $this->resolveApiKey($judge['provider'], $judge['apiKey'] ?? null);
            if ($apiKey === '') {
                return response()->json(['success' => false, 'error' => "API key untuk penilai {$judge['model']} belum diisi."], 422);
            }
            $judges[] = ['provider' => $judge['provider'], 'model' => $judge['model'], 'apiKey' => $apiKey];
        }
        if (count($judges) === 2 && $judges[0]['provider'] === $judges[1]['provider'] && $judges[0]['model'] === $judges[1]['model']) {
            throw ValidationException::withMessages(['secondJudge' => 'Penilai kedua harus model yang berbeda.']);
        }

        $answers = $comparison->answers()->where('status', 'done')->get();
        if ($answers->isEmpty()) {
            return response()->json(['success' => false, 'error' => 'Belum ada jawaban untuk dinilai.'], 422);
        }

        $result = $this->judge->judge($comparison->prompt, $answers->map(fn (ComparisonAnswer $answer) => [
            'id' => $answer->key,
            'text' => (string) $answer->text,
            'latencyMs' => $answer->latency_ms,
            'checksScore' => $answer->checks_score,
            'checkNotes' => CompareCodeChecker::describe($answer->checks ?? []),
        ])->values()->all(), $judges, $weights);

        if (! $result['success']) {
            return response()->json(['success' => false, 'error' => $result['error'], 'judges' => $result['judges']]);
        }

        DB::transaction(function () use ($comparison, $result, $validated, $weights) {
            $comparison->answers()->update([
                'judge_score' => null, 'score' => null, 'rank' => null,
                'low_confidence' => false, 'criteria' => null, 'summary' => null,
            ]);
            foreach ($result['results'] as $scored) {
                $comparison->answers()->where('key', $scored['id'])->update([
                    'judge_score' => $scored['judgeScore'],
                    'score' => $scored['score'],
                    'rank' => $scored['rank'],
                    'low_confidence' => $scored['lowConfidence'],
                    'criteria' => json_encode($scored['criteria']),
                    'summary' => $scored['summary'],
                ]);
            }
            $comparison->update([
                'preset' => $validated['preset'],
                'weights' => $weights,
                'judges' => $result['judges'],
                'best_key' => $result['bestId'],
                'judged_at' => now(),
            ]);
        });

        return response()->json(['success' => true, 'comparison' => $comparison->fresh()->load('answers')->toApi()]);
    }

    /** Records which answer the user thinks is best (null clears the vote). */
    public function vote(Request $request, Comparison $comparison): JsonResponse
    {
        $this->authorizeOwner($request, $comparison);
        $validated = $request->validate(['key' => ['present', 'nullable', 'string', 'max:300']]);

        $key = $validated['key'];
        if ($key !== null && ! $comparison->answers()->where('key', $key)->where('status', 'done')->exists()) {
            throw ValidationException::withMessages(['key' => 'Pilih jawaban yang berhasil dari perbandingan ini.']);
        }
        $comparison->update(['user_pick_key' => $key]);

        return response()->json(['success' => true, 'userPickKey' => $key, 'agrees' => $comparison->agrees()]);
    }

    /**
     * Per-model results across all of the user's comparisons, and how often the
     * judge's winner matched the user's own pick.
     */
    public function stats(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $owned = Comparison::where('user_id', $userId);

        $wins = (clone $owned)->whereNotNull('best_key')->groupBy('best_key')->selectRaw('best_key as k, count(*) as n')->pluck('n', 'k');
        $picks = (clone $owned)->whereNotNull('user_pick_key')->groupBy('user_pick_key')->selectRaw('user_pick_key as k, count(*) as n')->pluck('n', 'k');

        $models = DB::table('comparison_answers')
            ->join('comparisons', 'comparisons.id', '=', 'comparison_answers.comparison_id')
            ->where('comparisons.user_id', $userId)
            ->groupBy('comparison_answers.key', 'comparison_answers.provider', 'comparison_answers.model')
            ->selectRaw("comparison_answers.key, comparison_answers.provider, comparison_answers.model,
                count(*) as runs,
                sum(case when comparison_answers.status = 'done' then 1 else 0 end) as answered,
                avg(comparison_answers.score) as avg_score,
                count(comparison_answers.score) as scored,
                avg(case when comparison_answers.status = 'done' then comparison_answers.latency_ms end) as avg_latency,
                sum(comparison_answers.cost_usd) as total_cost")
            ->get()
            ->map(fn ($row) => [
                'key' => $row->key,
                'provider' => $row->provider,
                'model' => $row->model,
                'runs' => (int) $row->runs,
                'answered' => (int) $row->answered,
                'scored' => (int) $row->scored,
                'avgScore' => $row->avg_score !== null ? round((float) $row->avg_score, 1) : null,
                'avgLatencyMs' => $row->avg_latency !== null ? (int) round((float) $row->avg_latency) : null,
                'totalCostUsd' => $row->total_cost !== null ? round((float) $row->total_cost, 6) : null,
                'judgeWins' => (int) ($wins[$row->key] ?? 0),
                'userPicks' => (int) ($picks[$row->key] ?? 0),
            ])
            ->sortBy([fn ($a, $b) => ($b['avgScore'] ?? -1) <=> ($a['avgScore'] ?? -1), fn ($a, $b) => $b['judgeWins'] <=> $a['judgeWins']])
            ->values()
            ->all();

        $voted = (clone $owned)->whereNotNull('best_key')->whereNotNull('user_pick_key');
        $votedCount = (clone $voted)->count();
        $agreeCount = (clone $voted)->whereColumn('best_key', 'user_pick_key')->count();

        return response()->json([
            'success' => true,
            'totals' => [
                'comparisons' => (clone $owned)->count(),
                'judged' => (clone $owned)->whereNotNull('judged_at')->count(),
                'voted' => $votedCount,
                'agreed' => $agreeCount,
                'agreementRate' => $votedCount > 0 ? (int) round(100 * $agreeCount / $votedCount) : null,
            ],
            'models' => $models,
        ]);
    }

    private function authorizeOwner(Request $request, Comparison $comparison): void
    {
        abort_unless($comparison->user_id === $request->user()->id, 404);
    }

    private function findAnswer(Comparison $comparison, string $key): ComparisonAnswer
    {
        $answer = $comparison->answers()->where('key', $key)->first();
        abort_if($answer === null, 404, 'Model ini tidak ada dalam perbandingan.');

        return $answer;
    }

    /** The browser's key, or for Senopati the server's key when the browser has none. */
    private function resolveApiKey(string $provider, ?string $apiKey): string
    {
        $apiKey = trim($apiKey ?? '');
        if ($apiKey === '' && $provider === 'senopati') {
            $apiKey = trim((string) config('services.senopati.api_key', ''));
        }

        return $apiKey;
    }
}
