<!-- Fitur: Mode bandingkan model
connect with ./ComparePanel.vue, ../../lib/compare.ts -->
<script setup lang="ts">
import DOMPurify from 'dompurify';
import { marked } from 'marked';
import { computed, ref } from 'vue';
import {
    CRITERION_LABELS,
    formatCost,
    formatLatency,
    formatTokens,
    scoreTone,
    type CompareResult,
} from '@/lib/compare';

const props = defineProps<{
    result: CompareResult;
    best?: boolean;
    picked?: boolean;
    canVote?: boolean;
}>();
const emit = defineEmits<{ vote: []; useModel: [] }>();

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

const criteria = computed(() =>
    Object.entries(props.result.criteria ?? {}).map(([id, c]) => ({
        id,
        label: CRITERION_LABELS[id] ?? id,
        ...c,
    })),
);

const checkTone: Record<string, string> = {
    pass: 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300',
    fail: 'border-rose-500/40 bg-rose-500/10 text-rose-300',
    skipped: 'border-slate-600 bg-slate-800/60 text-slate-400',
};
const checkIcon: Record<string, string> = {
    pass: 'fa-check',
    fail: 'fa-xmark',
    skipped: 'fa-minus',
};

const copied = ref(false);
async function copyAnswer() {
    try {
        await navigator.clipboard.writeText(props.result.text ?? '');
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
                : best
                  ? 'border-amber-400/50 shadow-[0_0_0_1px_rgba(251,191,36,0.15)]'
                  : 'border-slate-800'
        "
        :aria-busy="result.status === 'running' || result.checking"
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
                v-if="
                    result.status === 'running' || result.status === 'pending'
                "
                class="flex shrink-0 items-center gap-1 rounded-full border border-indigo-500/30 bg-indigo-500/10 px-2 py-0.5 text-[10px] text-indigo-300"
            >
                <i
                    v-if="result.status === 'running'"
                    class="fa-solid fa-circle-notch fa-spin text-[9px]"
                    aria-hidden="true"
                ></i>
                {{
                    result.status === 'running'
                        ? 'Menjawab…'
                        : 'Belum dijalankan'
                }}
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
            <span
                v-else-if="picked"
                class="flex shrink-0 items-center gap-1 rounded-full border border-sky-400/40 bg-sky-400/10 px-2 py-0.5 text-[10px] text-sky-200"
            >
                <i
                    class="fa-solid fa-thumbs-up text-[9px]"
                    aria-hidden="true"
                ></i>
                Pilihanmu
            </span>
        </header>

        <div
            v-if="result.score !== null"
            class="flex flex-wrap items-center gap-1.5 border-b border-slate-800/70 px-3 py-1.5"
        >
            <span
                class="rounded-md border px-1.5 py-0.5 font-mono text-[12px] leading-none font-semibold"
                :class="scoreTone(result.score)"
                :title="
                    result.checksScore !== null
                        ? `Skor kualitas ${result.score}/100 = 60% penilai AI (${result.judgeScore}) + 40% cek kode (${result.checksScore})`
                        : `Skor kualitas dari penilai AI: ${result.score} dari 100`
                "
                >{{ result.score
                }}<span class="text-[9px] font-normal opacity-70"
                    >/100</span
                ></span
            >
            <span class="text-[10px] text-slate-500"
                >Skor kualitas · #{{ result.rank }}</span
            >
            <span
                v-if="best"
                class="flex items-center gap-1 rounded-full border border-amber-400/40 bg-amber-400/10 px-1.5 py-0.5 text-[10px] font-medium text-amber-200"
            >
                <i class="fa-solid fa-crown text-[8px]" aria-hidden="true"></i>
                Terbaik di antara yang diuji
            </span>
            <span
                v-if="result.lowConfidence"
                class="flex items-center gap-1 rounded-full border border-slate-600 bg-slate-800/60 px-1.5 py-0.5 text-[10px] text-slate-300"
                title="Dua putaran penilaian (urutan dibalik), atau dua penilai, berbeda lebih dari 15 poin untuk jawaban ini."
            >
                <i
                    class="fa-solid fa-circle-question text-[8px]"
                    aria-hidden="true"
                ></i>
                Keyakinan rendah
            </span>
        </div>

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
            <div
                v-if="result.costUsd !== null"
                class="flex items-center gap-1"
                title="Perkiraan biaya dari tabel harga di config/chat_ai.php"
            >
                <dt><span class="sr-only">Perkiraan biaya</span></dt>
                <dd>{{ formatCost(result.costUsd) }}</dd>
            </div>
        </dl>

        <div
            v-if="result.checking || (result.checks && result.checks.length)"
            class="flex flex-wrap items-center gap-1 border-b border-slate-800/70 px-3 py-1.5"
        >
            <span
                v-if="result.checking"
                class="flex items-center gap-1 text-[10px] text-indigo-300"
            >
                <i
                    class="fa-solid fa-circle-notch fa-spin text-[9px]"
                    aria-hidden="true"
                ></i>
                Memeriksa kode (lint + sandbox)…
            </span>
            <template v-else>
                <span
                    v-for="check in result.checks ?? []"
                    :key="check.id"
                    class="flex max-w-full items-center gap-1 rounded-full border px-1.5 py-0.5 text-[10px]"
                    :class="checkTone[check.status]"
                    :title="`${check.label}: ${check.detail}`"
                >
                    <i
                        class="fa-solid text-[8px]"
                        :class="checkIcon[check.status]"
                        aria-hidden="true"
                    ></i>
                    <span class="truncate">{{ check.label }}</span>
                </span>
            </template>
        </div>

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

        <details
            v-if="
                result.score !== null || (result.checks && result.checks.length)
            "
            class="group border-t border-slate-800/70 px-3 py-1.5 text-[11px]"
        >
            <summary
                class="flex cursor-pointer list-none items-center gap-1 text-[10px] text-slate-400 hover:text-slate-200"
            >
                <i
                    class="fa-solid fa-chevron-right text-[8px] transition group-open:rotate-90"
                    aria-hidden="true"
                ></i>
                Rincian skor
            </summary>
            <p
                v-if="result.checksScore !== null && result.judgeScore !== null"
                class="mt-1.5 font-mono text-[10px] text-slate-400"
            >
                60% penilai AI ({{ result.judgeScore }}) + 40% cek kode ({{
                    result.checksScore
                }}) = {{ result.score }}
            </p>
            <p
                v-if="result.summary"
                class="mt-1.5 leading-snug text-slate-300 select-text"
            >
                {{ result.summary }}
            </p>
            <ul v-if="criteria.length" class="mt-1.5 space-y-1.5">
                <li v-for="c in criteria" :key="c.id">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-slate-300"
                            >{{ c.label }}
                            <span class="text-slate-500"
                                >· bobot {{ c.weight }}%</span
                            ></span
                        >
                        <span class="font-mono text-[10px] text-slate-300"
                            >{{ c.score }}/10</span
                        >
                    </div>
                    <div
                        class="mt-0.5 h-1 overflow-hidden rounded bg-slate-800"
                        aria-hidden="true"
                    >
                        <div
                            class="h-full rounded bg-indigo-400/70"
                            :style="{ width: `${c.score * 10}%` }"
                        ></div>
                    </div>
                    <p
                        v-if="c.evidence"
                        class="mt-0.5 leading-snug break-words text-slate-500 select-text"
                    >
                        {{ c.evidence }}
                    </p>
                </li>
            </ul>
            <ul
                v-if="result.checks && result.checks.length"
                class="mt-2 space-y-1"
            >
                <li
                    v-for="check in result.checks"
                    :key="check.id"
                    class="leading-snug"
                >
                    <span class="text-slate-300">{{ check.label }}:</span>
                    <span
                        :class="
                            check.status === 'fail'
                                ? 'text-rose-300'
                                : check.status === 'pass'
                                  ? 'text-emerald-300'
                                  : 'text-slate-500'
                        "
                    >
                        {{ check.detail }}</span
                    >
                </li>
            </ul>
        </details>

        <footer
            v-if="result.status === 'done'"
            class="mt-auto flex flex-wrap items-center justify-end gap-1 border-t border-slate-800/70 px-2 py-1"
        >
            <button
                v-if="canVote"
                type="button"
                class="flex items-center gap-1 rounded px-2 py-0.5 text-[10px] transition hover:bg-slate-800"
                :class="
                    picked
                        ? 'text-sky-300'
                        : 'text-slate-400 hover:text-slate-200'
                "
                :aria-pressed="picked"
                :title="
                    picked
                        ? 'Batalkan pilihan'
                        : 'Tandai sebagai jawaban terbaik menurutmu. Dipakai untuk mengukur seberapa sering penilai AI setuju denganmu.'
                "
                @click="emit('vote')"
            >
                <i
                    class="fa-solid fa-thumbs-up text-[9px]"
                    aria-hidden="true"
                ></i>
                {{ picked ? 'Dipilih' : 'Pilih terbaik' }}
            </button>
            <button
                type="button"
                class="flex items-center gap-1 rounded px-2 py-0.5 text-[10px] text-slate-400 transition hover:bg-slate-800 hover:text-slate-200"
                title="Kembali ke mode Normal dengan model ini"
                @click="emit('useModel')"
            >
                <i
                    class="fa-solid fa-arrow-right-to-bracket text-[9px]"
                    aria-hidden="true"
                ></i>
                Pakai di Normal
            </button>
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
