<!-- Fitur: Mode bandingkan model
connect with ./ComparePanel.vue, ../../lib/compare.ts -->
<script setup lang="ts">
import DOMPurify from 'dompurify';
import { marked } from 'marked';
import { computed, ref } from 'vue';
import { formatLatency, formatTokens, type CompareResult } from '@/lib/compare';

const props = defineProps<{ result: CompareResult }>();

// Model output is untrusted: render markdown, then sanitize before v-html.
const html = computed(() =>
    props.result.text
        ? DOMPurify.sanitize(
              marked.parse(props.result.text, {
                  async: false,
                  gfm: true,
              }) as string,
          )
        : '',
);

const copied = ref(false);
async function copyAnswer() {
    try {
        await navigator.clipboard.writeText(props.result.text);
        copied.value = true;
        setTimeout(() => (copied.value = false), 1500);
    } catch {
        // clipboard blocked; the text is still selectable
    }
}

// Links in an answer open in a new tab instead of navigating away from the IDE.
function openLinksInNewTab(event: MouseEvent) {
    const link = (event.target as HTMLElement).closest('a');
    if (!link?.href) return;
    event.preventDefault();
    window.open(link.href, '_blank', 'noopener,noreferrer');
}
</script>

<template>
    <article
        class="flex min-w-0 flex-col rounded-xl border bg-[#0d1322]"
        :class="
            result.status === 'error'
                ? 'border-rose-500/30'
                : 'border-slate-800'
        "
        :aria-busy="result.status === 'running'"
    >
        <header
            class="flex items-start justify-between gap-2 border-b border-slate-800 px-3 py-2"
        >
            <div class="min-w-0">
                <p class="truncate text-[11px] font-semibold text-slate-200">
                    {{ result.providerLabel }}
                </p>
                <p
                    class="truncate font-mono text-[10px] text-indigo-300"
                    :title="result.model"
                >
                    {{ result.model }}
                </p>
            </div>
            <span
                v-if="result.status === 'running'"
                class="flex shrink-0 items-center gap-1 rounded-full border border-indigo-500/30 bg-indigo-500/10 px-2 py-0.5 text-[10px] text-indigo-300"
            >
                <i
                    class="fa-solid fa-circle-notch fa-spin text-[9px]"
                    aria-hidden="true"
                ></i>
                Menjawab…
            </span>
            <span
                v-else-if="result.status === 'error'"
                class="flex shrink-0 items-center gap-1 rounded-full border border-rose-500/30 bg-rose-500/10 px-2 py-0.5 text-[10px] text-rose-300"
            >
                <i
                    class="fa-solid fa-triangle-exclamation text-[9px]"
                    aria-hidden="true"
                ></i>
                Gagal
            </span>
        </header>

        <dl
            class="flex flex-wrap gap-x-3 gap-y-0.5 border-b border-slate-800/70 px-3 py-1.5 font-mono text-[10px] text-slate-400"
        >
            <div
                class="flex items-center gap-1"
                title="Waktu sampai jawaban lengkap diterima"
            >
                <dt>
                    <i
                        class="fa-solid fa-clock text-[9px]"
                        aria-hidden="true"
                    ></i
                    ><span class="sr-only">Waktu respons</span>
                </dt>
                <dd>{{ formatLatency(result.latencyMs) }}</dd>
            </div>
            <div
                class="flex items-center gap-1"
                title="Token yang dilaporkan provider"
            >
                <dt>
                    <i
                        class="fa-solid fa-coins text-[9px]"
                        aria-hidden="true"
                    ></i
                    ><span class="sr-only">Token</span>
                </dt>
                <dd>{{ formatTokens(result.usage) }}</dd>
            </div>
        </dl>

        <div class="max-h-[28rem] min-h-24 overflow-auto px-3 py-2.5">
            <div
                v-if="result.status === 'running'"
                class="space-y-2"
                aria-hidden="true"
            >
                <div
                    class="h-2.5 w-11/12 animate-pulse rounded bg-slate-800"
                ></div>
                <div
                    class="h-2.5 w-4/5 animate-pulse rounded bg-slate-800"
                ></div>
                <div
                    class="h-2.5 w-2/3 animate-pulse rounded bg-slate-800"
                ></div>
            </div>
            <p
                v-else-if="result.status === 'error'"
                class="text-[11.5px] leading-snug break-words text-rose-200"
            >
                {{ result.error }}
            </p>
            <div
                v-else
                class="markdown-body text-[12.5px] leading-relaxed text-slate-200 select-text"
                @click="openLinksInNewTab"
                v-html="html"
            ></div>
        </div>

        <footer
            v-if="result.status === 'done'"
            class="mt-auto flex justify-end border-t border-slate-800/70 px-2 py-1"
        >
            <button
                type="button"
                class="flex items-center gap-1 rounded px-2 py-0.5 text-[10px] text-slate-400 transition hover:bg-slate-800 hover:text-slate-200"
                @click="copyAnswer"
            >
                <i
                    :class="
                        copied
                            ? 'fa-solid fa-check text-emerald-400'
                            : 'fa-solid fa-copy'
                    "
                    class="text-[9px]"
                    aria-hidden="true"
                ></i>
                {{ copied ? 'Tersalin' : 'Salin' }}
            </button>
        </footer>
    </article>
</template>
