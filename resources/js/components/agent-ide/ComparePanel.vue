<!-- Fitur: Mode bandingkan model
connect with ./ChatPanel.vue, ./CompareResultCard.vue, ../../composables/useIdeApi.ts, ../../lib/aiProviders.ts, ../../lib/compare.ts -->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CompareResultCard from './CompareResultCard.vue';
import type {
    CompareJudgeResponse,
    CompareRunResponse,
    IdeApi,
} from '@/composables/useIdeApi';
import { providers, readStoredApiKey } from '@/lib/aiProviders';
import {
    MAX_COMPARE_MODELS,
    RUBRIC_PRESETS,
    compareKey,
    formatLatency,
    splitCompareKey,
    type CompareResult,
    type RubricPreset,
} from '@/lib/compare';

const props = defineProps<{ senopatiConfigured: boolean }>();

const ide = inject<{ api: IdeApi; openSettings?: () => void }>('ide')!;

const SELECTION_KEY = 'compare_selected_models';
const JUDGE_KEY = 'compare_judge';
const PRESET_KEY = 'compare_preset';
const NO_JUDGE = 'none';

const prompt = ref('');
const lastPrompt = ref('');
const results = ref<CompareResult[]>([]);
const selected = ref<string[]>([]);
const keyRevision = ref(0);
let runId = 0;

// '' = automatic choice, NO_JUDGE = skip scoring, otherwise a compare key.
const judgeChoice = ref('');
const preset = ref<RubricPreset>('general');
const judging = ref(false);
const judgeError = ref('');
const judgedBy = ref<{ model: string; preset: string; passes: number } | null>(
    null,
);
const bestId = ref<string | null>(null);
let judgeRunId = 0;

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
const running = computed(() =>
    results.value.some((r) => r.status === 'running'),
);
const answered = computed(() =>
    results.value.filter((r) => r.status === 'done'),
);
const canRun = computed(
    () =>
        !running.value &&
        !judging.value &&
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
const judgeSharesProvider = computed(
    () =>
        !!effectiveJudge.value &&
        contestantProviders.value.has(
            splitCompareKey(effectiveJudge.value).provider,
        ),
);
const canRescore = computed(
    () =>
        !!effectiveJudge.value &&
        !running.value &&
        !judging.value &&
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

function labelFor(provider: string) {
    return providers.find((p) => p.id === provider)?.label ?? provider;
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

watch(selected, (keys) => remember(SELECTION_KEY, JSON.stringify(keys)));
watch(judgeChoice, (choice) => remember(JUDGE_KEY, choice));
watch(preset, (value) => remember(PRESET_KEY, value));

onMounted(() => {
    try {
        const saved = JSON.parse(localStorage.getItem(SELECTION_KEY) || '[]');
        if (Array.isArray(saved)) {
            selected.value = saved.filter(
                (k): k is string => typeof k === 'string',
            );
        }
        judgeChoice.value = localStorage.getItem(JUDGE_KEY) ?? '';
        const savedPreset = localStorage.getItem(PRESET_KEY);
        if (RUBRIC_PRESETS.some((p) => p.id === savedPreset)) {
            preset.value = savedPreset as RubricPreset;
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

function clearScores() {
    judgeRunId++;
    judging.value = false;
    judgeError.value = '';
    judgedBy.value = null;
    bestId.value = null;
    for (const r of results.value) r.score = null;
}

async function run() {
    if (!canRun.value) return;
    const text = prompt.value.trim();
    const current = ++runId;
    lastPrompt.value = text;
    clearScores();

    results.value = activeSelection.value
        .slice(0, MAX_COMPARE_MODELS)
        .map((key) => {
            const { provider, model } = splitCompareKey(key);
            return {
                key,
                provider,
                providerLabel: labelFor(provider),
                model,
                status: 'running',
                text: '',
                error: '',
                latencyMs: null,
                usage: null,
                score: null,
            };
        });

    // One request per model, all at once: each card fills in as soon as its model answers.
    await Promise.all(
        results.value.map(async (slot) => {
            let response: CompareRunResponse;
            try {
                response = await ide.api.compareRun({
                    provider: slot.provider,
                    model: slot.model,
                    apiKey: readStoredApiKey(slot.provider),
                    prompt: text,
                });
            } catch {
                response = {
                    success: false,
                    error: 'Tidak dapat menghubungi server IDE.',
                };
            }
            if (current !== runId) return;
            const ok = response.success && !!response.text;
            slot.status = ok ? 'done' : 'error';
            slot.text = ok ? (response.text as string) : '';
            slot.error = ok ? '' : response.error || 'Model gagal menjawab.';
            slot.latencyMs = response.latencyMs ?? null;
            slot.usage = response.usage ?? null;
        }),
    );

    if (current === runId) await scoreAnswers();
}

// Sends every successful answer to the judge; failed answers are not scored.
async function scoreAnswers() {
    const judgeKey = effectiveJudge.value;
    const graded = answered.value;
    if (!judgeKey || graded.length === 0) return;

    clearScores();
    const current = judgeRunId;
    judging.value = true;
    const { provider, model } = splitCompareKey(judgeKey);
    const presetId = preset.value;

    let response: CompareJudgeResponse;
    try {
        response = await ide.api.compareJudge({
            prompt: lastPrompt.value,
            preset: presetId,
            judge: { provider, model, apiKey: readStoredApiKey(provider) },
            answers: graded.map((r) => ({
                id: r.key,
                text: r.text,
                latencyMs: r.latencyMs,
            })),
        });
    } catch {
        response = {
            success: false,
            error: 'Tidak dapat menghubungi server IDE.',
        };
    }
    if (current !== judgeRunId) return;
    judging.value = false;

    if (!response.success || !response.results) {
        judgeError.value = response.error || 'Penilaian gagal.';
        return;
    }
    for (const { id, ...score } of response.results) {
        const card = results.value.find((r) => r.key === id);
        if (card) card.score = score;
    }
    bestId.value = response.bestId ?? null;
    judgedBy.value = {
        model,
        preset:
            RUBRIC_PRESETS.find((p) => p.id === presetId)?.label ?? presetId,
        passes: response.passes ?? 0,
    };
}
</script>

<template>
    <div class="flex min-h-0 flex-col">
        <div class="min-h-0 flex-1 overflow-auto p-3">
            <div
                v-if="results.length === 0"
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
                <p class="max-w-sm text-[11px] leading-snug text-slate-500">
                    Pilih model di bawah lalu kirim prompt. Hanya provider yang
                    sudah punya API key yang ikut dibandingkan. Model penilai
                    memberi skor kualitas 0–100 untuk tiap jawaban.
                </p>
            </div>

            <template v-else>
                <div class="mb-3 space-y-1">
                    <p
                        class="line-clamp-2 text-[11.5px] text-slate-300 select-text"
                        :title="lastPrompt"
                    >
                        <span class="font-semibold text-slate-500"
                            >Prompt:</span
                        >
                        {{ lastPrompt }}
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
                            v-if="judging"
                            class="flex items-center gap-1.5 text-indigo-300"
                        >
                            <i
                                class="fa-solid fa-circle-notch fa-spin text-[9px]"
                                aria-hidden="true"
                            ></i>
                            Menilai dengan
                            {{ splitCompareKey(effectiveJudge).model }} (2
                            putaran, urutan dibalik)…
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
                            title="Skor adalah penilaian model AI berdasarkan rubrik, bukan kebenaran mutlak."
                        >
                            <i
                                class="fa-solid fa-scale-balanced mr-1 text-[9px] text-slate-500"
                                aria-hidden="true"
                            ></i>
                            Skor kualitas dari {{ judgedBy.model }} · rubrik
                            {{ judgedBy.preset }} ·
                            {{
                                judgedBy.passes === 2
                                    ? '2 putaran (urutan dibalik)'
                                    : '1 putaran, konsistensi tidak dicek'
                            }}
                        </span>
                        <button
                            v-if="canRescore && (judgeError || judgedBy)"
                            type="button"
                            class="rounded border border-slate-700 px-1.5 py-0.5 text-[10px] text-slate-300 transition hover:bg-slate-800"
                            @click="scoreAnswers"
                        >
                            <i
                                class="fa-solid fa-rotate-right mr-0.5 text-[8px]"
                                aria-hidden="true"
                            ></i>
                            Nilai ulang
                        </button>
                        <button
                            v-else-if="
                                canRescore && !judgedBy && !running && !judging
                            "
                            type="button"
                            class="rounded border border-indigo-500/40 bg-indigo-600/15 px-1.5 py-0.5 text-[10px] text-indigo-200 transition hover:bg-indigo-600/25"
                            @click="scoreAnswers"
                        >
                            <i
                                class="fa-solid fa-scale-balanced mr-0.5 text-[8px]"
                                aria-hidden="true"
                            ></i>
                            Nilai jawaban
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
                        :best="r.key === bestId"
                    />
                </div>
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
                <fieldset class="space-y-1.5" :disabled="running || judging">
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

                <fieldset
                    class="flex flex-wrap items-center gap-x-3 gap-y-1.5"
                    :disabled="running || judging"
                >
                    <legend class="sr-only">Penilaian jawaban</legend>
                    <label
                        class="flex min-w-0 items-center gap-1.5 text-[10px] text-slate-400"
                    >
                        Penilai
                        <select
                            v-model="judgeChoice"
                            class="max-w-[14rem] min-w-0 rounded-md border border-slate-700/90 bg-[#0e1424] px-1.5 py-0.5 font-mono text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                        >
                            <option value="">
                                Otomatis{{
                                    effectiveJudge && judgeChoice === ''
                                        ? ` (${splitCompareKey(effectiveJudge).model})`
                                        : ''
                                }}
                            </option>
                            <option :value="NO_JUDGE">Tanpa penilaian</option>
                            <optgroup
                                v-for="p in usableProviders"
                                :key="p.id"
                                :label="p.label"
                            >
                                <option
                                    v-for="m in p.models"
                                    :key="m"
                                    :value="compareKey(p.id, m)"
                                >
                                    {{ m }}
                                </option>
                            </optgroup>
                        </select>
                    </label>
                    <label
                        v-if="effectiveJudge"
                        class="flex items-center gap-1.5 text-[10px] text-slate-400"
                    >
                        Rubrik
                        <select
                            v-model="preset"
                            class="rounded-md border border-slate-700/90 bg-[#0e1424] px-1.5 py-0.5 text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                        >
                            <option
                                v-for="p in RUBRIC_PRESETS"
                                :key="p.id"
                                :value="p.id"
                            >
                                {{ p.label }}
                            </option>
                        </select>
                    </label>
                </fieldset>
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
                                running || judging
                                    ? 'fa-solid fa-circle-notch fa-spin'
                                    : 'fa-solid fa-code-compare'
                            "
                            class="text-[10px]"
                            aria-hidden="true"
                        ></i>
                        <span>{{
                            running
                                ? 'Membandingkan…'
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
