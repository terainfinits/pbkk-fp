<!-- Fitur: Mode bandingkan model
connect with ./ChatPanel.vue, ./CompareResultCard.vue, ./CompareJudgeSettings.vue, ./CompareHistory.vue, ./CompareStats.vue
connect with ../../composables/useIdeApi.ts, ../../lib/aiProviders.ts, ../../lib/compare.ts, ../../pages/AgentIdeApp.vue -->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CompareHistory from './CompareHistory.vue';
import CompareJudgeSettings from './CompareJudgeSettings.vue';
import CompareResultCard from './CompareResultCard.vue';
import CompareStats from './CompareStats.vue';
import type {
    CompareAnswer,
    CompareJudgeTarget,
    Comparison,
    IdeApi,
} from '@/composables/useIdeApi';
import { providers, readStoredApiKey } from '@/lib/aiProviders';
import {
    DEFAULT_CUSTOM_WEIGHTS,
    MAX_COMPARE_MODELS,
    RUBRIC_PRESETS,
    compareKey,
    formatLatency,
    splitCompareKey,
    type CompareResult,
    type RubricPreset,
} from '@/lib/compare';

const props = defineProps<{ senopatiConfigured: boolean }>();
const emit = defineEmits<{ useModel: [provider: string, model: string] }>();

const ide = inject<{ api: IdeApi; openSettings?: () => void }>('ide')!;

const STORAGE = {
    selection: 'compare_selected_models',
    judge: 'compare_judge',
    secondJudge: 'compare_second_judge',
    preset: 'compare_preset',
    weights: 'compare_weights',
};
const NO_JUDGE = 'none';
const UNREACHABLE = 'Tidak dapat menghubungi server IDE.';

type View = 'results' | 'history' | 'stats';
const view = ref<View>('results');
const views: { id: View; label: string; icon: string }[] = [
    { id: 'results', label: 'Hasil', icon: 'fa-table-columns' },
    { id: 'history', label: 'Riwayat', icon: 'fa-clock-rotate-left' },
    { id: 'stats', label: 'Statistik', icon: 'fa-chart-simple' },
];

const prompt = ref('');
const comparison = ref<Omit<Comparison, 'answers'> | null>(null);
const results = ref<CompareResult[]>([]);
const selected = ref<string[]>([]);
const keyRevision = ref(0);
const refreshKey = ref(0);
let runId = 0;

const creating = ref(false);
const createError = ref('');
const judgeChoice = ref('');
const secondJudgeChoice = ref('');
const preset = ref<RubricPreset>('general');
const weights = ref<Record<string, number>>({ ...DEFAULT_CUSTOM_WEIGHTS });
const judging = ref(false);
const judgeError = ref('');

// A provider is usable only with a saved key; Senopati can also use the server's key.
const usableProviders = computed(() => {
    void keyRevision.value;
    return providers.filter(
        (p) =>
            readStoredApiKey(p.id) !== '' ||
            (p.id === 'senopati' && props.senopatiConfigured),
    );
});
const skippedProviders = computed(() =>
    providers.filter((p) => !usableProviders.value.includes(p)),
);
const usableKeys = computed(
    () =>
        new Set(
            usableProviders.value.flatMap((p) =>
                p.models.map((m) => compareKey(p.id, m)),
            ),
        ),
);

// Saved picks stay remembered while a key is missing, but only usable ones run.
const activeSelection = computed(() =>
    selected.value.filter((k) => usableKeys.value.has(k)),
);
const atLimit = computed(
    () => activeSelection.value.length >= MAX_COMPARE_MODELS,
);
const running = computed(
    () => creating.value || results.value.some((r) => r.status === 'running'),
);
const checking = computed(() => results.value.some((r) => r.checking));
const busy = computed(() => running.value || checking.value || judging.value);
const answered = computed(() =>
    results.value.filter((r) => r.status === 'done'),
);
const canRun = computed(
    () =>
        !busy.value &&
        activeSelection.value.length > 0 &&
        prompt.value.trim() !== '',
);
const contestantProviders = computed(
    () =>
        new Set(activeSelection.value.map((k) => splitCompareKey(k).provider)),
);

// Automatic judge: a model from a provider that is not being compared, so it
// does not favour its own family; otherwise a contestant already known to answer.
const effectiveJudge = computed(() => {
    if (judgeChoice.value === NO_JUDGE) return '';
    if (usableKeys.value.has(judgeChoice.value)) return judgeChoice.value;
    const outsider = [...usableKeys.value].find(
        (k) => !contestantProviders.value.has(splitCompareKey(k).provider),
    );
    return outsider ?? answered.value[0]?.key ?? activeSelection.value[0] ?? '';
});
const effectiveSecondJudge = computed(() =>
    effectiveJudge.value &&
    usableKeys.value.has(secondJudgeChoice.value) &&
    secondJudgeChoice.value !== effectiveJudge.value
        ? secondJudgeChoice.value
        : '',
);
const judgeSharesProvider = computed(
    () =>
        [effectiveJudge.value, effectiveSecondJudge.value]
            .filter(Boolean)
            .every((k) =>
                contestantProviders.value.has(splitCompareKey(k).provider),
            ) && !!effectiveJudge.value,
);
const weightsValid = computed(
    () =>
        preset.value !== 'custom' ||
        Object.values(weights.value).reduce((a, b) => a + (b || 0), 0) === 100,
);
const canRescore = computed(
    () =>
        !!comparison.value &&
        !!effectiveJudge.value &&
        weightsValid.value &&
        !busy.value &&
        answered.value.length > 0,
);

const summary = computed(() => {
    if (results.value.length === 0 || running.value) return '';
    const fastest = [...answered.value].sort(
        (a, b) => (a.latencyMs ?? Infinity) - (b.latencyMs ?? Infinity),
    )[0];
    const base = `${answered.value.length}/${results.value.length} model berhasil menjawab`;
    return fastest
        ? `${base} · tercepat: ${fastest.model} (${formatLatency(fastest.latencyMs)})`
        : base;
});

const judgedBy = computed(() => {
    const judges = comparison.value?.judges ?? [];
    if (!comparison.value?.judgedAt || judges.length === 0) return null;
    const ok = judges.filter((j) => !j.error);
    return {
        names: ok.map((j) => `${j.model} (${j.passes} putaran)`).join(' + '),
        failed: judges.filter((j) => j.error),
        preset:
            RUBRIC_PRESETS.find((p) => p.id === comparison.value?.preset)
                ?.label ?? comparison.value?.preset,
    };
});

function labelFor(provider: string) {
    return providers.find((p) => p.id === provider)?.label ?? provider;
}

function toResult(answer: CompareAnswer): CompareResult {
    return { ...answer, providerLabel: labelFor(answer.provider) };
}

function applyComparison(next: Comparison) {
    const { answers, ...meta } = next;
    comparison.value = meta;
    results.value = answers.map(toResult);
}

function updateAnswer(
    slot: CompareResult,
    answer: CompareAnswer | undefined,
    error?: string,
) {
    if (answer) Object.assign(slot, answer, { checking: false });
    else {
        slot.status = 'error';
        slot.error = error || 'Model gagal menjawab.';
        slot.checking = false;
    }
}

function isSelected(provider: string, model: string) {
    return activeSelection.value.includes(compareKey(provider, model));
}

function toggle(provider: string, model: string) {
    const key = compareKey(provider, model);
    if (selected.value.includes(key)) {
        selected.value = selected.value.filter((k) => k !== key);
    } else if (!atLimit.value) {
        selected.value = [...selected.value, key];
    }
}

// With nothing usable picked, start from the first model of each usable provider.
function ensureDefaultSelection() {
    if (activeSelection.value.length > 0) return;
    const defaults = usableProviders.value
        .slice(0, MAX_COMPARE_MODELS)
        .map((p) => compareKey(p.id, p.models[0]));
    selected.value = [...selected.value, ...defaults];
}

function refreshKeys() {
    keyRevision.value++;
    ensureDefaultSelection();
}

function remember(key: string, value: string) {
    try {
        localStorage.setItem(key, value);
    } catch {
        // storage blocked; the choice still works for this visit
    }
}

watch(selected, (v) => remember(STORAGE.selection, JSON.stringify(v)));
watch(judgeChoice, (v) => remember(STORAGE.judge, v));
watch(secondJudgeChoice, (v) => remember(STORAGE.secondJudge, v));
watch(preset, (v) => remember(STORAGE.preset, v));
watch(weights, (v) => remember(STORAGE.weights, JSON.stringify(v)), {
    deep: true,
});

onMounted(() => {
    try {
        const saved = JSON.parse(
            localStorage.getItem(STORAGE.selection) || '[]',
        );
        if (Array.isArray(saved)) {
            selected.value = saved.filter(
                (k): k is string => typeof k === 'string',
            );
        }
        judgeChoice.value = localStorage.getItem(STORAGE.judge) ?? '';
        secondJudgeChoice.value =
            localStorage.getItem(STORAGE.secondJudge) ?? '';
        const savedPreset = localStorage.getItem(STORAGE.preset);
        if (RUBRIC_PRESETS.some((p) => p.id === savedPreset)) {
            preset.value = savedPreset as RubricPreset;
        }
        const savedWeights = JSON.parse(
            localStorage.getItem(STORAGE.weights) || 'null',
        );
        if (savedWeights && typeof savedWeights === 'object') {
            weights.value = { ...DEFAULT_CUSTOM_WEIGHTS, ...savedWeights };
        }
    } catch {
        // ignore unreadable or blocked storage
    }
    ensureDefaultSelection();
    window.addEventListener('ide:keys-updated', refreshKeys);
});

onBeforeUnmount(() => {
    window.removeEventListener('ide:keys-updated', refreshKeys);
});

async function run() {
    if (!canRun.value) return;
    const text = prompt.value.trim();
    const current = ++runId;
    view.value = 'results';
    createError.value = '';
    judgeError.value = '';
    comparison.value = null;
    results.value = [];
    creating.value = true;

    const models = activeSelection.value
        .slice(0, MAX_COMPARE_MODELS)
        .map(splitCompareKey);
    const created = await ide.api.compareCreate(text, models).catch(() => ({
        success: false,
        error: UNREACHABLE,
        comparison: undefined,
    }));
    creating.value = false;
    if (current !== runId) return;
    if (!created.success || !created.comparison) {
        createError.value = created.error || 'Perbandingan gagal dibuat.';
        return;
    }
    applyComparison(created.comparison);
    const id = created.comparison.id;

    // One request per model, all at once: each card fills in as soon as its model answers.
    for (const slot of results.value) slot.status = 'running';
    await Promise.all(
        results.value.map(async (slot) => {
            const res = await ide.api
                .compareRun(id, slot.key, readStoredApiKey(slot.provider))
                .catch(() => ({
                    success: false,
                    error: UNREACHABLE,
                    answer: undefined,
                }));
            if (current === runId) updateAnswer(slot, res.answer, res.error);
        }),
    );
    if (current !== runId) return;

    await runChecks(id, current);
    if (current !== runId) return;
    if (effectiveJudge.value && weightsValid.value) await scoreAnswers();
    refreshKey.value++;
}

// Lints and sandbox-runs the code in every answer that has some, in parallel.
async function runChecks(id: number, current: number) {
    const targets = results.value.filter(
        (r) => r.status === 'done' && r.checkable,
    );
    await Promise.all(
        targets.map(async (slot) => {
            slot.checking = true;
            const res = await ide.api.compareCheck(id, slot.key).catch(() => ({
                success: false,
                error: UNREACHABLE,
                answer: undefined,
            }));
            if (current !== runId) return;
            if (res.answer)
                Object.assign(slot, res.answer, { checking: false });
            else slot.checking = false;
        }),
    );
}

function judgeTarget(key: string): CompareJudgeTarget {
    const { provider, model } = splitCompareKey(key);
    return { provider, model, apiKey: readStoredApiKey(provider) };
}

// Sends every successful answer to the judge(s); failed answers are not scored.
async function scoreAnswers() {
    const id = comparison.value?.id;
    if (!id || !effectiveJudge.value || answered.value.length === 0) return;
    const current = runId;
    judging.value = true;
    judgeError.value = '';

    const res = await ide.api
        .compareJudge(id, {
            preset: preset.value,
            weights: preset.value === 'custom' ? weights.value : undefined,
            judge: judgeTarget(effectiveJudge.value),
            secondJudge: effectiveSecondJudge.value
                ? judgeTarget(effectiveSecondJudge.value)
                : null,
        })
        .catch(() => ({
            success: false,
            error: UNREACHABLE,
            comparison: undefined,
        }));
    judging.value = false;
    if (current !== runId) return;

    if (!res.success || !res.comparison) {
        judgeError.value = res.error || 'Penilaian gagal.';
        return;
    }
    applyComparison(res.comparison);
    refreshKey.value++;
}

async function vote(key: string) {
    const id = comparison.value?.id;
    if (!id || !comparison.value) return;
    const next = comparison.value.userPickKey === key ? null : key;
    const res = await ide.api.compareVote(id, next).catch(() => null);
    if (res?.success && comparison.value?.id === id) {
        comparison.value.userPickKey = res.userPickKey ?? null;
        comparison.value.agrees = res.agrees ?? null;
        refreshKey.value++;
    }
}

async function openComparison(id: number) {
    if (busy.value) return;
    const res = await ide.api.compareShow(id).catch(() => null);
    if (!res?.success || !res.comparison) return;
    runId++;
    createError.value = '';
    judgeError.value = '';
    applyComparison(res.comparison);
    prompt.value = res.comparison.prompt;
    view.value = 'results';
}

function onDeleted(id: number) {
    if (comparison.value?.id === id) {
        comparison.value = null;
        results.value = [];
    }
    refreshKey.value++;
}
</script>

<template>
    <div class="flex min-h-0 flex-col">
        <nav
            class="flex shrink-0 items-center gap-1 border-b border-slate-800 px-3 py-1.5"
            aria-label="Tampilan mode bandingkan"
        >
            <button
                v-for="v in views"
                :key="v.id"
                type="button"
                class="flex items-center gap-1 rounded px-2 py-0.5 text-[10.5px] transition"
                :class="
                    view === v.id
                        ? 'bg-slate-800 text-slate-100'
                        : 'text-slate-400 hover:text-slate-200'
                "
                :aria-current="view === v.id ? 'page' : undefined"
                @click="view = v.id"
            >
                <i
                    class="fa-solid text-[9px]"
                    :class="v.icon"
                    aria-hidden="true"
                ></i>
                {{ v.label }}
            </button>
        </nav>

        <div class="min-h-0 flex-1 overflow-auto p-3">
            <CompareHistory
                v-if="view === 'history'"
                :refresh-key="refreshKey"
                :active-id="comparison?.id ?? null"
                @open="openComparison"
                @deleted="onDeleted"
            />
            <CompareStats
                v-else-if="view === 'stats'"
                :refresh-key="refreshKey"
            />

            <template v-else>
                <p
                    v-if="createError"
                    role="alert"
                    class="mb-3 text-[11px] text-rose-300"
                >
                    {{ createError }}
                </p>
                <div
                    v-if="creating"
                    class="flex h-full items-center justify-center gap-2 text-[11px] text-slate-400"
                >
                    <i
                        class="fa-solid fa-circle-notch fa-spin text-[10px]"
                        aria-hidden="true"
                    ></i>
                    Menyiapkan perbandingan…
                </div>
                <div
                    v-else-if="results.length === 0"
                    class="flex h-full flex-col items-center justify-center gap-2 px-6 text-center"
                >
                    <span
                        class="flex h-9 w-9 items-center justify-center rounded-xl border border-indigo-500/30 bg-indigo-600/15 text-indigo-300"
                    >
                        <i
                            class="fa-solid fa-code-compare text-sm"
                            aria-hidden="true"
                        ></i>
                    </span>
                    <p class="text-xs font-medium text-slate-200">
                        Satu prompt, beberapa model, jawaban berdampingan.
                    </p>
                    <p class="max-w-md text-[11px] leading-snug text-slate-500">
                        Pilih model di bawah lalu kirim prompt. Hanya provider
                        yang sudah punya API key yang ikut dibandingkan. Kode di
                        jawaban diperiksa (lint dan dijalankan di sandbox), lalu
                        model penilai memberi skor kualitas 0–100.
                    </p>
                </div>

                <template v-else>
                    <div class="mb-3 space-y-1">
                        <p
                            class="line-clamp-2 text-[11.5px] text-slate-300 select-text"
                            :title="comparison?.prompt"
                        >
                            <span class="font-semibold text-slate-500"
                                >Prompt:</span
                            >
                            {{ comparison?.prompt }}
                        </p>
                        <p
                            v-if="summary"
                            class="font-mono text-[10px] text-slate-500"
                        >
                            {{ summary }}
                        </p>
                        <div
                            role="status"
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[10.5px]"
                        >
                            <span
                                v-if="checking"
                                class="flex items-center gap-1.5 text-indigo-300"
                            >
                                <i
                                    class="fa-solid fa-circle-notch fa-spin text-[9px]"
                                    aria-hidden="true"
                                ></i>
                                Memeriksa kode di sandbox…
                            </span>
                            <span
                                v-else-if="judging"
                                class="flex items-center gap-1.5 text-indigo-300"
                            >
                                <i
                                    class="fa-solid fa-circle-notch fa-spin text-[9px]"
                                    aria-hidden="true"
                                ></i>
                                Menilai dengan
                                {{ splitCompareKey(effectiveJudge).model
                                }}{{
                                    effectiveSecondJudge
                                        ? ` dan ${splitCompareKey(effectiveSecondJudge).model}`
                                        : ''
                                }}
                                (2 putaran, urutan dibalik)…
                            </span>
                            <span
                                v-else-if="judgeError"
                                class="flex items-center gap-1.5 text-rose-300"
                            >
                                <i
                                    class="fa-solid fa-triangle-exclamation text-[9px]"
                                    aria-hidden="true"
                                ></i>
                                Penilaian gagal: {{ judgeError }}
                            </span>
                            <span
                                v-else-if="judgedBy"
                                class="text-slate-400"
                                title="Skor adalah penilaian model AI berdasarkan rubrik, digabung dengan hasil cek kode. Bukan kebenaran mutlak."
                            >
                                <i
                                    class="fa-solid fa-scale-balanced mr-1 text-[9px] text-slate-500"
                                    aria-hidden="true"
                                ></i>
                                Skor kualitas dari {{ judgedBy.names }} · rubrik
                                {{ judgedBy.preset }}
                                <span
                                    v-for="j in judgedBy.failed"
                                    :key="j.model"
                                    class="text-amber-300"
                                >
                                    · {{ j.model }} gagal menilai</span
                                >
                            </span>
                            <span
                                v-if="
                                    !busy &&
                                    comparison?.agrees !== null &&
                                    comparison?.agrees !== undefined
                                "
                                :class="
                                    comparison.agrees
                                        ? 'text-emerald-300'
                                        : 'text-sky-300'
                                "
                            >
                                ·
                                {{
                                    comparison.agrees
                                        ? 'Penilai setuju dengan pilihanmu'
                                        : 'Penilai memilih jawaban lain'
                                }}
                            </span>
                            <button
                                v-if="canRescore"
                                type="button"
                                class="rounded border px-1.5 py-0.5 text-[10px] transition"
                                :class="
                                    judgedBy || judgeError
                                        ? 'border-slate-700 text-slate-300 hover:bg-slate-800'
                                        : 'border-indigo-500/40 bg-indigo-600/15 text-indigo-200 hover:bg-indigo-600/25'
                                "
                                @click="scoreAnswers"
                            >
                                <i
                                    class="fa-solid mr-0.5 text-[8px]"
                                    :class="
                                        judgedBy || judgeError
                                            ? 'fa-rotate-right'
                                            : 'fa-scale-balanced'
                                    "
                                    aria-hidden="true"
                                ></i>
                                {{
                                    judgedBy || judgeError
                                        ? 'Nilai ulang'
                                        : 'Nilai jawaban'
                                }}
                            </button>
                        </div>
                    </div>
                    <div
                        class="grid [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))] gap-3"
                    >
                        <CompareResultCard
                            v-for="r in results"
                            :key="r.key"
                            :result="r"
                            :best="r.key === comparison?.bestId"
                            :picked="r.key === comparison?.userPickKey"
                            :can-vote="answered.length > 1 && !busy"
                            @vote="vote(r.key)"
                            @use-model="emit('useModel', r.provider, r.model)"
                        />
                    </div>
                </template>
            </template>
        </div>

        <form
            class="space-y-2 border-t border-slate-800 bg-[#090d16] p-2.5"
            @submit.prevent="run"
        >
            <div
                v-if="usableProviders.length === 0"
                class="flex items-center justify-between gap-2 rounded-lg border border-amber-500/35 bg-amber-950/30 px-2.5 py-1.5 text-[11px] text-amber-200"
            >
                <span class="flex items-center gap-1.5">
                    <i
                        class="fa-solid fa-key text-[10px] text-amber-400"
                        aria-hidden="true"
                    ></i>
                    Belum ada provider dengan API key untuk dibandingkan.
                </span>
                <button
                    type="button"
                    class="shrink-0 rounded border border-amber-400/40 bg-amber-500/20 px-2 py-0.5 text-[10px] font-semibold text-amber-200 hover:bg-amber-500/30"
                    @click="ide.openSettings?.()"
                >
                    Atur Key
                </button>
            </div>

            <template v-else>
                <fieldset class="space-y-1.5" :disabled="busy">
                    <legend
                        class="flex w-full items-center justify-between text-[10px] text-slate-400"
                    >
                        <span>Model yang dibandingkan</span>
                        <span
                            class="font-mono"
                            :class="atLimit ? 'text-amber-300' : ''"
                            >{{ activeSelection.length }}/{{
                                MAX_COMPARE_MODELS
                            }}</span
                        >
                    </legend>
                    <div class="max-h-36 space-y-1.5 overflow-auto pr-1">
                        <div
                            v-for="p in usableProviders"
                            :key="p.id"
                            class="flex flex-wrap items-center gap-1"
                        >
                            <span
                                class="mr-1 w-full text-[10px] font-medium text-slate-500 sm:w-auto"
                                >{{ p.label }}</span
                            >
                            <button
                                v-for="m in p.models"
                                :key="m"
                                type="button"
                                :aria-pressed="isSelected(p.id, m)"
                                :disabled="!isSelected(p.id, m) && atLimit"
                                class="rounded-md border px-1.5 py-0.5 font-mono text-[10px] transition disabled:cursor-not-allowed disabled:opacity-40"
                                :class="
                                    isSelected(p.id, m)
                                        ? 'border-indigo-500/60 bg-indigo-600/20 text-indigo-200'
                                        : 'border-slate-700 bg-[#0e1424] text-slate-400 hover:text-slate-200'
                                "
                                @click="toggle(p.id, m)"
                            >
                                <i
                                    v-if="isSelected(p.id, m)"
                                    class="fa-solid fa-check mr-0.5 text-[8px]"
                                    aria-hidden="true"
                                ></i>
                                {{ m }}
                            </button>
                        </div>
                    </div>
                </fieldset>

                <CompareJudgeSettings
                    v-model:judge="judgeChoice"
                    v-model:second-judge="secondJudgeChoice"
                    v-model:preset="preset"
                    v-model:weights="weights"
                    :usable-providers="usableProviders"
                    :effective-judge="effectiveJudge"
                    :disabled="busy"
                />
                <p
                    v-if="judgeSharesProvider"
                    class="text-[10px] leading-snug text-amber-300/90"
                >
                    <i
                        class="fa-solid fa-triangle-exclamation mr-0.5 text-[9px]"
                        aria-hidden="true"
                    ></i>
                    Penilai berasal dari provider yang ikut dibandingkan, jadi
                    skornya bisa condong ke jawaban provider itu. Tambahkan API
                    key provider lain untuk penilai yang lebih netral.
                </p>
            </template>

            <p
                v-if="skippedProviders.length > 0 && usableProviders.length > 0"
                class="text-[10px] leading-snug text-slate-500"
            >
                Dilewati karena belum ada API key:
                {{ skippedProviders.map((p) => p.label).join(', ') }}.
                <button
                    type="button"
                    class="text-indigo-300 underline-offset-2 hover:underline"
                    @click="ide.openSettings?.()"
                >
                    Atur Key
                </button>
            </p>

            <div
                class="rounded-xl border border-slate-700/90 bg-[#0e1424] transition-colors focus-within:border-indigo-500/80"
            >
                <textarea
                    v-model="prompt"
                    rows="3"
                    aria-label="Prompt untuk dibandingkan"
                    class="block w-full resize-y bg-transparent px-3 pt-2.5 pb-1.5 text-[13px] leading-snug text-slate-100 outline-none select-text placeholder:text-slate-500"
                    placeholder="Tulis satu prompt untuk dijawab semua model terpilih…"
                    @keydown.enter.exact.prevent="run"
                ></textarea>
                <div class="flex items-center justify-between px-2.5 pt-1 pb-2">
                    <span class="font-mono text-[10px] text-slate-500"
                        >Enter kirim · Shift+Enter baris baru</span
                    >
                    <button
                        type="submit"
                        :disabled="!canRun"
                        class="flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-medium text-white shadow-sm shadow-indigo-500/20 transition hover:bg-indigo-500 disabled:opacity-40 disabled:hover:bg-indigo-600"
                    >
                        <i
                            :class="
                                busy
                                    ? 'fa-solid fa-circle-notch fa-spin'
                                    : 'fa-solid fa-code-compare'
                            "
                            class="text-[10px]"
                            aria-hidden="true"
                        ></i>
                        <span>{{
                            running
                                ? 'Membandingkan…'
                                : checking
                                  ? 'Memeriksa kode…'
                                  : judging
                                    ? 'Menilai…'
                                    : `Bandingkan (${Math.min(activeSelection.length, MAX_COMPARE_MODELS)})`
                        }}</span>
                    </button>
                </div>
            </div>
        </form>
    </div>
</template>
