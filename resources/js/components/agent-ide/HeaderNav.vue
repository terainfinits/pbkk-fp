<!-- Fitur: Halaman IDE dan navigasi
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ../../pages/AgentIdeApp.vue
connect with ../../app/Http/Controllers/SiteController.php, ./EditorPane.vue -->
<script setup lang="ts">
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
  <header class="h-13 bg-[#0e1424] border-b border-slate-800/80 px-3 flex items-center justify-between gap-2 shrink-0 z-30">
    <!-- Left: Brand, Project Navigation, Switcher & Site Link -->
    <div class="flex items-center gap-2.5 min-w-0">
      <a href="/ide" class="flex items-center gap-2 group shrink-0">
        <div class="w-8 h-8 rounded-lg bg-gradient-to-tr from-blue-600 via-indigo-600 to-purple-500 flex items-center justify-center text-white shadow-md shadow-indigo-500/20 group-hover:scale-105 transition">
          <i class="fa-solid fa-atom text-sm"></i>
        </div>
        <div class="hidden sm:block leading-tight">
          <div class="flex items-center gap-1.5">
            <span class="font-bold text-sm tracking-tight text-white">MAGENTIC</span>
            <span class="text-[10px] uppercase font-bold tracking-widest px-1.5 py-0.5 rounded bg-indigo-500/20 text-indigo-400 border border-indigo-500/30">IDE</span>
          </div>
        </div>
      </a>

      <div class="h-5 w-px bg-slate-800 shrink-0"></div>

      <a
        href="/projects"
        title="Kembali ke daftar proyek"
        class="flex items-center gap-1.5 text-xs bg-slate-900/90 border border-slate-800 px-2.5 py-1.5 rounded-md text-slate-300 hover:bg-slate-800 hover:text-white transition shrink-0"
      >
        <i class="fa-regular fa-folder text-sky-400"></i>
        <span class="hidden md:inline">Proyek</span>
      </a>

      <label
        v-if="props.projects.length > 0"
        class="flex items-center gap-1.5 text-xs bg-slate-900/90 border border-slate-700/80 px-2 py-1 rounded-md text-slate-300 min-w-0 max-w-[220px]"
        title="Ganti proyek aktif"
      >
        <i class="fa-regular fa-folder-open text-amber-400 shrink-0"></i>
        <span class="sr-only">Proyek aktif</span>
        <select
          :value="props.currentProjectId"
          aria-label="Proyek aktif"
          class="bg-transparent text-xs font-medium text-slate-100 outline-none truncate max-w-[175px] cursor-pointer"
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
        v-if="siteUrl"
        :href="siteUrl"
        target="_blank"
        rel="noopener"
        title="Buka situs proyek di tab baru"
        class="flex items-center gap-1.5 text-xs bg-slate-900/90 border border-slate-800 px-2.5 py-1.5 rounded-md text-slate-300 hover:bg-slate-800 hover:text-emerald-300 transition shrink-0"
      >
        <i class="fa-solid fa-globe text-emerald-400"></i>
        <span class="hidden lg:inline">Situs</span>
      </a>

      <div
        class="hidden 2xl:flex items-center gap-2 text-xs bg-slate-900/80 border border-slate-800 px-2.5 py-1 rounded-md text-slate-300 shrink-0"
        title="Runtime kernel tersedia"
      >
        <i class="fa-solid fa-microchip text-emerald-400 text-[11px]"></i>
        <span class="font-mono text-[11px] text-emerald-300">{{ kernelText }}</span>
      </div>
    </div>

    <!-- Right: Panel Toggles & Core Actions -->
    <div class="flex items-center gap-2 shrink-0">
      <!-- Panel Toggles (Explorer, Git, Coding Agent Chat) -->
      <div
        class="inline-flex items-center rounded-md border border-slate-800 bg-slate-900/90 p-0.5"
        role="group"
        aria-label="Toggle panel IDE"
      >
        <button
          type="button"
          :title="state.isExplorerOpen.value && state.sidebarTab.value === 'explorer' ? 'Sembunyikan Explorer (Ctrl+B)' : 'Tampilkan Explorer (Ctrl+B)'"
          :aria-pressed="state.isExplorerOpen.value && state.sidebarTab.value === 'explorer'"
          class="px-2 py-1 rounded text-xs flex items-center gap-1.5 transition"
          :class="
            state.isExplorerOpen.value && state.sidebarTab.value === 'explorer'
              ? 'bg-indigo-600/25 text-indigo-300 border border-indigo-500/40'
              : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/80 border border-transparent'
          "
          @click="state.openSidebarTab('explorer')"
        >
          <i class="fa-solid fa-folder-tree text-[11px]"></i>
          <span class="hidden xl:inline">Explorer</span>
        </button>

        <button
          type="button"
          :title="state.isExplorerOpen.value && state.sidebarTab.value === 'git' ? 'Sembunyikan Git (Ctrl+Shift+G)' : 'Tampilkan Git (Ctrl+Shift+G)'"
          :aria-pressed="state.isExplorerOpen.value && state.sidebarTab.value === 'git'"
          class="px-2 py-1 rounded text-xs flex items-center gap-1.5 transition"
          :class="
            state.isExplorerOpen.value && state.sidebarTab.value === 'git'
              ? 'bg-indigo-600/25 text-indigo-300 border border-indigo-500/40'
              : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/80 border border-transparent'
          "
          @click="state.openSidebarTab('git')"
        >
          <i class="fa-solid fa-code-branch text-[11px]"></i>
          <span class="hidden xl:inline">Git</span>
          <span
            v-if="state.gitChangedCount.value > 0"
            class="px-1 min-w-[16px] text-center rounded-full bg-amber-500/25 text-amber-300 font-mono text-[10px] leading-4"
          >
            {{ state.gitChangedCount.value }}
          </span>
        </button>

        <button
          type="button"
          :title="state.isChatOpen.value ? 'Sembunyikan Coding Agent (Alt+A)' : 'Tampilkan Coding Agent (Alt+A)'"
          :aria-pressed="state.isChatOpen.value"
          class="px-2 py-1 rounded text-xs flex items-center gap-1.5 transition"
          :class="
            state.isChatOpen.value
              ? 'bg-indigo-600/25 text-indigo-300 border border-indigo-500/40'
              : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/80 border border-transparent'
          "
          @click="state.toggleChat()"
        >
          <i class="fa-solid fa-wand-magic-sparkles text-[11px]"></i>
          <span class="hidden xl:inline">Chat</span>
        </button>
      </div>

      <div class="h-5 w-px bg-slate-800"></div>

      <button
        type="button"
        :title="isHtmlActive ? 'Buka pratinjau HTML di tab baru (F5)' : 'Run current file in kernel (F5)'"
        class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold rounded-md shadow-sm shadow-emerald-600/20 flex items-center gap-1.5 transition"
        @click="runActiveFile"
      >
        <i :class="isHtmlActive ? 'fa-solid fa-arrow-up-right-from-square text-[11px]' : 'fa-solid fa-play text-[11px]'"></i>
        <span>{{ isHtmlActive ? 'Open HTML' : 'Run' }}</span>
        <span class="hidden lg:inline text-[10px] text-emerald-200 font-mono">F5</span>
      </button>

      <button
        type="button"
        title="Save current file (Ctrl+S)"
        class="px-2.5 py-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-medium rounded-md border border-slate-700 flex items-center gap-1.5 transition"
        @click="saveActiveFile"
      >
        <i class="fa-regular fa-floppy-disk text-slate-400"></i>
        <span class="hidden sm:inline">Save</span>
      </button>

      <button
        type="button"
        title="Atur API Keys provider AI"
        class="px-2.5 py-1.5 bg-slate-800/80 hover:bg-slate-700 text-slate-300 text-xs font-medium rounded-md border border-slate-700/80 flex items-center gap-1.5 transition"
        @click="emit('open-settings')"
      >
        <i class="fa-solid fa-key text-amber-400"></i>
        <span class="hidden md:inline">API Keys</span>
      </button>

      <form action="/logout" method="POST">
        <input type="hidden" name="_token" :value="csrfToken" />
        <button
          type="submit"
          title="Logout"
          class="px-2.5 py-1.5 bg-indigo-600/20 hover:bg-indigo-600/30 text-indigo-300 text-xs font-semibold rounded-md border border-indigo-500/30 flex items-center gap-1.5 transition"
        >
          <i class="fa-solid fa-right-from-bracket"></i>
          <span class="hidden lg:inline">Logout</span>
        </button>
      </form>
    </div>
  </header>
</template>
