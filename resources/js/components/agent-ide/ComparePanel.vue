<!-- Fitur: Mode bandingkan model
connect with ./ChatPanel.vue, ./CompareResultCard.vue, ../../composables/useIdeApi.ts, ../../lib/aiProviders.ts, ../../lib/compare.ts -->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CompareResultCard from './CompareResultCard.vue';
import type { CompareRunResponse, IdeApi } from '@/composables/useIdeApi';
import { providers, readStoredApiKey } from '@/lib/aiProviders';
import {
    MAX_COMPARE_MODELS,
    compareKey,
    formatLatency,
    type CompareResult,
} from '@/lib/compare';

const props = defineProps<{ senopatiConfigured: boolean }>();

const ide = inject<{ api: IdeApi; openSettings?: () => void }>('ide')!;

const SELECTION_KEY = 'compare_selected_models';
const prompt = ref('');
const lastPrompt = ref('');
const results = ref<CompareResult[]>([]);
const selected = ref<string[]>([]);
const keyRevision = ref(0);
let runId = 0;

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
const canRun = computed(
    () =>
        !running.value &&
        activeSelection.value.length > 0 &&
        prompt.value.trim() !== '',
);

const summary = computed(() => {
    if (results.value.length === 0 || running.value) return '';
    const done = results.value.filter((r) => r.status === 'done');
    const fastest = [...done].sort(
        (a, b) => (a.latencyMs ?? Infinity) - (b.latencyMs ?? Infinity),
    )[0];
    const base = `${done.length}/${results.value.length} model berhasil menjawab`;
    return fastest
        ? `${base} · tercepat: ${fastest.model} (${formatLatency(fastest.latencyMs)})`
        : base;
});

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

watch(selected, (keys) => {
    try {
        localStorage.setItem(SELECTION_KEY, JSON.stringify(keys));
    } catch {
        // storage blocked; the selection still works for this visit
    }
});

onMounted(() => {
    try {
        const saved = JSON.parse(localStorage.getItem(SELECTION_KEY) || '[]');
        if (Array.isArray(saved)) {
            selected.value = saved.filter(
                (k): k is string => typeof k === 'string',
            );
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
    lastPrompt.value = text;

    results.value = activeSelection.value
        .slice(0, MAX_COMPARE_MODELS)
        .map((key) => {
            const split = key.indexOf('::');
            const provider = key.slice(0, split);
            return {
                key,
                provider,
                providerLabel:
                    providers.find((p) => p.id === provider)?.label ?? provider,
                model: key.slice(split + 2),
                status: 'running',
                text: '',
                error: '',
                latencyMs: null,
                usage: null,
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
                    sudah punya API key yang ikut dibandingkan.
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
                        role="status"
                        class="font-mono text-[10px] text-slate-500"
                    >
                        {{ summary }}
                    </p>
                </div>
                <div
                    class="grid [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))] gap-3"
                >
                    <CompareResultCard
                        v-for="r in results"
                        :key="r.key"
                        :result="r"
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

            <fieldset v-else class="space-y-1.5" :disabled="running">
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
                                running
                                    ? 'fa-solid fa-circle-notch fa-spin'
                                    : 'fa-solid fa-code-compare'
                            "
                            class="text-[10px]"
                            aria-hidden="true"
                        ></i>
                        <span>{{
                            running
                                ? 'Membandingkan…'
                                : `Bandingkan (${Math.min(activeSelection.length, MAX_COMPARE_MODELS)})`
                        }}</span>
                    </button>
                </div>
            </div>
        </form>
    </div>
</template>
