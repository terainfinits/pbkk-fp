<?php
// Fitur: API chat bertoken dan log penggunaan
// connect with ../app/Services/ChatAiService.php, ../app/Services/Harness/SenopatiAgent.php, ../tests/Feature/HarnessTest.php

return [
    'ollama_url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
    'ollama_model' => env('OLLAMA_MODEL', 'qwen3:14b'),
    'senopati_model' => env('SENOPATI_MODEL', 'qwen3:14b'),
    'system_prompt' => env('CHAT_AI_SYSTEM_PROMPT', 'Anda adalah asisten kode ITS. Bantu menulis dan meninjau kode, jelaskan bug dan rekomendasi keamanan secara ringkas dalam bahasa Indonesia.'),

    // Shared by every model in compare mode so the answers are comparable.
    'compare_system_prompt' => env('CHAT_AI_COMPARE_SYSTEM_PROMPT', 'Answer the user\'s request accurately and completely, and keep it concise. Put any code in fenced code blocks with a language tag. Reply in the same language as the request.'),

    // Compare mode shows an estimated cost for models listed here, in US dollars
    // per 1 million tokens. Left empty on purpose: prices change often, so copy
    // the current ones from each provider's pricing page, for example:
    // 'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
    'prices' => [],
];
