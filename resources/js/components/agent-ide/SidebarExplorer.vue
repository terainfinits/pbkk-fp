<!-- Fitur: Explorer, pembuatan dan unggah file
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ../../pages/AgentIdeApp.vue
connect with ./ChatPanel.vue, ./CreateModal.vue, ./EditorPane.vue, ./GitPanel.vue
connect with ./FileDropZone.vue, ./TreeNode.vue -->
<script setup lang="ts">
import { inject, onMounted, onBeforeUnmount, ref } from 'vue';
import TreeNode from './TreeNode.vue';
import GitPanel from './GitPanel.vue';
import type { IdeApi } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

const { api, state, openCreateModal } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
  openCreateModal: (t: 'file' | 'folder') => void;
}>('ide')!;

const {
  projectTree,
  workspaceName,
  targetDirectory,
  openTabs,
  activeTabPath,
  sidebarTab,
  gitChangedCount,
} = state;

const isLoading = ref(true);
const loadError = ref<string | null>(null);

const targetDisplay = () =>
  targetDirectory.value ? '/' + targetDirectory.value : '/';

async function loadTree() {
  isLoading.value = true;
  loadError.value = null;
  try {
    const data = await api.fetchTree();
    const tree = data?.tree ?? (Array.isArray(data) ? data : null);
    const root = data?.root ?? workspaceName.value;

    if (Array.isArray(tree)) {
      projectTree.value = tree;
      workspaceName.value = root;
    } else {
      loadError.value = data?.error || 'Unexpected response shape';
      state.pushToast('Tree load failed: ' + loadError.value, true);
    }
  } catch (err: any) {
    loadError.value = err?.message || 'Network error';
    state.pushToast('Tree load failed: ' + loadError.value, true);
  } finally {
    isLoading.value = false;
  }
}

async function openFile(filePath: string) {
  let tab = openTabs.find((t) => t.path === filePath);
  if (!tab) {
    const data = await api.readFile(filePath);
    if (!data.success) {
      state.pushToast('Failed to read file: ' + data.error, true);
      return;
    }
    tab = {
      path: data.path,
      filename: data.filename,
      content: data.content,
      extension: data.extension,
      isDirty: false,
    };
    openTabs.push(tab);
  }
  activeTabPath.value = tab.path;
  window.dispatchEvent(new CustomEvent('ide:switch-tab', { detail: tab.path }));
}

function setTarget(dir: string) {
  targetDirectory.value = dir;
  state.pushToast(`Target folder set to /${dir}`);
}

async function handleRename(path: string) {
  const newName = prompt('Masukkan nama baru:', path.split('/').pop() || '');
  if (!newName || newName === path.split('/').pop()) return;
  try {
    const res = await api.renameFile(path, newName);
    if (res.success) {
      state.pushToast(`Diubah nama menjadi ${newName}`);
      void loadTree();
      window.dispatchEvent(new Event('ide:git-refresh'));
    } else {
      state.pushToast('Gagal rename: ' + (res.error || ''), true);
    }
  } catch (err: any) {
    state.pushToast('Error rename: ' + err?.message, true);
  }
}

async function handleDelete(path: string, isDir: boolean) {
  const name = path.split('/').pop() || path;
  const confirmed = confirm(
    isDir ? `Hapus folder "${name}" dan isinya?` : `Hapus file "${name}"?`,
  );
  if (!confirmed) return;
  try {
    const res = await api.deleteFile(path);
    if (res.success) {
      state.pushToast('Dihapus');
      void loadTree();
      window.dispatchEvent(new Event('ide:git-refresh'));
    } else {
      state.pushToast('Gagal hapus: ' + (res.error || ''), true);
    }
  } catch (err: any) {
    state.pushToast('Error hapus: ' + err?.message, true);
  }
}

function openUpload() {
  document.getElementById('upload-file-input')?.click();
}

async function handleUpload(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  try {
    const res = await api.uploadFile(file, targetDirectory.value);
    if (res.success) {
      state.pushToast('Upload berhasil');
      input.value = '';
      void loadTree();
      window.dispatchEvent(new Event('ide:git-refresh'));
    } else {
      state.pushToast('Gagal upload: ' + (res.error || ''), true);
    }
  } catch (err: any) {
    state.pushToast('Error upload: ' + err?.message, true);
  }
}

function handleOpenFileEvent(event: Event) {
  const filePath = (event as CustomEvent<string>).detail;
  if (typeof filePath === 'string' && filePath.length > 0) {
    void openFile(filePath);
  }
}

onMounted(() => {
  void loadTree();
  window.addEventListener('ide:refresh-tree', loadTree);
  window.addEventListener('ide:open-file', handleOpenFileEvent);
});

onBeforeUnmount(() => {
  window.removeEventListener('ide:refresh-tree', loadTree);
  window.removeEventListener('ide:open-file', handleOpenFileEvent);
});
</script>

<template>
  <aside class="explorer-sidebar bg-[#0b0f1a] border-r border-slate-800 flex flex-col shrink-0">
    <!-- Sidebar Tab Switcher (Explorer / Git) + Collapse button -->
    <div class="h-10 px-2 border-b border-slate-800 flex items-center justify-between bg-[#0d1322] shrink-0">
      <div class="flex items-center gap-1" role="tablist" aria-label="Panel kiri IDE">
        <button
          type="button"
          role="tab"
          :aria-selected="sidebarTab === 'explorer'"
          class="px-2 py-1 rounded text-[11px] font-semibold uppercase tracking-wider flex items-center gap-1.5 transition"
          :class="
            sidebarTab === 'explorer'
              ? 'bg-indigo-600/20 text-indigo-300 border border-indigo-500/35'
              : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/70 border border-transparent'
          "
          @click="sidebarTab = 'explorer'"
        >
          <i class="fa-solid fa-folder-tree text-[10px]"></i>
          <span>Explorer</span>
        </button>

        <button
          type="button"
          role="tab"
          :aria-selected="sidebarTab === 'git'"
          class="px-2 py-1 rounded text-[11px] font-semibold uppercase tracking-wider flex items-center gap-1.5 transition"
          :class="
            sidebarTab === 'git'
              ? 'bg-indigo-600/20 text-indigo-300 border border-indigo-500/35'
              : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/70 border border-transparent'
          "
          @click="sidebarTab = 'git'"
        >
          <i class="fa-solid fa-code-branch text-[10px]"></i>
          <span>Git</span>
          <span
            v-if="gitChangedCount > 0"
            class="px-1 rounded-full bg-amber-500/25 text-amber-300 font-mono text-[9px] leading-3.5"
          >
            {{ gitChangedCount }}
          </span>
        </button>
      </div>

      <button
        type="button"
        title="Sembunyikan sidebar (Ctrl+B)"
        aria-label="Sembunyikan sidebar"
        class="w-6 h-6 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 flex items-center justify-center transition"
        @click="state.toggleExplorer()"
      >
        <i class="fa-solid fa-xmark text-xs"></i>
      </button>
    </div>

    <!-- Explorer View -->
    <div v-show="sidebarTab === 'explorer'" class="flex flex-1 flex-col overflow-hidden">
      <!-- File actions bar -->
      <div class="px-2.5 py-1.5 border-b border-slate-800/80 flex items-center justify-between bg-[#0c111e] text-[11px] text-slate-400">
        <span class="font-medium truncate" :title="workspaceName">{{ workspaceName }}</span>
        <div class="flex items-center gap-0.5 shrink-0">
          <button title="New File" class="w-6 h-6 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 flex items-center justify-center transition" @click="openCreateModal('file')">
            <i class="fa-solid fa-file-circle-plus text-xs"></i>
          </button>
          <button title="New Folder" class="w-6 h-6 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 flex items-center justify-center transition" @click="openCreateModal('folder')">
            <i class="fa-solid fa-folder-plus text-xs"></i>
          </button>
          <button title="Upload" class="w-6 h-6 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 flex items-center justify-center transition" @click="openUpload">
            <i class="fa-solid fa-upload text-xs"></i>
          </button>
          <button title="Refresh" class="w-6 h-6 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 flex items-center justify-center transition" @click="loadTree">
            <i class="fa-solid fa-rotate text-xs"></i>
          </button>
          <input type="file" id="upload-file-input" class="hidden" @change="handleUpload" />
        </div>
      </div>

      <!-- AI Target Folder (single source of truth, removed duplicate from HeaderNav) -->
      <div class="p-2 bg-slate-900/60 border-b border-slate-800/80 text-[11px]">
        <div class="flex items-center justify-between text-slate-400 mb-1">
          <span>AI Target Folder:</span>
          <button
            v-if="targetDirectory"
            class="text-indigo-400 hover:underline"
            @click="targetDirectory = ''"
          >
            Reset Root
          </button>
        </div>
        <div class="px-2 py-1 bg-slate-950 rounded text-indigo-300 font-mono text-[10px] truncate border border-slate-800">
          {{ targetDisplay() }}
        </div>
      </div>

      <div class="flex-1 overflow-y-auto p-2 space-y-0.5 text-xs select-none">
        <div v-if="isLoading" class="p-4 text-center text-slate-500 animate-pulse">
          <i class="fa-solid fa-circle-notch fa-spin mr-2"></i> Loading project tree...
        </div>

        <div v-else-if="loadError" class="p-3 text-red-400 text-xs">
          <i class="fa-solid fa-triangle-exclamation mr-1"></i>
          {{ loadError }}
        </div>

        <TreeNode
          v-for="item in projectTree"
          :key="item.path || item.name"
          :item="item"
          :level="0"
          @select="openFile"
          @target="setTarget"
          @rename="handleRename"
          @delete="(p, isDir) => handleDelete(p, isDir)"
        />

        <div v-if="!isLoading && !loadError && projectTree.length === 0" class="p-3 text-slate-500 text-xs italic">
          Workspace is empty.
        </div>
      </div>

      <div class="p-2 border-t border-slate-800 bg-[#090d16] text-[10px] text-slate-500">
        <span class="text-slate-400 font-medium">Tip:</span> Klik folder untuk target AI atau tekan <kbd class="px-1 rounded bg-slate-800 text-slate-300">Ctrl+B</kbd> untuk toggle.
      </div>
    </div>

    <!-- Git View -->
    <GitPanel v-show="sidebarTab === 'git'" />
  </aside>
</template>
