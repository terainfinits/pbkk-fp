<!-- Fitur: Interaksi Git proyek di IDE
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ./SidebarExplorer.vue, ./EditorPane.vue -->
<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue';
import type {
  GitCommitInfo,
  GitFileChange,
  GitStatusResponse,
  IdeApi,
} from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

const { api, state, refreshProject } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
  refreshProject?: () => Promise<void>;
}>('ide')!;

const isLoading = ref(false);
const isBusy = ref(false);
const errorMsg = ref<string | null>(null);
const initialized = ref(false);
const branch = ref('');
const branches = ref<string[]>([]);
const changes = ref<GitFileChange[]>([]);
const commits = ref<GitCommitInfo[]>([]);
const commitMessage = ref('');
const showNewBranch = ref(false);
const newBranchName = ref('');
const showHistory = ref(true);

const stagedFiles = computed(() => changes.value.filter((c) => c.staged));
const unstagedFiles = computed(() =>
  changes.value.filter((c) => c.unstaged || c.untracked),
);

function applyStatus(data: GitStatusResponse) {
  initialized.value = data.initialized;
  branch.value = data.branch || '';
  branches.value = data.branches || [];
  changes.value = data.changes || [];
  commits.value = data.commits || [];

  state.gitInitialized.value = data.initialized;
  state.gitBranch.value = data.branch || '';
  state.gitChangedCount.value = data.changes?.length ?? 0;
}

async function loadStatus() {
  isLoading.value = true;
  errorMsg.value = null;
  try {
    const data = await api.gitStatus();
    if (data.success) {
      applyStatus(data);
    } else {
      errorMsg.value = data.error || 'Gagal memuat status Git.';
    }
  } catch (err: any) {
    errorMsg.value = err?.message || 'Network error';
  } finally {
    isLoading.value = false;
  }
}

async function runGitAction(
  action: () => Promise<GitStatusResponse & { hash?: string }>,
  successToast?: string,
  refreshTree = false,
) {
  if (isBusy.value) return;
  isBusy.value = true;
  errorMsg.value = null;
  try {
    const data = await action();
    if (data.success) {
      applyStatus(data);
      if (successToast) state.pushToast(successToast);
      if (refreshTree) window.dispatchEvent(new Event('ide:refresh-tree'));
      if (refreshProject) void refreshProject().catch(() => {});
      return data;
    }
    const err = data.error || 'Operasi Git gagal.';
    errorMsg.value = err;
    state.pushToast(err, true);
    return null;
  } catch (err: any) {
    const msg = err?.message || 'Operasi Git gagal.';
    errorMsg.value = msg;
    state.pushToast(msg, true);
    return null;
  } finally {
    isBusy.value = false;
  }
}

async function handleInit() {
  await runGitAction(() => api.gitInit(), 'Repository Git berhasil diinisialisasi');
}

async function handleStage(path: string) {
  await runGitAction(() => api.gitStage({ path }));
}

async function handleStageAll() {
  await runGitAction(() => api.gitStage({ all: true }));
}

async function handleUnstage(path: string) {
  await runGitAction(() => api.gitUnstage({ path }));
}

async function handleUnstageAll() {
  await runGitAction(() => api.gitUnstage({ all: true }));
}

async function handleDiscard(file: GitFileChange) {
  const promptText = file.untracked
    ? `Hapus file untracked "${file.path}" secara permanen?`
    : `Kembalikan perubahan pada "${file.path}" ke versi terakhir?`;
  if (!confirm(promptText)) return;

  const data = await runGitAction(
    () => api.gitDiscard(file.path),
    `Perubahan ${file.path} dibatalkan`,
    true,
  );
  if (data) {
    // Reload open tab if it was discarded
    const tab = state.openTabs.find((t) => t.path === file.path);
    if (tab) {
      if (file.untracked) {
        const idx = state.openTabs.indexOf(tab);
        if (idx !== -1) state.openTabs.splice(idx, 1);
        if (state.activeTabPath.value === file.path) {
          state.activeTabPath.value = state.openTabs[0]?.path ?? null;
        }
      } else {
        const fresh = await api.readFile(file.path);
        if (fresh.success) {
          tab.content = fresh.content;
          tab.isDirty = false;
        }
      }
    }
  }
}

async function handleCommit(stageAll = false) {
  const msg = commitMessage.value.trim();
  if (!msg) {
    state.pushToast('Tulis pesan commit terlebih dahulu.', true);
    return;
  }
  const res = await runGitAction(
    () => api.gitCommit(msg, stageAll),
    undefined,
  );
  if (res) {
    commitMessage.value = '';
    state.pushToast(`Commit ${res.hash ? `(${res.hash}) ` : ''}berhasil disimpan`);
  }
}

async function handleSwitchBranch(event: Event) {
  const target = (event.target as HTMLSelectElement).value;
  if (!target || target === branch.value) return;
  await runGitAction(
    () => api.gitBranch('checkout', target),
    `Berpindah ke branch ${target}`,
    true,
  );
}

async function handleCreateBranch() {
  const name = newBranchName.value.trim();
  if (!name) return;
  const res = await runGitAction(
    () => api.gitBranch('create', name),
    `Branch "${name}" dibuat & aktif`,
    true,
  );
  if (res) {
    newBranchName.value = '';
    showNewBranch.value = false;
  }
}

async function openFileDiff(path: string, staged: boolean) {
  try {
    const res = await api.gitDiff(path, staged);
    if (!res.success) {
      state.pushToast(res.error || 'Gagal memuat diff.', true);
      return;
    }
    window.dispatchEvent(
      new CustomEvent('ide:open-diff', {
        detail: {
          original: res.before,
          modified: res.after,
          language: res.language,
          targetPath: res.path,
          isNewFile: res.isNew,
        },
      }),
    );
  } catch (err: any) {
    state.pushToast(err?.message || 'Gagal membuka diff.', true);
  }
}

function openFileInEditor(path: string) {
  window.dispatchEvent(new CustomEvent('ide:open-file', { detail: path }));
}

function statusBadgeClass(code: string): string {
  switch (code) {
    case 'A':
    case '?':
      return 'text-emerald-400';
    case 'D':
      return 'text-rose-400';
    case 'R':
      return 'text-sky-400';
    default:
      return 'text-amber-400';
  }
}

const handleRefreshEvent = () => {
  void loadStatus();
};

onMounted(() => {
  void loadStatus();
  window.addEventListener('ide:git-refresh', handleRefreshEvent);
  window.addEventListener('ide:refresh-tree', handleRefreshEvent);
});

onBeforeUnmount(() => {
  window.removeEventListener('ide:git-refresh', handleRefreshEvent);
  window.removeEventListener('ide:refresh-tree', handleRefreshEvent);
});
</script>

<template>
  <div class="flex flex-1 flex-col overflow-hidden text-xs">
    <!-- Top toolbar: Branch selector & Refresh -->
    <div class="border-b border-slate-800/80 bg-slate-900/60 p-2 space-y-2">
      <div class="flex items-center justify-between gap-1.5">
        <div v-if="initialized" class="flex flex-1 items-center gap-1.5 min-w-0">
          <i class="fa-solid fa-code-branch text-indigo-400 text-[11px] shrink-0"></i>
          <select
            :value="branch"
            :disabled="isBusy"
            aria-label="Pilih branch Git"
            class="min-w-0 flex-1 rounded border border-slate-700/80 bg-slate-950 px-1.5 py-1 font-mono text-[11px] text-slate-200 outline-none focus:border-indigo-500"
            @change="handleSwitchBranch"
          >
            <option v-for="b in branches" :key="b" :value="b">{{ b }}</option>
          </select>
        </div>
        <span v-else class="text-[11px] text-slate-400">Git belum aktif</span>

        <div class="flex items-center gap-1 shrink-0">
          <button
            v-if="initialized"
            type="button"
            title="Buat branch baru"
            class="h-6 w-6 rounded border border-slate-800 bg-slate-900 text-slate-400 hover:bg-slate-800 hover:text-slate-200 flex items-center justify-center transition"
            @click="showNewBranch = !showNewBranch"
          >
            <i class="fa-solid fa-plus text-[10px]"></i>
          </button>
          <button
            type="button"
            title="Muat ulang status Git"
            class="h-6 w-6 rounded border border-slate-800 bg-slate-900 text-slate-400 hover:bg-slate-800 hover:text-slate-200 flex items-center justify-center transition"
            @click="loadStatus"
          >
            <i class="fa-solid fa-rotate text-[10px]" :class="{ 'fa-spin': isLoading }"></i>
          </button>
        </div>
      </div>

      <!-- Inline new branch form -->
      <form
        v-if="initialized && showNewBranch"
        class="flex items-center gap-1"
        @submit.prevent="handleCreateBranch"
      >
        <input
          v-model="newBranchName"
          type="text"
          placeholder="feat/nama-branch"
          class="min-w-0 flex-1 rounded border border-indigo-500/50 bg-slate-950 px-2 py-1 font-mono text-[11px] text-slate-200 outline-none"
        />
        <button
          type="submit"
          :disabled="isBusy || !newBranchName.trim()"
          class="rounded bg-indigo-600 px-2 py-1 text-[10px] font-semibold text-white hover:bg-indigo-500 disabled:opacity-40"
        >
          Buat
        </button>
      </form>
    </div>

    <!-- Error alert -->
    <div
      v-if="errorMsg"
      class="mx-2 mt-2 rounded border border-rose-500/35 bg-rose-950/40 px-2.5 py-1.5 text-[11px] text-rose-300"
    >
      {{ errorMsg }}
    </div>

    <!-- Not initialized state -->
    <div v-if="!isLoading && !initialized" class="p-4 text-center space-y-3">
      <i class="fa-brands fa-git-alt text-3xl text-slate-600"></i>
      <p class="text-[11px] text-slate-400 leading-relaxed">
        Proyek ini belum memiliki repository Git lokal. Inisialisasi Git untuk melacak perubahan, commit, dan branch.
      </p>
      <button
        type="button"
        :disabled="isBusy"
        class="inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50 transition"
        @click="handleInit"
      >
        <i class="fa-solid fa-code-branch text-[10px]"></i>
        <span>Inisialisasi Git</span>
      </button>
    </div>

    <!-- Main Git body -->
    <div v-else-if="initialized" class="flex-1 overflow-y-auto p-2 space-y-3">
      <!-- Commit box -->
      <div class="space-y-1.5">
        <textarea
          v-model="commitMessage"
          rows="2"
          placeholder="Pesan commit (mis. feat: tambah navbar)"
          class="w-full resize-none rounded-md border border-slate-700/80 bg-slate-950 px-2.5 py-1.5 text-[11px] text-slate-200 outline-none select-text focus:border-indigo-500 placeholder:text-slate-500"
          @keydown.ctrl.enter.prevent="handleCommit(stagedFiles.length === 0)"
        ></textarea>
        <div class="flex items-center gap-1.5">
          <button
            type="button"
            :disabled="isBusy || !commitMessage.trim() || stagedFiles.length === 0"
            class="flex-1 inline-flex items-center justify-center gap-1.5 rounded-md bg-indigo-600 px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-indigo-500 disabled:opacity-40 transition"
            @click="handleCommit(false)"
          >
            <i class="fa-solid fa-check text-[10px]"></i>
            <span>Commit ({{ stagedFiles.length }})</span>
          </button>
          <button
            v-if="unstagedFiles.length > 0"
            type="button"
            title="Stage semua perubahan lalu commit"
            :disabled="isBusy || !commitMessage.trim()"
            class="rounded-md border border-emerald-500/40 bg-emerald-950/50 px-2 py-1.5 text-[10px] font-medium text-emerald-300 hover:bg-emerald-900/50 disabled:opacity-40 transition"
            @click="handleCommit(true)"
          >
            Stage &amp; Commit
          </button>
        </div>
      </div>

      <!-- Staged changes -->
      <section class="space-y-1">
        <div class="flex items-center justify-between text-[10px] font-semibold uppercase tracking-wider text-slate-400">
          <span>Staged ({{ stagedFiles.length }})</span>
          <button
            v-if="stagedFiles.length > 0"
            type="button"
            title="Unstage semua"
            class="text-slate-400 hover:text-slate-200"
            @click="handleUnstageAll"
          >
            <i class="fa-solid fa-minus"></i>
          </button>
        </div>
        <div v-if="stagedFiles.length === 0" class="text-[11px] italic text-slate-500 px-1">
          Belum ada file di-stage.
        </div>
        <div
          v-for="file in stagedFiles"
          :key="'staged-' + file.path"
          class="group flex items-center justify-between gap-1 rounded px-1.5 py-1 hover:bg-slate-800/70"
        >
          <button
            type="button"
            class="flex flex-1 items-center gap-1.5 min-w-0 text-left text-[11px] text-slate-200 hover:text-indigo-300"
            :title="file.path"
            @click="openFileInEditor(file.path)"
          >
            <span class="font-mono text-[10px] font-bold w-3 shrink-0" :class="statusBadgeClass(file.status)">
              {{ file.status }}
            </span>
            <span class="truncate">{{ file.path }}</span>
          </button>
          <div class="flex items-center gap-1 opacity-70 group-hover:opacity-100 shrink-0">
            <button
              type="button"
              title="Lihat Diff"
              class="h-5 w-5 rounded hover:bg-slate-700 text-slate-400 hover:text-indigo-300 flex items-center justify-center"
              @click="openFileDiff(file.path, true)"
            >
              <i class="fa-solid fa-code-compare text-[10px]"></i>
            </button>
            <button
              type="button"
              title="Unstage file"
              class="h-5 w-5 rounded hover:bg-slate-700 text-slate-400 hover:text-amber-300 flex items-center justify-center"
              @click="handleUnstage(file.path)"
            >
              <i class="fa-solid fa-minus text-[10px]"></i>
            </button>
          </div>
        </div>
      </section>

      <!-- Unstaged / Untracked changes -->
      <section class="space-y-1">
        <div class="flex items-center justify-between text-[10px] font-semibold uppercase tracking-wider text-slate-400">
          <span>Changes ({{ unstagedFiles.length }})</span>
          <button
            v-if="unstagedFiles.length > 0"
            type="button"
            title="Stage semua perubahan"
            class="text-slate-400 hover:text-emerald-300"
            @click="handleStageAll"
          >
            <i class="fa-solid fa-plus"></i>
          </button>
        </div>
        <div v-if="unstagedFiles.length === 0 && stagedFiles.length === 0" class="text-[11px] text-emerald-400/90 px-1 flex items-center gap-1.5">
          <i class="fa-solid fa-circle-check text-[10px]"></i>
          <span>Working tree bersih.</span>
        </div>
        <div
          v-for="file in unstagedFiles"
          :key="'unstaged-' + file.path"
          class="group flex items-center justify-between gap-1 rounded px-1.5 py-1 hover:bg-slate-800/70"
        >
          <button
            type="button"
            class="flex flex-1 items-center gap-1.5 min-w-0 text-left text-[11px] text-slate-300 hover:text-indigo-300"
            :title="file.path"
            @click="openFileInEditor(file.path)"
          >
            <span class="font-mono text-[10px] font-bold w-3 shrink-0" :class="statusBadgeClass(file.untracked ? '?' : file.status)">
              {{ file.untracked ? 'U' : file.status }}
            </span>
            <span class="truncate">{{ file.path }}</span>
          </button>
          <div class="flex items-center gap-1 opacity-70 group-hover:opacity-100 shrink-0">
            <button
              type="button"
              title="Lihat Diff"
              class="h-5 w-5 rounded hover:bg-slate-700 text-slate-400 hover:text-indigo-300 flex items-center justify-center"
              @click="openFileDiff(file.path, false)"
            >
              <i class="fa-solid fa-code-compare text-[10px]"></i>
            </button>
            <button
              type="button"
              title="Batalkan perubahan (Discard)"
              class="h-5 w-5 rounded hover:bg-rose-950 text-slate-400 hover:text-rose-400 flex items-center justify-center"
              @click="handleDiscard(file)"
            >
              <i class="fa-solid fa-rotate-left text-[10px]"></i>
            </button>
            <button
              type="button"
              title="Stage file"
              class="h-5 w-5 rounded hover:bg-slate-700 text-slate-400 hover:text-emerald-300 flex items-center justify-center"
              @click="handleStage(file.path)"
            >
              <i class="fa-solid fa-plus text-[10px]"></i>
            </button>
          </div>
        </div>
      </section>

      <!-- Commit History -->
      <section class="border-t border-slate-800/80 pt-2 space-y-1.5">
        <button
          type="button"
          class="flex w-full items-center justify-between text-[10px] font-semibold uppercase tracking-wider text-slate-400 hover:text-slate-200"
          @click="showHistory = !showHistory"
        >
          <span>Riwayat Commit ({{ commits.length }})</span>
          <i class="fa-solid text-[9px]" :class="showHistory ? 'fa-chevron-down' : 'fa-chevron-right'"></i>
        </button>

        <div v-if="showHistory" class="space-y-1.5">
          <div v-if="commits.length === 0" class="text-[11px] italic text-slate-500 px-1">
            Belum ada commit.
          </div>
          <div
            v-for="c in commits"
            :key="c.hash"
            class="rounded border border-slate-800/70 bg-slate-900/50 px-2 py-1.5 space-y-0.5"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="font-mono text-[10px] text-indigo-300">{{ c.shortHash }}</span>
              <span class="text-[10px] text-slate-500 truncate">{{ c.relativeDate }}</span>
            </div>
            <p class="text-[11px] text-slate-200 leading-snug break-words">{{ c.message }}</p>
            <p class="text-[10px] text-slate-500 truncate">{{ c.author }}</p>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>
