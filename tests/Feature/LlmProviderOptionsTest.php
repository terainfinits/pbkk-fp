<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Services/AgentIde/LlmProviderService.php

use App\Services\AgentIde\LlmProviderService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function fakeAnyProvider(): void
{
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'choices' => [['message' => ['content' => 'ok']]],
        'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]],
        'content' => [['text' => 'ok']],
        'message' => ['content' => 'ok'],
    ])]);
}

it('sends a requested temperature in each provider format', function (string $provider, string $model, string $path) {
    fakeAnyProvider();

    app(LlmProviderService::class)->dispatch($provider, $model, 'fake-test-key', 'system', 'hello', temperature: 0.0);

    Http::assertSent(fn (Request $request) => data_get($request->data(), $path) === 0.0);
})->with([
    'gemini' => ['gemini', 'gemini-3.6-flash', 'generationConfig.temperature'],
    'claude' => ['claude', 'claude-sonnet-4-20250514', 'temperature'],
    'openai' => ['gpt', 'gpt-4o', 'temperature'],
    'deepseek' => ['deepseek', 'deepseek-chat', 'temperature'],
    'kimi' => ['kimi', 'moonshot-v1-8k', 'temperature'],
    'ollama cloud' => ['ollama_cloud', 'gemma4:12b', 'options.temperature'],
    'senopati' => ['senopati', 'qwen3:14b', 'temperature'],
]);

it('keeps each provider default when no temperature is given', function () {
    fakeAnyProvider();
    $llm = app(LlmProviderService::class);

    $llm->dispatch('gpt', 'gpt-4o', 'fake-test-key', 'system', 'hello');
    $llm->dispatch('claude', 'claude-sonnet-4-20250514', 'fake-test-key', 'system', 'hello');
    $llm->dispatch('gemini', 'gemini-3.6-flash', 'fake-test-key', 'system', 'hello');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'openai.com') && $request['temperature'] === 0.3);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'anthropic.com') && !array_key_exists('temperature', $request->data()));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'googleapis.com') && !array_key_exists('generationConfig', $request->data()));
});

it('never sends a temperature to OpenAI reasoning models', function (?float $temperature) {
    fakeAnyProvider();

    app(LlmProviderService::class)->dispatch('gpt', 'o4-mini', 'fake-test-key', 'system', 'hello', temperature: $temperature);

    Http::assertSent(fn (Request $request) => !array_key_exists('temperature', $request->data()));
})->with([null, 0.0]);
