<script setup lang="ts">
import { ref } from 'vue';

const props = defineProps<{
    blockedReason: string;
    startAgent: (text: string) => Promise<boolean>;
}>();
const prompt = ref('');

async function submit() {
    const text = prompt.value;
    if (props.blockedReason || !text.trim()) return;
    if ((await props.startAgent(text)) && prompt.value === text)
        prompt.value = '';
}
</script>

<template>
    <aside
        class="chat-panel flex shrink-0 flex-col border-l border-slate-800 bg-[#0b0f1a]"
    >
        <header
            class="flex h-10 shrink-0 items-center justify-between border-b border-slate-800 bg-[#0d1322] px-3.5"
        >
            <div class="flex items-center gap-2">
                <span
                    class="flex h-5 w-5 items-center justify-center rounded-md border border-indigo-500/30 bg-indigo-600/20 text-indigo-400"
                >
                    <i
                        class="fa-solid fa-wand-magic-sparkles text-[10px]"
                        aria-hidden="true"
                    ></i>
                </span>
                <h2 class="text-xs font-semibold tracking-wide text-slate-200">
                    Senopati Agent
                </h2>
            </div>
            <span
                class="rounded border border-slate-700/70 bg-slate-800/90 px-1.5 py-0.5 font-mono text-[10px] text-slate-400"
                >Harness</span
            >
        </header>
        <slot name="agent" />
        <!-- Prompt input -->
        <form
            class="space-y-2 border-t border-slate-800 bg-[#090d16] p-2.5"
            @submit.prevent="submit"
        >
            <p
                v-if="blockedReason"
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
                        :disabled="!!blockedReason || !prompt.trim()"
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
