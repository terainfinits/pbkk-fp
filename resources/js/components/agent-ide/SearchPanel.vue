<!-- Fitur: Pencarian teks di seluruh proyek (Find in Files / Ctrl+Shift+F)
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ./SidebarExplorer.vue, ./EditorPane.vue -->
<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import type { IdeApi, SearchMatch } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

const { api } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
}>('ide')!;

const query = ref('');
const caseSensitive = ref(false);
const useRegex = ref(false);
const searching = ref(false);
const error = ref('');
const matches = ref<SearchMatch[]>([]);
const filesSearched = ref(0);
const truncated = ref(false);
const hasSearched = ref(false);
const inputRef = ref<HTMLInputElement | null>(null);

const groupedMatches = computed(() => {
  const map = new Map<string, SearchMatch[]>();
  for (const m of matches.value) {
    const list = map.get(m.path);
    if (list) list.push(m);
    else map.set(m.path, [m]);
  }
  return Array.from(map.entries()).map(([path, items]) => ({ path, items }));
});

async function runSearch() {
  const q = query.value.trim();
  error.value = '';
  if (!q) {
    matches.value = [];
    hasSearched.value = false;
    return;
  }
  searching.value = true;
  hasSearched.value = true;
  try {
    const res = await api.searchFiles(q, {
      caseSensitive: caseSensitive.value,
      regex: useRegex.value,
    });
    if (!res.success) {
      error.value = res.error || 'Pencarian gagal.';
      matches.value = [];
      return;
    }
    matches.value = res.matches || [];
    filesSearched.value = res.filesSearched || 0;
    truncated.value = !!res.truncated;
  } catch (e: any) {
    error.value = e?.message || 'Pencarian gagal.';
    matches.value = [];
  } finally {
    searching.value = false;
  }
}

function openMatch(m: SearchMatch) {
  window.dispatchEvent(
    new CustomEvent('ide:reveal-line', {
      detail: { path: m.path, line: m.line, column: m.column },
    }),
  );
}

function handleFocusEvent() {
  nextTick(() => {
    inputRef.value?.focus();
    inputRef.value?.select();
  });
}

onMounted(() => {
  window.addEventListener('ide:focus-search', handleFocusEvent);
});

onBeforeUnmount(() => {
  window.removeEventListener('ide:focus-search', handleFocusEvent);
});
</script>

<template>
  <div class="flex flex-1 flex-col overflow-hidden">
    <form class="p-2.5 border-b border-slate-800/80 bg-[#0c111e] space-y-2" @submit.prevent="runSearch">
      <div class="flex items-center gap-1">
        <input
          ref="inputRef"
          v-model="query"
          type="search"
          placeholder="Cari di proyek… (Enter)"
          aria-label="Cari teks di seluruh proyek"
          class="min-w-0 flex-1 rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-100 outline-none focus:border-indigo-500 select-text"
        />
        <button
          type="submit"
          :disabled="searching || !query.trim()"
          title="Cari sekarang"
          class="shrink-0 rounded-md bg-indigo-600 px-2.5 py-1.5 text-xs text-white hover:bg-indigo-500 disabled:opacity-40 transition"
        >
          <i v-if="searching" class="fa-solid fa-circle-notch fa-spin text-[11px]"></i>
          <i v-else class="fa-solid fa-magnifying-glass text-[11px]"></i>
        </button>
      </div>

      <div class="flex items-center justify-between text-[10px]">
        <div class="flex items-center gap-1">
          <button
            type="button"
            title="Cocokkan huruf besar/kecil"
            class="px-1.5 py-0.5 rounded border font-mono transition"
            :class="
              caseSensitive
                ? 'border-indigo-500 bg-indigo-600/25 text-indigo-200'
                : 'border-slate-700 bg-slate-900 text-slate-400 hover:text-slate-200'
            "
            @click="caseSensitive = !caseSensitive"
          >
            Aa
          </button>
          <button
            type="button"
            title="Gunakan Regular Expression"
            class="px-1.5 py-0.5 rounded border font-mono transition"
            :class="
              useRegex
                ? 'border-indigo-500 bg-indigo-600/25 text-indigo-200'
                : 'border-slate-700 bg-slate-900 text-slate-400 hover:text-slate-200'
            "
            @click="useRegex = !useRegex"
          >
            .*
          </button>
        </div>
        <span v-if="hasSearched && !searching && !error" class="text-slate-500 font-mono">
          {{ matches.length }} hasil{{ truncated ? '+' : '' }} · {{ filesSearched }} file
        </span>
      </div>
    </form>

    <div class="flex-1 overflow-y-auto p-2 space-y-2 text-xs select-text">
      <p v-if="error" class="rounded border border-rose-500/30 bg-rose-950/40 p-2 text-[11px] text-rose-300">
        {{ error }}
      </p>

      <div v-else-if="!hasSearched" class="p-3 text-[11px] text-slate-500 leading-relaxed">
        Ketik kata kunci lalu tekan <strong>Enter</strong> untuk mencari di seluruh file proyek (<span class="font-mono">Ctrl+Shift+F</span>).
      </div>

      <div v-else-if="!searching && matches.length === 0" class="p-3 text-[11px] text-slate-500 italic">
        Tidak ditemukan hasil untuk "{{ query }}".
      </div>

      <div v-for="group in groupedMatches" :key="group.path" class="space-y-0.5">
        <div class="flex items-center justify-between px-1.5 py-1 text-[11px] font-medium text-indigo-300 truncate">
          <span class="truncate" :title="group.path">
            <i class="fa-regular fa-file-code mr-1.5 text-[10px] text-slate-500"></i>{{ group.path }}
          </span>
          <span class="ml-1 shrink-0 rounded-full bg-slate-800 px-1.5 text-[9px] font-mono text-slate-400">
            {{ group.items.length }}
          </span>
        </div>
        <button
          v-for="(item, idx) in group.items"
          :key="`${item.path}:${item.line}:${item.column}:${idx}`"
          type="button"
          class="w-full text-left rounded px-2 py-1 hover:bg-slate-800/80 transition flex items-start gap-2 font-mono text-[10px]"
          @click="openMatch(item)"
        >
          <span class="shrink-0 text-slate-500 w-7 text-right">{{ item.line }}</span>
          <span class="min-w-0 flex-1 truncate text-slate-300">{{ item.preview }}</span>
        </button>
      </div>
    </div>
  </div>
</template>
