// Fitur: Mode bandingkan model
// connect with ../components/agent-ide/ComparePanel.vue, ../components/agent-ide/CompareResultCard.vue

export const MAX_COMPARE_MODELS = 6;

export type CompareStatus = 'running' | 'done' | 'error';

export type CompareResult = {
    key: string;
    provider: string;
    providerLabel: string;
    model: string;
    status: CompareStatus;
    text: string;
    error: string;
    latencyMs: number | null;
    usage: { input: number | null; output: number | null } | null;
};

export function compareKey(provider: string, model: string): string {
    return `${provider}::${model}`;
}

export function formatLatency(ms: number | null): string {
    if (ms === null) return '—';
    return ms < 1000 ? `${ms} ms` : `${(ms / 1000).toFixed(1)} dtk`;
}

export function formatTokens(usage: CompareResult['usage']): string {
    if (!usage || (usage.input === null && usage.output === null))
        return '— token';
    const part = (n: number | null) =>
        n === null ? '?' : n.toLocaleString('id-ID');
    return `${part(usage.input)} masuk · ${part(usage.output)} keluar`;
}
