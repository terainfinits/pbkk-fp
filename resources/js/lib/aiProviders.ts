// Fitur: Panel chat dan pengaturan model
// connect with ../components/agent-ide/ChatPanel.vue, ../components/agent-ide/ComparePanel.vue, ../components/agent-ide/SettingsModal.vue

export type ProviderConfig = {
    id: string;
    label: string;
    requiresKey: boolean;
    models: string[];
};

export const providers: ProviderConfig[] = [
    {
        id: 'senopati',
        label: 'Senopati (ITS)',
        requiresKey: false,
        models: ['qwen3:14b', 'qwen2.5-coder:14b', 'llama3.3:70b'],
    },
    {
        id: 'gemini',
        label: 'Google Gemini',
        requiresKey: true,
        models: [
            'gemini-3.5-flash-lite',
            'gemini-3.6-flash',
            'gemini-3.5-flash',
        ],
    },
    {
        id: 'gpt',
        label: 'OpenAI (ChatGPT)',
        requiresKey: true,
        models: ['gpt-4o-mini', 'gpt-4o', 'o4-mini'],
    },
    {
        id: 'claude',
        label: 'Anthropic (Claude)',
        requiresKey: true,
        models: [
            'claude-sonnet-4-20250514',
            'claude-3-7-sonnet-latest',
            'claude-3-5-haiku-latest',
        ],
    },
    {
        id: 'deepseek',
        label: 'DeepSeek',
        requiresKey: true,
        models: ['deepseek-chat', 'deepseek-reasoner'],
    },
    {
        id: 'kimi',
        label: 'Moonshot Kimi',
        requiresKey: true,
        models: ['moonshot-v1-8k', 'moonshot-v1-32k'],
    },
    {
        id: 'ollama_cloud',
        label: 'Ollama / Cloud',
        requiresKey: false,
        models: [
            'gemma4:e4b',
            'gemma4:12b',
            'gemma4:31b-cloud',
            'glm-5.3-flash:cloud',
            'treyleo16/kimi-k3',
            'qwen3-coder:480b-cloud',
        ],
    },
];

/** The key saved by the API Keys dialog, or '' when none or storage is blocked. */
export function readStoredApiKey(providerId: string): string {
    if (typeof localStorage === 'undefined') return '';
    try {
        return (localStorage.getItem('agent_key_' + providerId) || '').trim();
    } catch {
        return '';
    }
}
