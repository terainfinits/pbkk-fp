// Fitur: Mode bandingkan model
// connect with ../components/agent-ide/ComparePanel.vue, ../components/agent-ide/CompareResultCard.vue, ../composables/useIdeApi.ts

import type { CompareJudgeResult } from '@/composables/useIdeApi';

export const MAX_COMPARE_MODELS = 6;

export type CompareStatus = 'running' | 'done' | 'error';

/** The judge's verdict on one answer, as returned by the server. */
export type CompareScore = Omit<CompareJudgeResult, 'id'>;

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
    score?: CompareScore | null;
};

export type RubricPreset = 'general' | 'code' | 'explain';

// Weights live on the server; they come back with every score.
export const RUBRIC_PRESETS: { id: RubricPreset; label: string }[] = [
    { id: 'general', label: 'Umum (seimbang)' },
    { id: 'code', label: 'Kode (utamakan ketepatan)' },
    { id: 'explain', label: 'Penjelasan (utamakan kejelasan)' },
];

export const CRITERION_LABELS: Record<string, string> = {
    correctness: 'Ketepatan',
    completeness: 'Kelengkapan',
    instruction_following: 'Ikut instruksi',
    clarity: 'Kejelasan',
};

export function compareKey(provider: string, model: string): string {
    return `${provider}::${model}`;
}

export function splitCompareKey(key: string): {
    provider: string;
    model: string;
} {
    const split = key.indexOf('::');
    return { provider: key.slice(0, split), model: key.slice(split + 2) };
}

/** Badge colours for a /100 quality score. */
export function scoreTone(score: number): string {
    if (score >= 80)
        return 'border-emerald-500/40 bg-emerald-500/15 text-emerald-300';
    if (score >= 50)
        return 'border-amber-500/40 bg-amber-500/15 text-amber-300';
    return 'border-rose-500/40 bg-rose-500/15 text-rose-300';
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
