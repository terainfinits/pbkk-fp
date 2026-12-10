// Fitur: Mode bandingkan model
// connect with ../components/agent-ide/ComparePanel.vue, ../components/agent-ide/CompareResultCard.vue, ../composables/useIdeApi.ts
// connect with ../components/agent-ide/CompareJudgeSettings.vue, ../components/agent-ide/CompareHistory.vue, ../components/agent-ide/CompareStats.vue

import type { CompareAnswer } from '@/composables/useIdeApi';

export const MAX_COMPARE_MODELS = 6;

/** A saved answer as shown on a card; `running` while its request is in flight. */
export type CompareResult = Omit<CompareAnswer, 'status'> & {
    status: CompareAnswer['status'] | 'running';
    providerLabel: string;
    checking?: boolean;
};

export type RubricPreset = 'general' | 'code' | 'explain' | 'custom';

// Preset weights live on the server; they come back with every score.
export const RUBRIC_PRESETS: { id: RubricPreset; label: string }[] = [
    { id: 'general', label: 'Umum (seimbang)' },
    { id: 'code', label: 'Kode (utamakan ketepatan)' },
    { id: 'explain', label: 'Penjelasan (utamakan kejelasan)' },
    { id: 'custom', label: 'Atur bobot sendiri' },
];

export const CRITERIA = [
    'correctness',
    'completeness',
    'instruction_following',
    'clarity',
] as const;

export const CRITERION_LABELS: Record<string, string> = {
    correctness: 'Ketepatan',
    completeness: 'Kelengkapan',
    instruction_following: 'Ikut instruksi',
    clarity: 'Kejelasan',
};

export const DEFAULT_CUSTOM_WEIGHTS: Record<string, number> = {
    correctness: 40,
    completeness: 25,
    instruction_following: 20,
    clarity: 15,
};

/** Share of the final score that comes from the code checks, matching the server. */
export const CHECKS_SHARE = 40;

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

export function formatTokens(usage: CompareAnswer['usage'] | null): string {
    if (!usage || (usage.input === null && usage.output === null))
        return '— token';
    const part = (n: number | null) =>
        n === null ? '?' : n.toLocaleString('id-ID');
    return `${part(usage.input)} masuk · ${part(usage.output)} keluar`;
}

export function formatCost(usd: number | null): string {
    if (usd === null) return '';
    return usd < 0.01 ? `≈ $${usd.toFixed(4)}` : `≈ $${usd.toFixed(2)}`;
}

export function formatDate(iso: string | null): string {
    if (!iso) return '';
    return new Date(iso).toLocaleString('id-ID', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}
