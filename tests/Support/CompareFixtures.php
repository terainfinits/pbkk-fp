<?php
// Fitur: Mode bandingkan model
// connect with ../Feature/IdeCompareTest.php, ../Feature/IdeCompareJudgeTest.php, ../Feature/IdeCompareHistoryTest.php

namespace Tests\Support;

use App\Models\Comparison;
use App\Models\User;

final class CompareFixtures
{
    /**
     * A saved comparison whose answers are given as "provider::model" => attributes.
     *
     * @param  array<string, array<string, mixed>>  $answers
     * @param  array<string, mixed>  $attributes
     */
    public static function comparison(User $user, array $answers, string $prompt = 'Explain the TCP handshake', array $attributes = []): Comparison
    {
        $comparison = Comparison::create(['user_id' => $user->id, 'prompt' => $prompt] + $attributes);
        $position = 0;
        foreach ($answers as $key => $answer) {
            [$provider, $model] = explode('::', $key, 2);
            $comparison->answers()->create(['position' => $position++, 'key' => $key, 'provider' => $provider, 'model' => $model] + $answer);
        }

        return $comparison->load('answers');
    }

    /** @return array<string, mixed> */
    public static function done(string $text, int $latencyMs = 1000, array $extra = []): array
    {
        return ['status' => 'done', 'text' => $text, 'latency_ms' => $latencyMs] + $extra;
    }
}
