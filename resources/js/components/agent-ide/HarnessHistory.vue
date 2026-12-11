<!-- Fitur: Harness tugas coding
connect with ./HarnessPanel.vue, ../../../../app/Http/Controllers/HarnessController.php -->
<script setup lang="ts">
import { nextTick, ref } from 'vue';

type Item = {
    id: number;
    title: string | null;
    task: string;
    status: string;
};

defineProps<{
    items: Item[];
    currentId?: number;
    hasMore: boolean;
    statusLabels: Record<string, string>;
    statusDotClass: (status: string) => string;
}>();
const emit = defineEmits<{
    select: [id: number];
    rename: [id: number, title: string];
    remove: [id: number];
    more: [];
}>();

// Hanya satu baris yang bisa diedit atau dikonfirmasi hapus pada satu waktu.
const editing = ref<number>();
const deleting = ref<number>();
const draft = ref('');
const input = ref<HTMLInputElement[]>([]);

// Selama masih diproses worker, tugas harus dibatalkan dulu.
const busyStatuses = ['queued', 'running', 'cancelling', 'deciding'];

async function startRename(item: Item) {
    deleting.value = undefined;
    editing.value = item.id;
    draft.value = item.title ?? item.task.slice(0, 120);
    await nextTick();
    input.value[0]?.select();
}

function saveRename(item: Item) {
    const title = draft.value.trim();
    editing.value = undefined;
    // Nama kosong mengembalikan judul ke teks tugas asli.
    if (title !== (item.title ?? item.task.slice(0, 120))) {
        emit('rename', item.id, title);
    }
}

function askDelete(id: number) {
    editing.value = undefined;
    deleting.value = id;
}

function confirmDelete(id: number) {
    deleting.value = undefined;
    emit('remove', id);
}
</script>

<template>
    <details class="task-detail group">
        <summary
            class="flex items-center justify-between text-[11px] font-medium text-slate-300"
        >
            <span class="flex items-center gap-1.5">
                <i
                    class="fa-solid fa-clock-rotate-left text-[10px] text-slate-400"
                ></i>
                <span>Riwayat Tugas</span>
                <span
                    class="py-0.2 rounded bg-slate-800 px-1.5 font-mono text-[10px] text-slate-400"
                    >{{ items.length }}</span
                >
            </span>
            <i
                class="fa-solid fa-chevron-down text-[9px] text-slate-500 transition-transform group-open:rotate-180"
            ></i>
        </summary>
        <div class="mt-2 max-h-44 space-y-1 overflow-y-auto pr-0.5">
            <div
                v-for="item in items"
                :key="item.id"
                class="rounded-md border text-[11px]"
                :class="
                    currentId === item.id
                        ? 'border-indigo-500/30 bg-indigo-500/15 text-indigo-200'
                        : 'border-transparent text-slate-300'
                "
            >
                <!-- Mode ganti nama -->
                <div
                    v-if="editing === item.id"
                    class="flex items-center gap-1 px-1 py-1"
                >
                    <input
                        ref="input"
                        v-model="draft"
                        type="text"
                        maxlength="120"
                        aria-label="Nama tugas"
                        class="min-w-0 flex-1 rounded border border-slate-700 bg-slate-950 px-2 py-1 text-slate-100 outline-none focus:border-indigo-500"
                        @keydown.enter.prevent="saveRename(item)"
                        @keydown.esc.stop.prevent="editing = undefined"
                    />
                    <button
                        type="button"
                        class="rounded px-2 py-1 font-semibold text-indigo-300 hover:bg-slate-800"
                        @click="saveRename(item)"
                    >
                        Simpan
                    </button>
                    <button
                        type="button"
                        class="rounded px-2 py-1 text-slate-400 hover:bg-slate-800"
                        @click="editing = undefined"
                    >
                        Batal
                    </button>
                </div>

                <!-- Konfirmasi hapus -->
                <div
                    v-else-if="deleting === item.id"
                    role="alertdialog"
                    aria-label="Hapus tugas"
                    class="space-y-1.5 rounded-md bg-rose-950/30 px-2 py-1.5"
                >
                    <p class="text-rose-200">
                        Hapus “{{ item.title ?? item.task.slice(0, 60) }}”?
                        Riwayat chat dan perubahan yang belum diterapkan akan
                        hilang permanen.
                    </p>
                    <div class="flex justify-end gap-1.5">
                        <button
                            type="button"
                            class="rounded border border-slate-700 bg-slate-800 px-2 py-0.5 text-slate-300 hover:bg-slate-700"
                            @click="deleting = undefined"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            class="rounded bg-rose-600 px-2 py-0.5 font-semibold text-white hover:bg-rose-500"
                            @click="confirmDelete(item.id)"
                        >
                            Hapus
                        </button>
                    </div>
                </div>

                <!-- Baris normal -->
                <div v-else class="flex items-center gap-0.5 pr-1">
                    <button
                        type="button"
                        class="flex min-w-0 flex-1 items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left transition hover:bg-slate-800/90"
                        @click="emit('select', item.id)"
                    >
                        <span class="min-w-0 flex-1 truncate">{{
                            item.title ?? item.task
                        }}</span>
                        <span
                            class="flex shrink-0 items-center gap-1.5 text-[10px] text-slate-400"
                        >
                            <span
                                class="h-1.5 w-1.5 rounded-full"
                                :class="statusDotClass(item.status)"
                            ></span>
                            <span>{{
                                statusLabels[item.status] ?? item.status
                            }}</span>
                        </span>
                    </button>
                    <button
                        type="button"
                        class="shrink-0 rounded p-1 text-slate-500 hover:bg-slate-800 hover:text-indigo-300"
                        title="Ganti nama"
                        aria-label="Ganti nama tugas"
                        @click="startRename(item)"
                    >
                        <i class="fa-solid fa-pen text-[10px]"></i>
                    </button>
                    <button
                        type="button"
                        class="shrink-0 rounded p-1 text-slate-500 hover:bg-slate-800 hover:text-rose-300 disabled:cursor-not-allowed disabled:opacity-30"
                        :disabled="busyStatuses.includes(item.status)"
                        :title="
                            busyStatuses.includes(item.status)
                                ? 'Batalkan tugas sebelum menghapus'
                                : 'Hapus'
                        "
                        aria-label="Hapus tugas"
                        @click="askDelete(item.id)"
                    >
                        <i class="fa-solid fa-trash-can text-[10px]"></i>
                    </button>
                </div>
            </div>
            <button
                v-if="hasMore"
                type="button"
                class="mt-1 w-full rounded-md border border-slate-800 py-1 text-center text-[11px] text-indigo-400 transition hover:bg-slate-800/60 hover:text-indigo-300"
                @click="emit('more')"
            >
                Muat lebih banyak
            </button>
        </div>
    </details>
</template>
