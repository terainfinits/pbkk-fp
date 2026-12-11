<?php
// Fitur: Mode bandingkan model
// connect with ../../database/migrations/2026_12_10_000000_create_comparisons_tables.php, ./Comparison.php
// connect with ../Services/AgentIde/CompareCodeChecker.php

namespace App\Models;

use App\Services\AgentIde\CompareCodeChecker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One model's answer within a comparison, with its checks and scores.
 *
 * @property int $id
 * @property int $comparison_id
 * @property int $position
 * @property string $key
 * @property string $provider
 * @property string $model
 * @property string $status
 * @property string|null $text
 * @property string|null $error
 * @property int|null $latency_ms
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property float|null $cost_usd
 * @property list<array{id: string, label: string, status: string, detail: string}>|null $checks
 * @property int|null $checks_score
 * @property int|null $judge_score
 * @property int|null $score
 * @property int|null $rank
 * @property bool $low_confidence
 * @property array<string, array{score: float, weight: int, evidence: string}>|null $criteria
 * @property string|null $summary
 */
class ComparisonAnswer extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'checks' => 'array',
            'criteria' => 'array',
            'low_confidence' => 'boolean',
            'cost_usd' => 'float',
        ];
    }

    /** @return BelongsTo<Comparison, $this> */
    public function comparison(): BelongsTo
    {
        return $this->belongsTo(Comparison::class);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'key' => $this->key,
            'provider' => $this->provider,
            'model' => $this->model,
            'status' => $this->status,
            'text' => $this->text,
            'error' => $this->error,
            'latencyMs' => $this->latency_ms,
            'usage' => ['input' => $this->input_tokens, 'output' => $this->output_tokens],
            'costUsd' => $this->cost_usd,
            'checkable' => $this->status === 'done' && CompareCodeChecker::pickBlock((string) $this->text) !== null,
            'checks' => $this->checks,
            'checksScore' => $this->checks_score,
            'judgeScore' => $this->judge_score,
            'score' => $this->score,
            'rank' => $this->rank,
            'lowConfidence' => $this->low_confidence,
            'criteria' => $this->criteria,
            'summary' => $this->summary,
        ];
    }

    /** Clears everything derived from the answer text: checks and scores. */
    public function resetScores(): void
    {
        $this->fill([
            'checks' => null, 'checks_score' => null, 'judge_score' => null, 'score' => null,
            'rank' => null, 'low_confidence' => false, 'criteria' => null, 'summary' => null,
        ]);
    }
}
