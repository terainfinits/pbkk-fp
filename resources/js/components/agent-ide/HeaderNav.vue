<!-- Fitur: Halaman IDE dan navigasi
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ../../pages/AgentIdeApp.vue
connect with ../../app/Http/Controllers/SiteController.php, ./EditorPane.vue -->
<script setup lang="ts">
import { isLight, toggleTheme } from '@/composables/useTheme';
import { computed, inject } from 'vue';
import type { IdeApi } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

export interface HeaderProjectItem {
  id: string;
  name: string;
}

const props = withDefaults(
  defineProps<{
    projects?: HeaderProjectItem[];
    currentProjectId?: string;
  }>(),
  {
    projects: () => [],
    currentProjectId: '',
  },
);

const emit = defineEmits<{
  'open-settings': [];
  'change-project': [event: Event];
}>();

const { state, projectId } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
  projectId?: { value: string };
}>('ide')!;

const csrfToken =
  typeof document === 'undefined'
    ? ''
    : document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const kernelText = computed(() => {
  const k = state.kernels.value;
  const parts: string[] = [];
  if (k.python?.available) parts.push(`🐍 ${k.python.version}`);
  if (k.php?.available) parts.push(`🐘 ${k.php.version}`);
  if (k.node?.available) parts.push(`🟢 ${k.node.version}`);
  return parts.join(' | ') || 'PHP Engine Active';
});

const activeTab = computed(() =>
  state.openTabs.find((t) => t.path === state.activeTabPath.value),
);

const isHtmlActive = computed(() => {
  const ext = (activeTab.value?.extension || '').toLowerCase().replace(/^\./, '');
  return ext === 'html' || ext === 'htm';
});

const runActiveFile = () => {
  window.dispatchEvent(new CustomEvent('ide:run-active'));
};

const saveActiveFile = () => {
  window.dispatchEvent(new CustomEvent('ide:save-active'));
};

const resolvedProjectId = computed(() => {
  const candidate = props.currentProjectId || projectId?.value || '';
  if (/^\d+$/.test(candidate)) return candidate;
  if (typeof window !== 'undefined') {
    const queryId = new URLSearchParams(window.location.search).get('project');
    if (queryId && /^\d+$/.test(queryId)) return queryId;
  }
  return null;
});

const siteUrl = computed(() =>
  resolvedProjectId.value ? `/site/${resolvedProjectId.value}/` : null,
);
</script>

<template>
  <header class="h-12 bg-[#0c111e] border-b border-slate-800/80 px-3 flex items-center justify-between gap-2 shrink-0 z-30">
    <!-- Left: Brand, Project Navigation & Switcher -->
    <div class="flex items-center gap-2 min-w-0">
      <a href="/ide" class="flex items-center gap-2 group shrink-0">
        <div class="w-7 h-7 rounded-lg bg-indigo-600/90 flex items-center justify-center text-white shadow-sm group-hover:bg-indigo-500 transition">
          <i class="fa-solid fa-atom text-xs"></i>
        </div>
        <span class="hidden sm:inline font-semibold text-xs tracking-wide text-slate-100">MAGENTIC</span>
      </a>

      <div class="h-4 w-px bg-slate-800 shrink-0"></div>

      <a
        href="/projects"
        title="Kembali ke daftar proyek"
        class="flex items-center gap-1.5 text-xs px-2 py-1 rounded-md text-slate-400 hover:bg-slate-800/80 hover:text-slate-100 transition shrink-0"
      >
        <i class="fa-regular fa-folder text-[11px]"></i>
        <span class="hidden md:inline">Proyek</span>
      </a>

      <label
        v-if="props.projects.length > 0"
        class="flex items-center gap-1.5 text-xs bg-slate-900/80 border border-slate-800 px-2 py-1 rounded-md text-slate-300 min-w-0 max-w-[210px]"
        title="Ganti proyek aktif"
      >
        <span class="sr-only">Proyek aktif</span>
        <select
          :value="props.currentProjectId"
          aria-label="Proyek aktif"
          class="bg-transparent text-xs font-medium text-slate-200 outline-none truncate max-w-[180px] cursor-pointer"
          @change="emit('change-project', $event)"
        >
          <option
            v-for="p in props.projects"
            :key="p.id"
            :value="p.id"
            class="bg-[#0e1424] text-slate-100"
          >
            {{ p.name }}
          </option>
        </select>
      </label>

      <a
        href="/api-tokens"
        title="Kelola token Sanctum dan log Chat API"
        class="flex items-center gap-1.5 text-xs px-2 py-1 rounded-md text-slate-400 hover:bg-slate-800/80 hover:text-slate-100 transition shrink-0"
      >
        <i class="fa-solid fa-shield-halved text-[11px]"></i>
        <span class="hidden xl:inline">API Hub</span>
      </a>

      <a
        v-if="siteUrl"
        :href="siteUrl"
        target="_blank"
        rel="noopener"
        title="Buka situs proyek di tab baru"
        class="flex items-center gap-1.5 text-xs px-2 py-1 rounded-md text-slate-400 hover:bg-slate-800/80 hover:text-slate-100 transition shrink-0"
      >
        <i class="fa-solid fa-globe text-[11px]"></i>
        <span class="hidden lg:inline">Situs</span>
      </a>
    </div>

    <!-- Right: Subtle Panel Toggles & Clean Actions (Single Primary Accent) -->
    <div class="flex items-center gap-1.5 shrink-0">
      <div
        class="inline-flex items-center rounded-md border border-slate-800/90 bg-slate-900/70 p-0.5"
        role="group"
        aria-label="Toggle panel IDE"
      >
        <button
          type="button"
          :title="state.isExplorerOpen.value ? 'Sembunyikan Sidebar Kiri (Ctrl+B)' : 'Tampilkan Sidebar Kiri (Ctrl+B)'"
          :aria-pressed="state.isExplorerOpen.value"
          class="px-2 py-1 rounded text-[11px] flex items-center gap-1.5 transition"
          :class="
            state.isExplorerOpen.value
              ? 'bg-slate-800 text-slate-100'
              : 'text-slate-500 hover:text-slate-200'
          "
          @click="state.toggleExplorer()"
        >
          <i class="fa-solid fa-table-columns text-[10px]"></i>
          <span class="hidden xl:inline">Berkas</span>
          <span
            v-if="state.gitChangedCount.value > 0"
            class="px-1 min-w-[14px] text-center rounded-full bg-amber-500/20 text-amber-300 font-mono text-[9px] leading-3.5"
          >
            {{ state.gitChangedCount.value }}
          </span>
        </button>

        <button
          type="button"
          :title="state.isChatOpen.value ? 'Sembunyikan Panel Agen (Alt+A)' : 'Tampilkan Panel Agen (Alt+A)'"
          :aria-pressed="state.isChatOpen.value"
          class="px-2 py-1 rounded text-[11px] flex items-center gap-1.5 transition"
          :class="
            state.isChatOpen.value
              ? 'bg-slate-800 text-slate-100'
              : 'text-slate-500 hover:text-slate-200'
          "
          @click="state.toggleChat()"
        >
          <i class="fa-solid fa-wand-magic-sparkles text-[10px]"></i>
          <span class="hidden xl:inline">Agen</span>
        </button>
      </div>

      <div class="h-4 w-px bg-slate-800"></div>

      <!-- Single Primary Action -->
      <button
        type="button"
        :title="isHtmlActive ? 'Buka pratinjau HTML di tab baru (F5)' : 'Jalankan berkas aktif (F5)'"
        class="px-2.5 py-1 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-medium rounded-md flex items-center gap-1.5 transition"
        @click="runActiveFile"
      >
        <i :class="isHtmlActive ? 'fa-solid fa-arrow-up-right-from-square text-[10px]' : 'fa-solid fa-play text-[10px]'"></i>
        <span>{{ isHtmlActive ? 'Buka HTML' : 'Jalankan' }}</span>
      </button>

      <!-- Calm Ghost Secondary Actions -->
      <button
        type="button"
        title="Simpan berkas aktif (Ctrl+S)"
        class="px-2 py-1 text-slate-400 hover:text-slate-100 hover:bg-slate-800/80 text-xs rounded-md flex items-center gap-1.5 transition"
        @click="saveActiveFile"
      >
        <i class="fa-regular fa-floppy-disk text-[11px]"></i>
        <span class="hidden sm:inline">Simpan</span>
      </button>

      <button
        type="button"
        title="Atur Kunci API provider AI"
        class="px-2 py-1 text-slate-400 hover:text-slate-100 hover:bg-slate-800/80 text-xs rounded-md flex items-center gap-1.5 transition"
        @click="emit('open-settings')"
      >
        <i class="fa-solid fa-key text-[11px]"></i>
        <span class="hidden md:inline">Kunci API</span>
      </button>

      <button
        type="button"
        :title="isLight ? 'Pakai mode gelap' : 'Pakai mode terang'"
        :aria-label="isLight ? 'Pakai mode gelap' : 'Pakai mode terang'"
        class="px-2 py-1 text-slate-400 hover:text-slate-100 hover:bg-slate-800/80 text-xs rounded-md transition"
        @click="toggleTheme"
      >
        <i :class="isLight ? 'fa-solid fa-moon' : 'fa-solid fa-sun'"></i>
      </button>

      <form action="/logout" method="POST">
        <input type="hidden" name="_token" :value="csrfToken" />
        <button
          type="submit"
          title="Keluar dari akun"
          class="px-2 py-1 text-slate-500 hover:text-slate-200 hover:bg-slate-800/80 text-xs rounded-md flex items-center gap-1.5 transition"
        >
          <i class="fa-solid fa-right-from-bracket text-[11px]"></i>
          <span class="hidden lg:inline">Keluar</span>
        </button>
      </form>
    </div>
  </header>
</template>
