<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { providers, readStoredApiKey } from '@/lib/aiProviders';

export type AgentStartOptions = {
    provider: string;
    model: string;
    apiKey: string;
};

/** normal = the coding agent; stream = live SSE chat; compare = one prompt sent to several models. */
export type ChatMode = 'normal' | 'stream' | 'compare';

const props = defineProps<{
    blockedReason: string;
    startAgent: (text: string, options: AgentStartOptions) => Promise<boolean>;
    startStream?: (text: string, options: AgentStartOptions) => Promise<boolean>;
    mode: ChatMode;
}>();
const emit = defineEmits<{ 'update:mode': [mode: ChatMode] }>();

const modes: { id: ChatMode; label: string; icon: string; title: string }[] = [
    { id: 'normal', label: 'Normal', icon: 'fa-wand-magic-sparkles', title: 'Coding agent dengan satu model' },
    { id: 'stream', label: 'Chat', icon: 'fa-bolt', title: 'Chat streaming real-time (SSE)' },
    { id: 'compare', label: 'Bandingkan', icon: 'fa-code-compare', title: 'Kirim satu prompt ke beberapa model' },
];

const ide = inject<{
    openSettings?: () => void;
    state?: { toggleChat?: () => void };
} | undefined>('ide', undefined);
const prompt = ref('');

const selectedProvider = ref('senopati');
const selectedModel = ref('qwen3:14b');
const customModel = ref('');
const useCustomModel = ref(false);
const keyRevision = ref(0);

const currentProviderConfig = computed(
    () =>
        providers.find((p) => p.id === selectedProvider.value) ?? providers[0],
);

const availableModels = computed(() => {
    void keyRevision.value;
    const preset = currentProviderConfig.value.models;
    try {
        const raw = localStorage.getItem('agent_models_' + selectedProvider.value);
        if (!raw) return preset;
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed) || parsed.length === 0) return preset;
        const discovered = parsed.filter((m): m is string => typeof m === 'string' && m.trim() !== '');
        return Array.from(new Set([...preset, ...discovered]));
    } catch {
        return preset;
    }
});

const storedApiKey = computed(() => {
    void keyRevision.value;
    return readStoredApiKey(selectedProvider.value);
});

const missingApiKey = computed(
    () => currentProviderConfig.value.requiresKey && !storedApiKey.value,
);

const effectiveModel = computed(() =>
    useCustomModel.value && customModel.value.trim()
        ? customModel.value.trim()
        : selectedModel.value,
);

function persistSelection() {
    try {
        localStorage.setItem('agent_selected_provider', selectedProvider.value);
        localStorage.setItem('agent_selected_model', effectiveModel.value);
    } catch {
        // ignore storage restrictions
    }
}

watch(selectedProvider, (next) => {
    const cfg = providers.find((p) => p.id === next) ?? providers[0];
    if (!cfg.models.includes(selectedModel.value)) {
        selectedModel.value = cfg.models[0];
    }
    useCustomModel.value = false;
    persistSelection();
});

watch([selectedModel, customModel, useCustomModel], () => {
    persistSelection();
});

function refreshKeys() {
    keyRevision.value++;
}

onMounted(() => {
    try {
        const savedProvider = localStorage.getItem('agent_selected_provider');
        const savedModel = localStorage.getItem('agent_selected_model');
        if (savedProvider && providers.some((p) => p.id === savedProvider)) {
            selectedProvider.value = savedProvider;
        }
        const cfg = currentProviderConfig.value;
        const deprecatedGemini = ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'];
        const deprecatedOllama = ['qwen3:14b', 'kimi-k2:1t', 'deepseek-coder-v2'];
        const resolvedSavedModel =
            (selectedProvider.value === 'gemini' && savedModel && deprecatedGemini.includes(savedModel)) ||
            (selectedProvider.value === 'ollama_cloud' && savedModel && deprecatedOllama.includes(savedModel))
                ? cfg.models[0]
                : savedModel;
        if (resolvedSavedModel) {
            if (cfg.models.includes(resolvedSavedModel)) {
                selectedModel.value = resolvedSavedModel;
                useCustomModel.value = false;
            } else {
                selectedModel.value = cfg.models[0];
                customModel.value = resolvedSavedModel;
                useCustomModel.value = true;
            }
        }
    } catch {
        // ignore
    }
    window.addEventListener('ide:keys-updated', refreshKeys);
});

onBeforeUnmount(() => {
    window.removeEventListener('ide:keys-updated', refreshKeys);
});

/** Lets compare mode hand a model over to normal mode. */
function selectModel(provider: string, model: string) {
    const cfg = providers.find((p) => p.id === provider);
    if (!cfg) return;
    selectedProvider.value = provider;
    if (cfg.models.includes(model)) {
        selectedModel.value = model;
        useCustomModel.value = false;
    } else {
        customModel.value = model;
        useCustomModel.value = true;
    }
}
defineExpose({ selectModel });

async function submit() {
    const text = prompt.value;
    if (!text.trim()) return;
    if (props.mode === 'stream') {
        if (!props.startStream) return;
        const ok = await props.startStream(text, {
            provider: selectedProvider.value,
            model: effectiveModel.value,
            apiKey: storedApiKey.value,
        });
        if (ok && prompt.value === text) prompt.value = '';
        return;
    }
    if (props.blockedReason || missingApiKey.value) return;
    const ok = await props.startAgent(text, {
        provider: selectedProvider.value,
        model: effectiveModel.value,
        apiKey: storedApiKey.value,
    });
    if (ok && prompt.value === text) prompt.value = '';
}
</script>

<template>
    <aside
        class="chat-panel flex shrink-0 flex-col border-l border-slate-800 bg-[#0b0f1a]"
    >
        <header
            class="flex h-10 shrink-0 items-center justify-between border-b border-slate-800 bg-[#0d1322] px-3.5"
        >
            <div class="flex min-w-0 items-center gap-2">
                <span
                    class="flex h-5 w-5 shrink-0 items-center justify-center rounded-md border border-indigo-500/30 bg-indigo-600/20 text-indigo-400"
                >
                    <i
                        class="fa-solid text-[10px]"
                        :class="
                            mode === 'compare'
                                ? 'fa-code-compare'
                                : mode === 'stream'
                                  ? 'fa-bolt'
                                  : 'fa-wand-magic-sparkles'
                        "
                        aria-hidden="true"
                    ></i>
                </span>
                <h2 class="truncate text-xs font-semibold tracking-wide text-slate-200">
                    {{
                        mode === 'compare'
                            ? 'Bandingkan Model'
                            : mode === 'stream'
                              ? 'Chat Streaming'
                              : 'Coding Agent'
                    }}
                </h2>
            </div>
            <div class="flex shrink-0 items-center gap-1.5">
                <div
                    role="radiogroup"
                    aria-label="Mode panel"
                    class="flex rounded-md border border-slate-700/90 bg-[#0e1424] p-0.5"
                >
                    <button
                        v-for="m in modes"
                        :key="m.id"
                        type="button"
                        role="radio"
                        :aria-checked="mode === m.id"
                        :title="m.title"
                        class="flex items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-medium transition"
                        :class="
                            mode === m.id
                                ? 'bg-indigo-600 text-white'
                                : 'text-slate-400 hover:text-slate-200'
                        "
                        @click="emit('update:mode', m.id)"
                    >
                        <i class="fa-solid text-[9px]" :class="m.icon" aria-hidden="true"></i>
                        {{ m.label }}
                    </button>
                </div>
                <button
                    type="button"
                    title="Sembunyikan panel Coding Agent (Alt+A)"
                    aria-label="Sembunyikan panel Coding Agent"
                    class="inline-flex h-6 w-6 items-center justify-center rounded text-slate-400 transition hover:bg-slate-800 hover:text-slate-200"
                    @click="ide?.state?.toggleChat?.()"
                >
                    <i class="fa-solid fa-xmark text-xs"></i>
                </button>
            </div>
        </header>

        <!-- v-show, not v-if: switching modes must not tear down a running agent or clear compare results -->
        <div v-show="mode === 'normal'" class="flex min-h-0 flex-1 flex-col">
            <slot name="agent" />
        </div>
        <div v-show="mode === 'stream'" class="flex min-h-0 flex-1 flex-col">
            <slot name="stream" />
        </div>
        <div v-show="mode === 'compare'" class="flex min-h-0 flex-1 flex-col">
            <slot name="compare" />
        </div>

        <!-- Prompt input + Provider & Model Selector -->
        <form
            v-show="mode === 'normal' || mode === 'stream'"
            class="space-y-2 border-t border-slate-800 bg-[#090d16] p-2.5"
            @submit.prevent="submit"
        >
            <!-- Selector Provider & Model -->
            <div class="flex flex-wrap items-center gap-1.5">
                <select
                    v-model="selectedProvider"
                    aria-label="Pilih provider AI"
                    class="min-w-0 flex-1 rounded-lg border border-slate-700/90 bg-[#0e1424] px-2 py-1 text-[11px] text-slate-200 outline-none focus:border-indigo-500"
                >
                    <option
                        v-for="p in providers"
                        :key="p.id"
                        :value="p.id"
                    >
                        {{ p.label }}
                    </option>
                </select>

                <select
                    v-if="!useCustomModel"
                    v-model="selectedModel"
                    aria-label="Pilih model AI"
                    class="min-w-0 flex-1 rounded-lg border border-slate-700/90 bg-[#0e1424] px-2 py-1 font-mono text-[11px] text-indigo-200 outline-none focus:border-indigo-500"
                >
                    <option
                        v-for="m in availableModels"
                        :key="m"
                        :value="m"
                    >
                        {{ m }}
                    </option>
                </select>
                <input
                    v-else
                    v-model="customModel"
                    type="text"
                    aria-label="Nama model kustom"
                    placeholder="Nama model…"
                    class="min-w-0 flex-1 rounded-lg border border-indigo-500/60 bg-[#0e1424] px-2 py-1 font-mono text-[11px] text-indigo-200 outline-none"
                />
                <button
                    type="button"
                    :title="
                        useCustomModel
                            ? 'Gunakan daftar preset'
                            : 'Ketik nama model kustom'
                    "
                    class="shrink-0 rounded-lg border border-slate-700/90 bg-[#0e1424] px-2 py-1 text-[10px] text-slate-400 transition hover:text-slate-200"
                    @click="useCustomModel = !useCustomModel"
                >
                    <i
                        :class="
                            useCustomModel
                                ? 'fa-solid fa-list'
                                : 'fa-solid fa-pen'
                        "
                    ></i>
                </button>
            </div>

            <!-- Peringatan API Key belum diisi untuk provider non-Senopati -->
            <div
                v-if="missingApiKey"
                class="flex items-center justify-between gap-2 rounded-lg border border-amber-500/35 bg-amber-950/30 px-2.5 py-1.5 text-[11px] text-amber-200"
            >
                <span class="flex items-center gap-1.5">
                    <i class="fa-solid fa-key text-[10px] text-amber-400"></i>
                    <span
                        >API Key {{ currentProviderConfig.label }} belum
                        diisi.</span
                    >
                </span>
                <button
                    type="button"
                    class="shrink-0 rounded bg-amber-500/20 border border-amber-400/40 px-2 py-0.5 text-[10px] font-semibold text-amber-200 hover:bg-amber-500/30"
                    @click="ide?.openSettings?.()"
                >
                    Atur Key
                </button>
            </div>

            <p
                v-if="mode === 'normal' && blockedReason"
                id="prompt-blocked"
                role="status"
                class="flex items-center gap-1.5 rounded-lg border border-amber-500/25 bg-amber-950/30 px-2.5 py-1.5 text-[11px] leading-snug text-amber-300"
            >
                <i
                    class="fa-solid fa-circle-info shrink-0 text-[10px] text-amber-400"
                    aria-hidden="true"
                ></i>
                <span>{{ blockedReason }}</span>
            </p>
            <div
                class="rounded-xl border border-slate-700/90 bg-[#0e1424] transition-colors focus-within:border-indigo-500/80"
            >
                <textarea
                    v-model="prompt"
                    rows="3"
                    aria-label="Prompt tugas coding"
                    :aria-describedby="
                        blockedReason ? 'prompt-blocked' : undefined
                    "
                    class="block w-full resize-y bg-transparent px-3 pt-2.5 pb-1.5 text-[13px] leading-snug text-slate-100 outline-none select-text placeholder:text-slate-500"
                    placeholder="Jelaskan perubahan kode atau bug yang ingin diperbaiki…"
                    @keydown.enter.exact.prevent="submit"
                ></textarea>
                <div class="flex items-center justify-between px-2.5 pt-1 pb-2">
                    <span class="font-mono text-[10px] text-slate-500"
                        >Enter kirim · Shift+Enter baris baru</span
                    >
                    <button
                        type="submit"
                        :title="
                            blockedReason ||
                            (missingApiKey
                                ? `Isi API Key ${currentProviderConfig.label} terlebih dahulu`
                                : !prompt.trim()
                                  ? 'Tulis instruksi terlebih dahulu'
                                  : 'Kirim instruksi ke agent')
                        "
                        :disabled="
                            (mode === 'normal' && (!!blockedReason || missingApiKey)) || !prompt.trim()
                        "
                        class="flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-medium text-white shadow-sm shadow-indigo-500/20 transition hover:bg-indigo-500 disabled:opacity-40 disabled:hover:bg-indigo-600"
                    >
                        <i class="fa-solid fa-arrow-up text-[10px]"></i>
                        <span>Kirim</span>
                    </button>
                </div>
            </div>
        </form>
    </aside>
</template>
