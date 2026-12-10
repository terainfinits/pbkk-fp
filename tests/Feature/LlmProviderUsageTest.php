<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Services/AgentIde/LlmProviderService.php

use App\Services\AgentIde\LlmProviderService;
use Illuminate\Support\Facades\Http;

it('reports token usage from each provider response format', function (string $provider, array $body, array $usage) {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($body)]);

    $result = app(LlmProviderService::class)->dispatch($provider, 'test-model', 'fake-test-key', 'system', 'hello');

    expect($result['success'])->toBeTrue()
        ->and($result['text'])->toBe('hi')
        ->and($result['usage'])->toBe($usage);
})->with([
    'gemini' => ['gemini', [
        'candidates' => [['content' => ['parts' => [['text' => 'hi']]]]],
        'usageMetadata' => ['promptTokenCount' => 11, 'candidatesTokenCount' => 22],
    ], ['input' => 11, 'output' => 22]],
    'claude' => ['claude', [
        'content' => [['text' => 'hi']],
        'usage' => ['input_tokens' => 5, 'output_tokens' => 7],
    ], ['input' => 5, 'output' => 7]],
    'openai' => ['gpt', [
        'choices' => [['message' => ['content' => 'hi']]],
        'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
    ], ['input' => 3, 'output' => 4]],
    'ollama cloud' => ['ollama_cloud', [
        'message' => ['content' => 'hi'],
        'prompt_eval_count' => 8, 'eval_count' => 9,
    ], ['input' => 8, 'output' => 9]],
    'senopati' => ['senopati', [
        'choices' => [['message' => ['content' => 'hi']]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2],
    ], ['input' => 1, 'output' => 2]],
]);

it('reports null usage when the provider sends none', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'hi']]]])]);

    $result = app(LlmProviderService::class)->dispatch('deepseek', 'deepseek-chat', 'fake-test-key', 'system', 'hello');

    expect($result['usage'])->toBe(['input' => null, 'output' => null]);
});
