<?php

// Fitur: Tes fitur tambahan IDE (Tes Koneksi API, SSE Streaming, API Hub Token, Template Proyek, Export ZIP, Find in Files, Linter Python)

use App\Models\AiChatLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

it('probes provider connectivity and distinguishes empty model list vs auth failure', function (): void {
    Http::preventStrayRequests();
    config(['services.senopati.api_key' => 'srv-key', 'services.senopati.base_url' => 'https://senopati.test', 'services.senopati.endpoint' => null]);

    Http::fake([
        'https://senopati.test/llm-gateway/v1/models' => Http::response(['data' => []], 200),
        'https://api.openai.com/v1/models' => Http::sequence()
            ->push(['data' => [['id' => 'gpt-4o-mini'], ['id' => 'gpt-4o']]], 200)
            ->push(['error' => ['message' => 'Invalid API key']], 401),
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    // Senopati empty model list -> model_missing
    $this->postJson('/ide/api/agent/test-connection', ['provider' => 'senopati', 'apiKey' => ''])
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('category', 'model_missing');

    // OpenAI OK -> discovered models returned
    $this->postJson('/ide/api/agent/test-connection', ['provider' => 'gpt', 'apiKey' => 'sk-valid'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('category', 'ok')
        ->assertJsonPath('models', ['gpt-4o-mini', 'gpt-4o']);

    // OpenAI 401 -> auth category
    $this->postJson('/ide/api/agent/test-connection', ['provider' => 'gpt', 'apiKey' => 'sk-bad'])
        ->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('category', 'auth');
});

it('streams SSE tokens on /api/chat-ai/stream and logs usage', function (): void {
    Http::preventStrayRequests();
    config(['chat_ai.ollama_url' => 'http://localhost:11434']);

    $ndjson = json_encode(['model' => 'qwen3:14b', 'message' => ['content' => 'Halo ']])."\n"
        .json_encode(['model' => 'qwen3:14b', 'message' => ['content' => 'dunia!'], 'prompt_eval_count' => 5, 'eval_count' => 7])."\n";

    Http::fake([
        'localhost:11434/*' => Http::response($ndjson, 200, ['Content-Type' => 'application/x-ndjson']),
    ]);

    $this->postJson('/api/chat-ai/stream', ['prompt' => 'Test'])->assertUnauthorized();

    $user = User::factory()->create();
    $token = $user->createToken('sse-test')->plainTextToken;

    $response = $this->withToken($token)->post('/api/chat-ai/stream', ['prompt' => 'Sapa aku']);
    $response->assertOk();
    expect((string) $response->headers->get('Content-Type'))->toContain('text/event-stream');

    $streamed = $response->streamedContent();
    expect($streamed)->toContain('event: delta')
        ->and($streamed)->toContain('Halo ')
        ->and($streamed)->toContain('dunia!')
        ->and($streamed)->toContain('event: done');

    $this->assertDatabaseHas('ai_chat_logs', [
        'user_id' => $user->id,
        'ai_response' => 'Halo dunia!',
        'tokens_consumed' => 12,
    ]);
});

it('streams IDE chat over SSE and persists chat session messages', function (): void {
    Http::preventStrayRequests();
    $sseBody = "data: ".json_encode(['choices' => [['delta' => ['content' => 'Ringkas ']]]])."\n\n"
        ."data: ".json_encode(['choices' => [['delta' => ['content' => 'sekali.']]]])."\n\n"
        ."data: [DONE]\n\n";

    Http::fake([
        'https://api.openai.com/v1/chat/completions' => Http::response($sseBody, 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->post('/ide/api/agent/stream', [
        'provider' => 'gpt',
        'model' => 'gpt-4o-mini',
        'apiKey' => 'sk-test',
        'prompt' => 'Jelaskan singkat',
    ]);

    $response->assertOk();
    $body = $response->streamedContent();
    expect($body)->toContain('event: meta')
        ->and($body)->toContain('Ringkas ')
        ->and($body)->toContain('sekali.')
        ->and($body)->toContain('event: done');

    $this->assertDatabaseHas('chat_sessions', ['user_id' => $user->id]);
    $this->assertDatabaseHas('chat_messages', ['role' => 'user', 'content' => 'Jelaskan singkat']);
});

it('manages Sanctum API tokens and displays API logs on /api-tokens', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $otherToken = $other->createToken('other-token')->accessToken;

    AiChatLog::create([
        'user_id' => $user->id,
        'prompt' => 'Apa itu CSRF?',
        'ai_response' => 'CSRF adalah serangan lintas situs.',
        'model_used' => 'qwen3:14b',
        'tokens_consumed' => 45,
    ]);

    $this->actingAs($user);

    $this->get('/api-tokens')->assertOk();

    $created = $this->postJson('/api-tokens', [
        'name' => 'demo-client',
        'expires_days' => 14,
    ])->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('token.name', 'demo-client');

    expect($created->json('plainTextToken'))->toBeString()->not->toBeEmpty();
    $tokenId = (int) $created->json('token.id');

    // Cannot revoke another user's token
    $this->deleteJson('/api-tokens/'.$otherToken->id)->assertNotFound();

    // Can revoke own token
    $this->deleteJson('/api-tokens/'.$tokenId)->assertOk()->assertJsonPath('success', true);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
});

it('creates templated projects and downloads them as ZIP archives', function (): void {
    $user = User::factory()->create();
    $stranger = User::factory()->create();
    $this->actingAs($user);

    // Invalid template rejected
    $this->postJson('/projects', ['name' => 'Bad Tpl', 'template' => 'ruby'])->assertUnprocessable();

    $res = $this->postJson('/projects', ['name' => 'Web Statis '.uniqid(), 'template' => 'html'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('template', 'html');

    $workspaceId = (int) $res->json('id');
    $space = DB::table('workspaces')->find($workspaceId);
    expect($space)->not->toBeNull();

    try {
        expect(is_file($space->path.'/index.html'))->toBeTrue()
            ->and(is_file($space->path.'/style.css'))->toBeTrue()
            ->and(is_file($space->path.'/app.js'))->toBeTrue();

        // Owner can download ZIP
        $download = $this->get('/projects/'.$workspaceId.'/download');
        $download->assertOk();
        expect((string) $download->headers->get('Content-Type'))->toContain('application/zip');

        // Non-member cannot download
        $this->actingAs($stranger)
            ->get('/projects/'.$workspaceId.'/download')
            ->assertNotFound();
    } finally {
        if ($space && is_dir($space->path)) {
            File::deleteDirectory($space->path);
        }
    }
});

it('searches text and regex across workspace files and lints Python files', function (): void {
    $user = User::factory()->create();
    $dir = storage_path('framework/testing/search-py-'.uniqid());
    File::ensureDirectoryExists($dir);

    try {
        file_put_contents($dir.'/alpha.py', "def hitung_jumlah(a, b):\n    return a + b\n");
        file_put_contents($dir.'/broken.py', "def rusak(:\n    pass\n");
        file_put_contents($dir.'/notes.txt', "Baris pertama\nHitung_Jumlah juga disebut di sini\n");

        $workspaceId = DB::table('workspaces')->insertGetId([
            'path' => $dir,
            'name' => 'Search & Py Lint',
            'image' => 'none',
            'user_id' => $user->id,
        ]);
        $q = '?project='.$workspaceId;

        $this->actingAs($user);

        // Case-insensitive search finds both files
        $res = $this->postJson('/ide/api/file/search'.$q, ['query' => 'hitung_jumlah'])
            ->assertOk()
            ->assertJsonPath('success', true);
        expect(count($res->json('matches')))->toBe(2);

        // Case-sensitive search finds only alpha.py
        $cs = $this->postJson('/ide/api/file/search'.$q, ['query' => 'hitung_jumlah', 'caseSensitive' => true])
            ->assertOk();
        expect(count($cs->json('matches')))->toBe(1)
            ->and($cs->json('matches.0.path'))->toBe('alpha.py');

        // Regex search & invalid regex rejection
        $this->postJson('/ide/api/file/search'.$q, ['query' => 'def\s+\w+', 'regex' => true])
            ->assertOk()
            ->assertJsonPath('matches.0.line', 1);
        $this->postJson('/ide/api/file/search'.$q, ['query' => '[invalid', 'regex' => true])
            ->assertUnprocessable();

        // Python linter reported in tools & catches syntax error when python is installed
        $tools = $this->getJson('/ide/api/lint/tools'.$q)
            ->assertOk()
            ->json('tools');
        expect($tools)->toHaveKey('python');

        if (! empty($tools['python']['available'])) {
            $bad = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'broken.py'])->assertOk();
            expect(collect($bad->json('diagnostics'))->pluck('source')->all())->toContain('python');

            $good = $this->postJson('/ide/api/lint/file'.$q, ['path' => 'alpha.py'])->assertOk();
            expect($good->json('diagnostics'))->toBe([]);
        }
    } finally {
        File::deleteDirectory($dir);
    }
});
