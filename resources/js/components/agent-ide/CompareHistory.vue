<!-- Fitur: Mode bandingkan model
connect with ./ComparePanel.vue, ../../composables/useIdeApi.ts, ../../lib/compare.ts -->
<script setup lang="ts">
import { inject, onMounted, ref, watch } from 'vue';
import type { CompareHistoryItem, IdeApi } from '@/composables/useIdeApi';
import { formatDate, scoreTone } from '@/lib/compare';

const props = defineProps<{ refreshKey: number; activeId: number | null }>();
const emit = defineEmits<{ open: [id: number]; deleted: [id: number] }>();

const ide = inject<{ api: IdeApi }>('ide')!;
const items = ref<CompareHistoryItem[]>([]);
const loading = ref(false);
const error = ref('');

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await ide.api.compareHistory();
        if (res.success) items.value = res.comparisons ?? [];
        else error.value = res.error || 'Riwayat gagal dimuat.';
    } catch {
        error.value = 'Tidak dapat menghubungi server IDE.';
    } finally {
        loading.value = false;
    }
}

async function remove(item: CompareHistoryItem) {
    if (!window.confirm('Hapus perbandingan ini dari riwayat?')) return;
    const res = await ide.api.compareDelete(item.id).catch(() => null);
    if (res?.success) {
        items.value = items.value.filter((i) => i.id !== item.id);
        emit('deleted', item.id);
    } else {
        error.value = 'Perbandingan gagal dihapus.';
    }
}

onMounted(load);
watch(() => props.refreshKey, load);
</script>

<template>
    <div class="space-y-2">
        <p v-if="loading && !items.length" class="text-[11px] text-slate-500">
            Memuat riwayat…
        </p>
        <p v-if="error" role="alert" class="text-[11px] text-rose-300">
            {{ error }}
        </p>
        <p
            v-if="!loading && !error && !items.length"
            class="py-6 text-center text-[11px] text-slate-500"
        >
            Belum ada perbandingan yang tersimpan.
        </p>
        <ul class="space-y-1.5">
            <li
                v-for="item in items"
                :key="item.id"
                class="group flex items-start gap-2 rounded-lg border bg-[#0d1322] px-2.5 py-2 transition hover:border-slate-600"
                :class="
                    item.id === activeId
                        ? 'border-indigo-500/50'
                        : 'border-slate-800'
                "
            >
                <button
                    type="button"
                    class="min-w-0 flex-1 text-left"
                    @click="emit('open', item.id)"
                >
                    <p
                        class="line-clamp-2 text-[11.5px] leading-snug text-slate-200"
                    >
                        {{ item.prompt }}
                    </p>
                    <p
                        class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] text-slate-500"
                    >
                        <span>{{ formatDate(item.createdAt) }}</span>
                        <span
                            >{{ item.answered }}/{{
                                item.models.length
                            }}
                            menjawab</span
                        >
                        <span
                            v-if="item.best"
                            class="flex items-center gap-1 text-amber-200/90"
                        >
                            <i
                                class="fa-solid fa-crown text-[8px]"
                                aria-hidden="true"
                            ></i>
                            <span class="font-mono">{{ item.best.model }}</span>
                            <span
                                v-if="item.best.score !== null"
                                class="rounded border px-1 font-mono"
                                :class="scoreTone(item.best.score)"
                                >{{ item.best.score }}</span
                            >
                        </span>
                        <span
                            v-if="item.agrees !== null"
                            :class="
                                item.agrees
                                    ? 'text-emerald-300'
                                    : 'text-sky-300'
                            "
                        >
                            <i
                                class="fa-solid fa-thumbs-up mr-0.5 text-[8px]"
                                aria-hidden="true"
                            ></i>
                            {{
                                item.agrees
                                    ? 'penilai setuju denganmu'
                                    : 'pilihanmu berbeda'
                            }}
                        </span>
                    </p>
                </button>
                <button
                    type="button"
                    class="shrink-0 rounded p-1 text-slate-500 opacity-60 transition group-hover:opacity-100 hover:bg-slate-800 hover:text-rose-300"
                    title="Hapus dari riwayat"
                    aria-label="Hapus perbandingan dari riwayat"
                    @click="remove(item)"
                >
                    <i class="fa-solid fa-trash text-[10px]"></i>
                </button>
            </li>
        </ul>
    </div>
</template>
