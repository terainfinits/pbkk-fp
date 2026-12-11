<?php
// Fitur: Mode bandingkan model
// connect with ../Feature/AnswerJudgeServiceTest.php, ../Feature/IdeCompareJudgeTest.php

namespace Tests\Support;

use App\Services\AgentIde\AnswerJudgeService;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fakes a judge in OpenAI or Claude format. It reads the labelled answers
 * from the request, so tests do not depend on the random order the judge sees.
 */
final class FakeJudge
{
    /** @return array<string, string> label => answer text, in the order the judge saw them */
    public static function answersIn(Request $request): array
    {
        preg_match_all('/<answer label="([A-Z])">\n(.*?)\n<\/answer>/s', self::userMessage($request), $matches, PREG_SET_ORDER);

        return array_column($matches, 2, 1);
    }

    /** The user turn of a chat request, whichever provider format it uses. */
    public static function userMessage(Request $request): string
    {
        $user = array_values(array_filter($request['messages'] ?? [], fn (array $m) => ($m['role'] ?? '') === 'user'));

        return (string) ($user[0]['content'] ?? '');
    }

    public static function reply(string $content, string $format = 'openai'): PromiseInterface
    {
        return Http::response($format === 'claude'
            ? ['content' => [['text' => $content]]]
            : ['choices' => [['message' => ['content' => $content]]]]);
    }

    /**
     * @param  callable(string $text, int $call): (int|array<string, int>)  $scoreFor  one score for every criterion, or criterion => score
     */
    public static function grading(callable $scoreFor, string $format = 'openai'): Closure
    {
        $call = 0;

        return function (Request $request) use ($scoreFor, $format, &$call) {
            $json = [];
            foreach (self::answersIn($request) as $label => $text) {
                $scores = $scoreFor($text, $call);
                if (! is_array($scores)) {
                    $scores = array_fill_keys(AnswerJudgeService::CRITERIA, $scores);
                }
                foreach ($scores as $criterion => $score) {
                    $json[$label][$criterion] = ['evidence' => "{$criterion} evidence for {$text}", 'score' => $score];
                }
                $json[$label]['summary'] = "summary for {$text}";
            }
            $call++;

            return self::reply((string) json_encode($json), $format);
        };
    }
}
