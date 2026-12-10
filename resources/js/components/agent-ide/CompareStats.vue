<!-- Fitur: Mode bandingkan model
connect with ./ComparePanel.vue, ../../composables/useIdeApi.ts, ../../lib/compare.ts, ../../lib/aiProviders.ts -->
<script setup lang="ts">
import { inject, onMounted, ref, watch } from 'vue';
import type { CompareStats, IdeApi } from '@/composables/useIdeApi';
import { providers } from '@/lib/aiProviders';
import { formatCost, formatLatency, scoreTone } from '@/lib/compare';

const props = defineProps<{ refreshKey: number }>();

const ide = inject<{ api: IdeApi }>('ide')!;
const stats = ref<CompareStats | null>(null);
const error = ref('');

async function load() {
    error.value = '';
    try {
        const res = await ide.api.compareStats();
        if (res.success && res.totals && res.models)
            stats.value = { totals: res.totals, models: res.models };
        else error.value = res.error || 'Statistik gagal dimuat.';
    } catch {
        error.value = 'Tidak dapat menghubungi server IDE.';
    }
}

function providerLabel(id: string) {
    return providers.find((p) => p.id === id)?.label ?? id;
}

onMounted(load);
watch(() => props.refreshKey, load);
</script>

<template>
    <div class="space-y-3">
        <p v-if="error" role="alert" class="text-[11px] text-rose-300">
            {{ error }}
        </p>
        <p v-else-if="!stats" class="text-[11px] text-slate-500">
            Memuat statistik…
        </p>
        <template v-else>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <div
                    class="rounded-lg border border-slate-800 bg-[#0d1322] px-2.5 py-2"
                >
                    <p class="text-[10px] text-slate-500">Perbandingan</p>
                    <p class="font-mono text-sm text-slate-200">
                        {{ stats.totals.comparisons }}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-slate-800 bg-[#0d1322] px-2.5 py-2"
                >
                    <p class="text-[10px] text-slate-500">Dinilai AI</p>
                    <p class="font-mono text-sm text-slate-200">
                        {{ stats.totals.judged }}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-slate-800 bg-[#0d1322] px-2.5 py-2"
                >
                    <p class="text-[10px] text-slate-500">Kamu ikut memilih</p>
                    <p class="font-mono text-sm text-slate-200">
                        {{ stats.totals.voted }}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-slate-800 bg-[#0d1322] px-2.5 py-2"
                    title="Dari perbandingan yang sudah dinilai AI dan kamu pilih: seberapa sering pemenang versi penilai sama dengan pilihanmu."
                >
                    <p class="text-[10px] text-slate-500">
                        Penilai setuju denganmu
                    </p>
                    <p class="font-mono text-sm text-slate-200">
                        {{
                            stats.totals.agreementRate === null
                                ? '—'
                                : `${stats.totals.agreementRate}%`
                        }}
                        <span
                            v-if="stats.totals.voted"
                            class="text-[10px] text-slate-500"
                            >({{ stats.totals.agreed }}/{{
                                stats.totals.voted
                            }})</span
                        >
                    </p>
                </div>
            </div>
            <p
                v-if="stats.totals.agreementRate === null"
                class="text-[10px] leading-snug text-slate-500"
            >
                Tandai jawaban terbaik menurutmu dengan tombol "Pilih terbaik"
                di kartu jawaban. Dari situ terlihat seberapa sering penilai AI
                memilih jawaban yang sama denganmu.
            </p>

            <p
                v-if="!stats.models.length"
                class="py-4 text-center text-[11px] text-slate-500"
            >
                Belum ada data model.
            </p>
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[34rem] text-left text-[11px]">
                    <thead class="text-[10px] text-slate-500">
                        <tr class="border-b border-slate-800">
                            <th class="py-1.5 pr-2 font-medium">Model</th>
                            <th
                                class="py-1.5 pr-2 font-medium"
                                title="Rata-rata skor kualitas dari jawaban yang dinilai"
                            >
                                Rata-rata skor
                            </th>
                            <th class="py-1.5 pr-2 font-medium">Menang (AI)</th>
                            <th class="py-1.5 pr-2 font-medium">Pilihanmu</th>
                            <th class="py-1.5 pr-2 font-medium">Berhasil</th>
                            <th class="py-1.5 pr-2 font-medium">
                                Rata-rata waktu
                            </th>
                            <th class="py-1.5 font-medium">Biaya</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="m in stats.models"
                            :key="m.key"
                            class="border-b border-slate-800/60"
                        >
                            <td class="py-1.5 pr-2">
                                <p class="font-mono text-indigo-200">
                                    {{ m.model }}
                                </p>
                                <p class="text-[10px] text-slate-500">
                                    {{ providerLabel(m.provider) }}
                                </p>
                            </td>
                            <td class="py-1.5 pr-2">
                                <span
                                    v-if="m.avgScore !== null"
                                    class="rounded border px-1 font-mono"
                                    :class="scoreTone(m.avgScore)"
                                    >{{ m.avgScore }}</span
                                >
                                <span v-else class="text-slate-500">—</span>
                                <span
                                    v-if="m.scored"
                                    class="ml-1 text-[10px] text-slate-500"
                                    >({{ m.scored }}×)</span
                                >
                            </td>
                            <td class="py-1.5 pr-2 font-mono text-slate-300">
                                {{ m.judgeWins }}
                            </td>
                            <td class="py-1.5 pr-2 font-mono text-slate-300">
                                {{ m.userPicks }}
                            </td>
                            <td class="py-1.5 pr-2 font-mono text-slate-300">
                                {{ m.answered }}/{{ m.runs }}
                            </td>
                            <td class="py-1.5 pr-2 font-mono text-slate-300">
                                {{ formatLatency(m.avgLatencyMs) }}
                            </td>
                            <td class="py-1.5 font-mono text-slate-400">
                                {{ formatCost(m.totalCostUsd) || '—' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>
</template>
