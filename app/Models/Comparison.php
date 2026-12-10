<?php
// Fitur: Mode bandingkan model
// connect with ../../database/migrations/2026_12_10_000000_create_comparisons_tables.php, ./ComparisonAnswer.php, ./User.php
// connect with ../Http/Controllers/Api/AgentIde/CompareController.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One compare-mode run: a prompt sent to several models, with the judge's
 * verdict and the user's own pick.
 *
 * @property int $id
 * @property int $user_id
 * @property string $prompt
 * @property string|null $preset
 * @property array<string, int>|null $weights
 * @property list<array{provider: string, model: string, passes: int, error: ?string}>|null $judges
 * @property string|null $best_key
 * @property string|null $user_pick_key
 * @property \Illuminate\Support\Carbon|null $judged_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ComparisonAnswer> $answers
 */
class Comparison extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'weights' => 'array',
            'judges' => 'array',
            'judged_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ComparisonAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(ComparisonAnswer::class)->orderBy('position');
    }

    /** Whether the judge's winner matches the user's pick; null until both exist. */
    public function agrees(): ?bool
    {
        return $this->best_key !== null && $this->user_pick_key !== null
            ? $this->best_key === $this->user_pick_key
            : null;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'prompt' => $this->prompt,
            'createdAt' => $this->created_at?->toIso8601String(),
            'preset' => $this->preset,
            'weights' => $this->weights,
            'judges' => $this->judges ?? [],
            'judgedAt' => $this->judged_at?->toIso8601String(),
            'bestId' => $this->best_key,
            'userPickKey' => $this->user_pick_key,
            'agrees' => $this->agrees(),
            'answers' => $this->answers->map(fn (ComparisonAnswer $answer) => $answer->toApi())->all(),
        ];
    }

    /**
     * Short form for the history list.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $best = $this->answers->firstWhere('key', $this->best_key);

        return [
            'id' => $this->id,
            'prompt' => Str::limit($this->prompt, 160),
            'createdAt' => $this->created_at?->toIso8601String(),
            'models' => $this->answers->pluck('model')->all(),
            'answered' => $this->answers->where('status', 'done')->count(),
            'best' => $best ? ['key' => $best->key, 'model' => $best->model, 'score' => $best->score] : null,
            'userPickKey' => $this->user_pick_key,
            'agrees' => $this->agrees(),
        ];
    }
}
