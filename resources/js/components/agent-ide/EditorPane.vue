<!-- Fitur: Editor teks dan peninjauan diff
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ../../pages/AgentIdeApp.vue
connect with ./ChatPanel.vue, ./DiffViewer.vue, ./HeaderNav.vue
connect with ./SidebarExplorer.vue, ./TerminalDrawer.vue -->
<script setup lang="ts">
import { defineIdeThemes, isLight } from '@/composables/useTheme';
import { computed, inject, nextTick, onMounted, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue';
import { applyHunkDecisions, computeDiffSegments, type DiffSegment, type HunkDecision } from '@/lib/hunkDiff';
import TerminalDrawer from './TerminalDrawer.vue';
import DiffViewer from './DiffViewer.vue';
import type { IdeApi } from '@/composables/useIdeApi';
import type { useIdeState, OpenTab } from '@/composables/useIdeState';

const { api, state, projectId } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
  projectId?: { value: string };
}>('ide')!;
// Import monaco-editor lazily only in browser to avoid SSR "define is not defined" error
let monaco: typeof import('monaco-editor') | undefined;
const isBrowser = typeof window !== 'undefined';

async function loadMonaco() {
  if (!monaco && isBrowser) {
    if (!(window as any).MonacoEnvironment) {
      const noopWorkerSource = 'self.onmessage = function () {};';
      const workerUrl = URL.createObjectURL(new Blob([noopWorkerSource], { type: 'text/javascript' }));
      (window as any).MonacoEnvironment = {
        getWorker: () => new Worker(workerUrl),
      };
    }
    const mod = await import('monaco-editor');
    monaco = mod;
  }
  return monaco;
}

const CodeEditorComponent = shallowRef<any>(null);
const DiffEditorInlineComponent = shallowRef<any>(null);
const proposalViewMode = ref<'hunks' | 'code' | 'diff'>('hunks');
const hunkDecisionsByFile = reactive<Record<string, Record<string, HunkDecision>>>({});
const expandedEquals = reactive<Record<string, boolean>>({});
let lastProposalRunId: number | undefined;

watch(
  () => state.proposal.value?.runId,
  (nextRunId) => {
    if (nextRunId !== lastProposalRunId) {
      lastProposalRunId = nextRunId;
      for (const k of Object.keys(hunkDecisionsByFile)) delete hunkDecisionsByFile[k];
      for (const k of Object.keys(expandedEquals)) delete expandedEquals[k];
      proposalViewMode.value = 'hunks';
    }
  },
);

const activeSegments = computed<DiffSegment[]>(() => {
  const p = state.proposal.value;
  if (!p) return [];
  return computeDiffSegments(p.before ?? '', p.code);
});

const activeHunks = computed(() =>
  activeSegments.value.filter((s) => s.kind === 'hunk'),
);

function getHunkDecision(path: string, hunkId: string): HunkDecision {
  return hunkDecisionsByFile[path]?.[hunkId] ?? 'pending';
}

function setHunkDecision(path: string, hunkId: string, decision: HunkDecision) {
  if (!hunkDecisionsByFile[path]) hunkDecisionsByFile[path] = {};
  hunkDecisionsByFile[path][hunkId] = decision;
}

function formatHunkRange(seg: DiffSegment): string {
  if (seg.removed.length === 0) {
    return seg.newStart === seg.newEnd ? `Baris ${seg.newStart} (baru)` : `Baris ${seg.newStart}–${seg.newEnd} (baru)`;
  }
  if (seg.added.length === 0) {
    return seg.oldStart === seg.oldEnd ? `Baris ${seg.oldStart} (hapus)` : `Baris ${seg.oldStart}–${seg.oldEnd} (hapus)`;
  }
  const start = Math.min(seg.oldStart, seg.newStart);
  const end = Math.max(seg.oldEnd, seg.newEnd);
  return start === end ? `Baris ${start}` : `Baris ${start}–${end}`;
}

const totalHunkStats = computed(() => {
  const list = state.proposals.value.length
    ? state.proposals.value
    : (state.proposal.value ? [state.proposal.value] : []);
  let total = 0;
  let accepted = 0;
  let rejected = 0;
  for (const item of list) {
    const segs = computeDiffSegments(item.before ?? '', item.code);
    for (const seg of segs) {
      if (seg.kind !== 'hunk') continue;
      total++;
      const d = getHunkDecision(item.path, seg.id);
      if (d === 'accepted') accepted++;
      else if (d === 'rejected') rejected++;
    }
  }
  return { total, accepted, rejected, pending: total - accepted - rejected };
});

function buildPartialFilesPayload(): { path: string; content: string }[] {
  const list = state.proposals.value.length
    ? state.proposals.value
    : (state.proposal.value ? [state.proposal.value] : []);
  return list.map((item) => {
    const segs = computeDiffSegments(item.before ?? '', item.code);
    const decisions = hunkDecisionsByFile[item.path] ?? {};
    const trailingNewline = item.code.endsWith('\n') || (item.before ?? '').endsWith('\n');
    const content = applyHunkDecisions(segs, decisions, trailingNewline, 'rejected');
    return { path: item.path, content };
  });
}

function applySelectedHunks() {
  const proposal = state.proposal.value;
  if (!proposal) return;
  const stats = totalHunkStats.value;
  if (proposal.source === 'harness') {
    if (stats.accepted === 0 && stats.rejected > 0) {
      window.dispatchEvent(new CustomEvent('ide:harness-decision', { detail: { action: 'reject', runId: proposal.runId } }));
      return;
    }
    if (stats.rejected === 0 && stats.pending === 0) {
      window.dispatchEvent(new CustomEvent('ide:harness-decision', { detail: { action: 'apply', runId: proposal.runId } }));
      return;
    }
    const files = buildPartialFilesPayload();
    window.dispatchEvent(new CustomEvent('ide:harness-decision', { detail: { action: 'apply', runId: proposal.runId, files } }));
    return;
  }
  // Chat proposal fallback
  const merged = applyHunkDecisions(
    activeSegments.value,
    hunkDecisionsByFile[proposal.path] ?? {},
    proposal.code.endsWith('\n'),
    'rejected',
  );
  proposal.code = merged;
  void acceptProposal();
}

const cursorPos = ref('Ln 1, Col 1');
const code = ref('');
const isSwitchingTab = ref(false);

// --- Diff State ---
const diffOpen = ref(false);
const diffOriginal = ref('');
const diffModified = ref('');
const diffLanguage = ref('');
const diffTargetPath = ref('');
const diffIsNewFile = ref(false);

const activeTab = computed<OpenTab | undefined>(() =>
  state.openTabs.find(t => t.path === state.activeTabPath.value)
);

const editorLanguage = computed(() => {
  const ext = activeTab.value?.extension?.toLowerCase().replace(/^\./, '') || 'php';
  const languageMap: Record<string, string> = {
    js: 'javascript', ts: 'typescript', py: 'python', md: 'markdown', yml: 'yaml', sh: 'shell',
  };
  return languageMap[ext] || ext;
});

const currentTheme = computed(() => (isLight.value ? 'my-custom-light' : 'my-custom-dark'));
const monacoEditorInstance = shallowRef<any>(null);
const pendingReveal = ref<{ path: string; line: number; column: number } | null>(null);

const errorCount = computed(() =>
  state.diagnostics.value.filter((d) => d.severity === 'error').length,
);
const warningCount = computed(() =>
  state.diagnostics.value.filter((d) => d.severity === 'warning').length,
);

function syncMonacoMarkers() {
  if (!monaco || !monacoEditorInstance.value || !activeTab.value) return;
  const model = monacoEditorInstance.value.getModel?.();
  if (!model) return;
  const currentPath = activeTab.value.path;
  const markers = state.diagnostics.value
    .filter((d) => d.file === currentPath)
    .map((d) => ({
      severity:
        d.severity === 'warning'
          ? monaco!.MarkerSeverity.Warning
          : monaco!.MarkerSeverity.Error,
      startLineNumber: Math.max(1, d.line || 1),
      startColumn: Math.max(1, d.column || 1),
      endLineNumber: Math.max(1, d.endLine ?? d.line ?? 1),
      endColumn: Math.max(2, d.endColumn ?? (d.column ? d.column + 1 : 120)),
      message: `[${d.source}] ${d.message}${d.rule ? ` (${d.rule})` : ''}`,
      source: d.source,
    }));
  monaco.editor.setModelMarkers(model, 'ide-linter', markers);
}

function revealInEditor(line: number, column = 1) {
  const ed = monacoEditorInstance.value;
  if (!ed) return;
  const safeLine = Math.max(1, line);
  const safeCol = Math.max(1, column);
  ed.revealLineInCenter?.(safeLine);
  ed.setPosition?.({ lineNumber: safeLine, column: safeCol });
  ed.focus?.();
}

const LINTABLE_EXTS = new Set(['php', 'js', 'mjs', 'cjs', 'jsx', 'css', 'html', 'htm']);

async function lintActiveFile(useEditorContent = true) {
  const t = activeTab.value;
  if (!t) return;
  const ext = (t.extension || t.path.split('.').pop() || '').toLowerCase().replace(/^\./, '');
  if (!LINTABLE_EXTS.has(ext)) {
    state.diagnostics.value = state.diagnostics.value.filter((d) => d.file !== t.path);
    syncMonacoMarkers();
    return;
  }
  state.isLinting.value = true;
  try {
    const res = await api.lintFile(t.path, useEditorContent ? code.value : undefined);
    if (res.success) {
      const others = state.diagnostics.value.filter((d) => d.file !== t.path);
      state.diagnostics.value = [...others, ...(res.diagnostics || [])];
      if (res.tools) state.linterTools.value = res.tools;
      syncMonacoMarkers();
    }
  } catch {
    // ignore transient lint errors
  } finally {
    state.isLinting.value = false;
  }
}

function openProblemsTab() {
  window.dispatchEvent(new Event('ide:open-problems'));
}

async function ensureThemesReady(monInstance?: typeof import('monaco-editor')) {
  const mon = monInstance ?? (await loadMonaco());
  if (mon && isBrowser) {
    monaco = mon;
    defineIdeThemes(mon);
    mon.editor.setTheme(currentTheme.value);
  }
  return mon;
}

const handleEditorWillMount = (mon: any) => {
  if (mon && isBrowser) {
    monaco = mon;
    defineIdeThemes(mon);
    mon.editor.setTheme(currentTheme.value);
  }
};

const handleProposalEditorMount = async () => {
  await ensureThemesReady();
};

const handleEditorMount = async (editorInstance?: any) => {
  if (editorInstance) {
    monacoEditorInstance.value = editorInstance;
  }
  const mon = await ensureThemesReady();
  if (mon && isBrowser) {
    syncMonacoMarkers();
    if (pendingReveal.value && activeTab.value?.path === pendingReveal.value.path) {
      revealInEditor(pendingReveal.value.line, pendingReveal.value.column);
      pendingReveal.value = null;
    }
  }
};

watch(currentTheme, (theme) => monaco?.editor.setTheme(theme));

watch(
  () => state.diagnostics.value,
  () => {
    syncMonacoMarkers();
  },
  { deep: true },
);

watch(() => state.activeTabPath.value, (newPath) => {
  isSwitchingTab.value = true;
  const t = state.openTabs.find(tab => tab.path === newPath);
  code.value = t ? t.content : '';
  nextTick(() => {
    isSwitchingTab.value = false;
    syncMonacoMarkers();
    if (t) {
      void lintActiveFile(true);
      if (pendingReveal.value && pendingReveal.value.path === t.path) {
        revealInEditor(pendingReveal.value.line, pendingReveal.value.column);
        pendingReveal.value = null;
      }
    }
  });
}, { immediate: true });

watch(() => activeTab.value?.content, (content) => {
  if (content !== undefined && content !== code.value) code.value = content;
});
watch(code, (val) => {
  if (isSwitchingTab.value) return;
  const t = activeTab.value;
  if (t && t.content !== val) {
    t.content = val;
    if (!t.isDirty) t.isDirty = true;
  }
});

const charCount = computed(() => code.value.length);

function updateCursor(e: any) {
  if (e && e.position) cursorPos.value = `Ln ${e.position.lineNumber}, Col ${e.position.column}`;
}

function closeTab(path: string) {
  const idx = state.openTabs.findIndex(t => t.path === path);
  if (idx === -1) return;
  state.openTabs.splice(idx, 1);
  if (state.activeTabPath.value === path) {
    const next = state.openTabs[state.openTabs.length - 1];
    state.activeTabPath.value = next ? next.path : null;
  }
}

async function acceptProposal() {
  const proposal = state.proposal.value;
  if (!proposal) return;
  if (proposal.source === 'harness') {
    window.dispatchEvent(new CustomEvent('ide:harness-decision', { detail: { action: 'apply', runId: proposal.runId } }));
    return;
  }
  try {
    const result = await api.saveFile(proposal.path, proposal.code);
    if (!result.success) throw new Error(result.error || 'Gagal menyimpan file');
    const tab = state.openTabs.find(t => t.path === proposal.path);
    if (tab) {
      tab.content = proposal.code;
      tab.isDirty = false;
    } else {
      state.openTabs.push({path: proposal.path, filename: proposal.path.split('/').pop() || proposal.path,
        extension: proposal.path.split('.').pop() || '', content: proposal.code, isDirty: false});
    }
    state.activeTabPath.value = proposal.path;
    code.value = proposal.code;
    state.proposals.value = state.proposals.value.filter(p => p !== proposal);
    if (state.proposal.value === proposal) state.proposal.value = state.proposals.value[0] || null;
    window.dispatchEvent(new CustomEvent('ide:refresh-tree'));
  } catch (error) {
    state.pushToast(String(error), true);
  }
}

function rejectProposal() {
  const proposal = state.proposal.value;
  if (!proposal) return;
  if (proposal.source === 'harness') {
    window.dispatchEvent(new CustomEvent('ide:harness-decision', { detail: { action: 'reject', runId: proposal.runId } }));
    return;
  }
  state.proposals.value = state.proposals.value.filter(p => p !== proposal);
  state.proposal.value = state.proposals.value[0] || null;
}

function dismissProposalPreview() {
  state.proposal.value = null;
}

async function saveCurrent() {
  const t = activeTab.value;
  if (!t) { state.pushToast('No active file to save', true); return; }
  state.statusMessage.value = 'Saving file...';
  const data = await api.saveFile(t.path, code.value);
  if (data.success) {
    t.isDirty = false;
    state.statusMessage.value = 'Saved at ' + new Date().toLocaleTimeString();
    state.pushToast(`File saved: ${t.path}`);
    window.dispatchEvent(new Event('ide:git-refresh'));
    void lintActiveFile(false);
  } else {
    state.pushToast('Save failed: ' + data.error, true);
  }
}

const isHtmlActive = computed(() => {
  const ext = (activeTab.value?.extension || '').toLowerCase().replace(/^\./, '');
  return ext === 'html' || ext === 'htm';
});

async function runActive() {
  if (!activeTab.value && !code.value.trim()) {
    state.pushToast('Editor is empty. Write code to execute.', true);
    return;
  }
  if (isHtmlActive.value && activeTab.value) {
    if (activeTab.value.isDirty) {
      await saveCurrent();
    }
    const pid = encodeURIComponent(projectId?.value || 'ide');
    const encodedPath = activeTab.value.path
      .split('/')
      .map((seg) => encodeURIComponent(seg))
      .join('/');
    window.open(`/ide/preview/${pid}/${encodedPath}`, '_blank', 'noopener');
    state.pushToast(`Membuka ${activeTab.value.filename} di tab baru`);
    return;
  }
  if (!code.value.trim()) { state.pushToast('Editor is empty. Write code to execute.', true); return; }
  window.dispatchEvent(new CustomEvent('ide:kernel-run', {
    detail: { code: code.value, language: activeTab.value?.extension || 'php', path: activeTab.value?.path || '' },
  }));
}

// --- Updated Diff Functions ---
function openDiff(detail: { original: string; modified: string; language?: string; targetPath?: string; isNewFile?: boolean }) {
  diffOriginal.value = detail.original;
  diffModified.value = detail.modified;
  diffLanguage.value = detail.language || editorLanguage.value;
  diffTargetPath.value = detail.targetPath || activeTab.value?.path || '';
  diffIsNewFile.value = detail.isNewFile || false;
  diffOpen.value = true;
}

async function applyDiff(payload: { code: string; targetPath?: string }) {
  const { code: finalCode, targetPath } = payload;

  if (targetPath) {
    state.statusMessage.value = 'Saving file...';
    const data = await api.saveFile(targetPath, finalCode);

    if (data.success) {
      state.pushToast(`Successfully ${diffIsNewFile.value ? 'created' : 'updated'} ${targetPath}`);

      window.dispatchEvent(new CustomEvent('ide:refresh-tree'));
    } else {
      state.pushToast('Failed to save file: ' + data.error, true);
    }
  } else {
    code.value = finalCode;
    state.pushToast('Changes applied to active editor.');
  }

  diffOpen.value = false;
}

function closeDiff() {
  diffOpen.value = false;
}

// --- Event Listeners ---
const handleOpenDiffEvent = (e: Event) => openDiff((e as CustomEvent).detail);
const handleLintActiveEvent = () => {
  void lintActiveFile(true);
};
const handleRevealLineEvent = (e: Event) => {
  const detail = (e as CustomEvent<{ path: string; line: number; column?: number }>).detail;
  if (!detail?.path) return;
  if (activeTab.value?.path === detail.path) {
    revealInEditor(detail.line, detail.column ?? 1);
  } else {
    pendingReveal.value = { path: detail.path, line: detail.line, column: detail.column ?? 1 };
    window.dispatchEvent(new CustomEvent('ide:open-file', { detail: detail.path }));
  }
};
const handleKeydown = (e: KeyboardEvent) => {
  if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); void saveCurrent(); }
  else if (e.key === 'F5' || ((e.ctrlKey || e.metaKey) && e.key === 'Enter')) { e.preventDefault(); void runActive(); }
};

onMounted(async () => {
  await ensureThemesReady();
  const mod = await import('monaco-editor-vue3');
  CodeEditorComponent.value = mod.CodeEditor;
  DiffEditorInlineComponent.value = mod.DiffEditor;

  window.addEventListener('keydown', handleKeydown);
  window.addEventListener('ide:save-active', saveCurrent);
  window.addEventListener('ide:run-active', runActive);
  window.addEventListener('ide:open-diff', handleOpenDiffEvent);
  window.addEventListener('ide:lint-active', handleLintActiveEvent);
  window.addEventListener('ide:reveal-line', handleRevealLineEvent);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown);
  window.removeEventListener('ide:save-active', saveCurrent);
  window.removeEventListener('ide:run-active', runActive);
  window.removeEventListener('ide:open-diff', handleOpenDiffEvent);
  window.removeEventListener('ide:lint-active', handleLintActiveEvent);
  window.removeEventListener('ide:reveal-line', handleRevealLineEvent);
});
</script>

<template>
  <main class="flex-1 min-w-0 flex flex-col bg-[#0b0f19] overflow-hidden">
    <!-- Tabs -->
    <div class="h-10 bg-[#0e1424] border-b border-slate-800 flex items-center px-1 overflow-x-auto shrink-0 space-x-1">
      <!-- ... existing tabs code ... -->
      <div
        v-for="tab in state.openTabs" :key="tab.path"
        class="flex items-center gap-2 px-3 py-1.5 rounded-t text-xs font-medium cursor-pointer border-t-2 transition"
        :class="tab.path === state.activeTabPath.value ? 'bg-[#0c101c] text-indigo-300 border-indigo-500' : 'bg-[#0d1322] text-slate-400 border-transparent hover:bg-slate-800'"
        @click="state.activeTabPath.value = tab.path"
      >
        <i class="fa-regular fa-file-code"></i>
        <span class="truncate max-w-[120px]">{{ tab.filename }}</span>
        <span v-if="tab.isDirty" class="w-1.5 h-1.5 rounded-full bg-amber-400"></span>
        <button class="hover:text-red-400 ml-1 text-[11px]" @click.stop="closeTab(tab.path)">&times;</button>
      </div>
    </div>

    <!-- Live Preview & Accept / Reject Bar (Agent Changes) -->
    <div v-if="state.proposal.value" class="border-b border-indigo-500/30 bg-[#0f172a] px-3.5 py-2 shrink-0 space-y-2">
      <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
        <div class="flex items-center gap-2 min-w-0">
          <span class="inline-flex items-center gap-1.5 rounded-md border border-indigo-500/35 bg-indigo-500/15 px-2 py-0.5 text-[10px] font-semibold text-indigo-300 shrink-0">
            <i v-if="state.proposal.value.runStatus === 'running' || state.proposal.value.runStatus === 'queued'" class="fa-solid fa-circle-notch fa-spin text-[10px]"></i>
            <i v-else class="fa-solid fa-wand-magic-sparkles text-[10px]"></i>
            <span>{{ state.proposal.value.runStatus === 'running' ? 'Live Preview' : 'Pratinjau Agent' }}</span>
          </span>
          <code class="truncate font-mono text-xs text-slate-100">{{ state.proposal.value.path }}</code>
          <span
            class="shrink-0 rounded px-1.5 py-0.5 font-mono text-[9px] font-semibold uppercase"
            :class="state.proposal.value.isNew ? 'bg-emerald-500/15 text-emerald-300' : 'bg-amber-500/15 text-amber-300'"
          >
            {{ state.proposal.value.isNew ? 'Baru' : 'Diubah' }}
          </span>
        </div>

        <div class="flex items-center gap-1.5 shrink-0">
          <!-- Toggle Per Blok / Kode / Diff -->
          <div class="inline-flex rounded-lg border border-slate-700/80 bg-slate-900 p-0.5 text-[10px]">
            <button
              type="button"
              class="rounded-md px-2 py-0.5 transition"
              :class="proposalViewMode === 'hunks' ? 'bg-indigo-600 text-white font-medium' : 'text-slate-400 hover:text-slate-200'"
              @click="proposalViewMode = 'hunks'"
            >
              Per Blok ({{ activeHunks.length }})
            </button>
            <button
              type="button"
              class="rounded-md px-2 py-0.5 transition"
              :class="proposalViewMode === 'code' ? 'bg-indigo-600 text-white font-medium' : 'text-slate-400 hover:text-slate-200'"
              @click="proposalViewMode = 'code'"
            >
              Kode
            </button>
            <button
              type="button"
              class="rounded-md px-2 py-0.5 transition"
              :class="proposalViewMode === 'diff' ? 'bg-indigo-600 text-white font-medium' : 'text-slate-400 hover:text-slate-200'"
              @click="proposalViewMode = 'diff'"
            >
              Diff
            </button>
          </div>

          <template v-if="state.proposal.value.source !== 'harness' || state.proposal.value.canAccept">
            <button
              v-if="totalHunkStats.accepted > 0 || totalHunkStats.rejected > 0"
              type="button"
              class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1 text-[11px] font-semibold text-white shadow-sm shadow-emerald-600/25 transition hover:bg-emerald-500"
              @click="applySelectedHunks"
            >
              <i class="fa-solid fa-check-double text-[10px]"></i>
              <span>Terapkan Pilihan ({{ totalHunkStats.accepted }} terima, {{ totalHunkStats.rejected }} tolak)</span>
            </button>
            <button
              v-else
              type="button"
              class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1 text-[11px] font-semibold text-white shadow-sm shadow-emerald-600/25 transition hover:bg-emerald-500"
              @click="acceptProposal"
            >
              <i class="fa-solid fa-check text-[10px]"></i>
              <span>Terima Semua</span>
            </button>
          </template>
          <template v-if="state.proposal.value.source !== 'harness' || state.proposal.value.canReject">
            <button
              type="button"
              class="inline-flex items-center gap-1.5 rounded-lg border border-rose-500/40 bg-rose-950/40 px-2.5 py-1 text-[11px] font-medium text-rose-200 transition hover:bg-rose-900/50"
              @click="rejectProposal"
            >
              <i class="fa-solid fa-xmark text-[10px]"></i>
              <span>Tolak Semua</span>
            </button>
          </template>
          <span
            v-if="state.proposal.value.source === 'harness' && !state.proposal.value.canAccept && !state.proposal.value.canReject"
            class="text-[11px] text-indigo-300 font-medium px-2"
          >
            Menunggu selesai…
          </span>
          <button
            type="button"
            title="Tutup pratinjau"
            class="ml-0.5 rounded p-1 text-slate-400 hover:bg-slate-800 hover:text-slate-200"
            @click="dismissProposalPreview"
          >
            <i class="fa-solid fa-xmark text-xs"></i>
          </button>
        </div>
      </div>

      <!-- Switcher multi-file jika agent mengubah >1 file -->
      <div v-if="state.proposals.value.length > 1" class="flex items-center gap-1.5 overflow-x-auto pt-0.5">
        <button
          v-for="file in state.proposals.value"
          :key="file.path"
          type="button"
          class="inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 font-mono text-[10px] transition shrink-0"
          :class="state.proposal.value?.path === file.path
            ? 'border-indigo-500/50 bg-indigo-500/20 text-indigo-200'
            : 'border-slate-700/80 bg-slate-900/80 text-slate-400 hover:text-slate-200'"
          @click="state.proposal.value = file"
        >
          <span>{{ file.path }}</span>
          <span :class="file.isNew ? 'text-emerald-400' : 'text-amber-400'">{{ file.isNew ? '+' : 'M' }}</span>
        </button>
      </div>
    </div>

    <!-- Breadcrumbs -->
    <div v-if="!state.proposal.value" class="h-8 bg-[#0d1220] border-b border-slate-800/60 px-4 flex items-center justify-between text-xs text-slate-400 shrink-0">
      <!-- ... existing breadcrumbs code ... -->
      <div class="flex items-center gap-2">
        <i class="fa-regular fa-file-code text-indigo-400"></i>
        <span class="font-mono text-slate-300 text-xs">{{ activeTab?.path || 'No file selected' }}</span>
        <span v-if="activeTab?.isDirty" class="w-2 h-2 rounded-full bg-amber-400"></span>
      </div>
      <div class="flex items-center gap-3 text-[11px]">
        <span class="px-1.5 py-0.5 rounded bg-slate-800 text-slate-400 uppercase font-mono text-[10px]">
          {{ (activeTab?.extension || 'txt').toUpperCase() }}
        </span>
        <span class="font-mono text-slate-500">{{ cursorPos }}</span>
      </div>
    </div>

    <!-- Editor Work Area -->
    <div class="flex-1 relative overflow-hidden flex flex-col bg-[#0c101c]">
      <div class="flex-1 relative h-full overflow-hidden">
        <!-- Mode Per Blok (Accept / Reject per urutan baris kode) -->
        <div
          v-if="state.proposal.value && proposalViewMode === 'hunks'"
          class="h-full w-full overflow-auto bg-[#0b0f1a] font-mono text-xs leading-5 select-text"
        >
          <div v-if="!activeSegments.length" class="p-6 text-center text-slate-500">
            Tidak ada perbedaan baris yang terdeteksi.
          </div>
          <template v-for="seg in activeSegments" :key="seg.id">
            <!-- Baris tidak berubah (dengan lipatan otomatis bila > 10 baris) -->
            <template v-if="seg.kind === 'equal'">
              <template v-if="seg.lines.length <= 10 || expandedEquals[seg.id]">
                <div
                  v-for="(line, i) in seg.lines"
                  :key="seg.id + '-' + i"
                  class="flex hover:bg-slate-900/60"
                >
                  <span class="w-12 shrink-0 select-none border-r border-slate-800/80 pr-2 text-right text-[11px] text-slate-600">
                    {{ seg.oldStart + i }}
                  </span>
                  <span class="w-5 shrink-0 select-none text-center text-slate-700">&nbsp;</span>
                  <span class="flex-1 whitespace-pre pr-4 text-slate-400">{{ line }}</span>
                </div>
              </template>
              <template v-else>
                <div
                  v-for="(line, i) in seg.lines.slice(0, 3)"
                  :key="seg.id + '-head-' + i"
                  class="flex hover:bg-slate-900/60"
                >
                  <span class="w-12 shrink-0 select-none border-r border-slate-800/80 pr-2 text-right text-[11px] text-slate-600">
                    {{ seg.oldStart + i }}
                  </span>
                  <span class="w-5 shrink-0 select-none text-center text-slate-700">&nbsp;</span>
                  <span class="flex-1 whitespace-pre pr-4 text-slate-400">{{ line }}</span>
                </div>
                <button
                  type="button"
                  class="flex w-full items-center justify-center gap-2 border-y border-slate-800/70 bg-slate-900/50 py-1 text-[10px] text-slate-400 transition hover:bg-slate-800/70 hover:text-indigo-300"
                  @click="expandedEquals[seg.id] = true"
                >
                  <i class="fa-solid fa-ellipsis text-[9px]"></i>
                  <span>Tampilkan {{ seg.lines.length - 6 }} baris tidak berubah (baris {{ seg.oldStart + 3 }}–{{ seg.oldEnd - 3 }})</span>
                </button>
                <div
                  v-for="(line, i) in seg.lines.slice(-3)"
                  :key="seg.id + '-tail-' + i"
                  class="flex hover:bg-slate-900/60"
                >
                  <span class="w-12 shrink-0 select-none border-r border-slate-800/80 pr-2 text-right text-[11px] text-slate-600">
                    {{ seg.oldEnd - 2 + i }}
                  </span>
                  <span class="w-5 shrink-0 select-none text-center text-slate-700">&nbsp;</span>
                  <span class="flex-1 whitespace-pre pr-4 text-slate-400">{{ line }}</span>
                </div>
              </template>
            </template>

            <!-- Blok Perubahan (Hunk) dengan tombol Accept / Reject per blok -->
            <div
              v-else
              class="my-2 mx-2 overflow-hidden rounded-lg border"
              :class="
                getHunkDecision(state.proposal.value.path, seg.id) === 'accepted'
                  ? 'border-emerald-500/40 bg-emerald-950/10'
                  : getHunkDecision(state.proposal.value.path, seg.id) === 'rejected'
                    ? 'border-slate-700/80 bg-slate-900/40 opacity-80'
                    : 'border-indigo-500/40 bg-[#0d1424]'
              "
            >
              <!-- Header Kontrol Per Blok -->
              <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800/90 bg-[#0f172a] px-3 py-1.5 font-sans text-[11px]">
                <div class="flex items-center gap-2">
                  <span class="rounded bg-indigo-500/20 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-300">
                    Blok #{{ seg.index }}
                  </span>
                  <span class="font-medium text-slate-200">{{ formatHunkRange(seg) }}</span>
                  <span class="font-mono text-[10px]">
                    <span v-if="seg.added.length" class="text-emerald-400">+{{ seg.added.length }}</span>
                    <span v-if="seg.added.length && seg.removed.length" class="mx-1 text-slate-600">/</span>
                    <span v-if="seg.removed.length" class="text-rose-400">-{{ seg.removed.length }}</span>
                  </span>
                </div>

                <div class="flex items-center gap-1.5">
                  <template v-if="getHunkDecision(state.proposal.value.path, seg.id) === 'pending'">
                    <button
                      type="button"
                      class="inline-flex items-center gap-1 rounded-md bg-emerald-600 px-2.5 py-0.5 text-[11px] font-semibold text-white transition hover:bg-emerald-500"
                      @click="setHunkDecision(state.proposal.value.path, seg.id, 'accepted')"
                    >
                      <i class="fa-solid fa-check text-[9px]"></i>
                      <span>Terima</span>
                    </button>
                    <button
                      type="button"
                      class="inline-flex items-center gap-1 rounded-md border border-rose-500/40 bg-rose-950/50 px-2.5 py-0.5 text-[11px] font-medium text-rose-200 transition hover:bg-rose-900/60"
                      @click="setHunkDecision(state.proposal.value.path, seg.id, 'rejected')"
                    >
                      <i class="fa-solid fa-xmark text-[9px]"></i>
                      <span>Tolak</span>
                    </button>
                  </template>
                  <template v-else>
                    <span
                      class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[10px] font-semibold"
                      :class="
                        getHunkDecision(state.proposal.value.path, seg.id) === 'accepted'
                          ? 'bg-emerald-500/15 text-emerald-300'
                          : 'bg-slate-800 text-slate-400'
                      "
                    >
                      <i :class="getHunkDecision(state.proposal.value.path, seg.id) === 'accepted' ? 'fa-solid fa-check' : 'fa-solid fa-ban'"></i>
                      <span>{{ getHunkDecision(state.proposal.value.path, seg.id) === 'accepted' ? 'Diterima' : 'Ditolak (pakai asli)' }}</span>
                    </span>
                    <button
                      type="button"
                      class="rounded border border-slate-700 px-2 py-0.5 text-[10px] text-slate-400 transition hover:bg-slate-800 hover:text-slate-200"
                      @click="setHunkDecision(state.proposal.value.path, seg.id, 'pending')"
                    >
                      Undo
                    </button>
                  </template>
                </div>
              </div>

              <!-- Baris Dihapus (tampil saat pending atau rejected) -->
              <template v-if="getHunkDecision(state.proposal.value.path, seg.id) !== 'accepted'">
                <div
                  v-for="(line, i) in seg.removed"
                  :key="seg.id + '-del-' + i"
                  class="flex"
                  :class="getHunkDecision(state.proposal.value.path, seg.id) === 'rejected' ? 'bg-slate-900/30 text-slate-300' : 'diff-line-del'"
                >
                  <span class="w-10 shrink-0 select-none border-r border-slate-800/70 pr-2 text-right text-[11px] opacity-60">
                    {{ seg.oldStart + i }}
                  </span>
                  <span class="w-5 shrink-0 select-none text-center font-bold">
                    {{ getHunkDecision(state.proposal.value.path, seg.id) === 'rejected' ? ' ' : '-' }}
                  </span>
                  <span class="flex-1 whitespace-pre pr-4">{{ line }}</span>
                </div>
              </template>

              <!-- Baris Ditambahkan (tampil saat pending atau accepted) -->
              <template v-if="getHunkDecision(state.proposal.value.path, seg.id) !== 'rejected'">
                <div
                  v-for="(line, i) in seg.added"
                  :key="seg.id + '-add-' + i"
                  class="flex diff-line-add"
                >
                  <span class="w-10 shrink-0 select-none border-r border-slate-800/70 pr-2 text-right text-[11px] opacity-60">
                    {{ seg.newStart + i }}
                  </span>
                  <span class="w-5 shrink-0 select-none text-center font-bold">+</span>
                  <span class="flex-1 whitespace-pre pr-4">{{ line }}</span>
                </div>
              </template>
            </div>
          </template>
        </div>
        <component
          v-else-if="state.proposal.value && proposalViewMode === 'diff' && DiffEditorInlineComponent"
          :is="DiffEditorInlineComponent"
          :key="'proposal-diff:' + state.proposal.value.path"
          :original="state.proposal.value.before ?? ''"
          :value="state.proposal.value.code"
          :language="state.proposal.value.language"
          :theme="currentTheme"
          :options="{ readOnly: true, renderSideBySide: true, automaticLayout: true, minimap: { enabled: false } }"
          class="h-full w-full"
          @editorWillMount="handleEditorWillMount"
          @editorDidMount="handleProposalEditorMount"
        />
        <component
          v-else-if="state.proposal.value && CodeEditorComponent"
          :is="CodeEditorComponent"
          :key="'proposal:' + state.proposal.value.path"
          :value="state.proposal.value.code"
          :language="state.proposal.value.language"
          :theme="currentTheme"
          :options="{ readOnly: true, automaticLayout: true, minimap: { enabled: false } }"
          class="h-full w-full"
          @editorWillMount="handleEditorWillMount"
          @editorDidMount="handleProposalEditorMount"
        />
        <component
          :is="CodeEditorComponent"
          v-else-if="activeTab && CodeEditorComponent"
          :key="`${activeTab.path}::${editorLanguage}`"
          ref="editorRef"
          v-model:value="code"
          :language="editorLanguage"
          :theme="currentTheme"
          :options="{ minimap: { enabled: false }, automaticLayout: true }"
          class="h-full w-full"
          @cursorPositionChange="updateCursor"
          @editorWillMount="handleEditorWillMount"
          @editorDidMount="handleEditorMount"
        />
      </div>

      <!-- Mount the Native Monaco Diff Viewer Overlay -->
      <DiffViewer
        :visible="diffOpen"
        :original-code="diffOriginal"
        :modified-code="diffModified"
        :language="diffLanguage"
        :target-path="diffTargetPath"
        :is-new-file="diffIsNewFile"
        @close="closeDiff"
        @apply="applyDiff"
      />

      <!-- Terminal Drawer -->
      <TerminalDrawer />

      <!-- Status Bar -->
      <div class="h-6 bg-[#090d16] border-t border-slate-800/80 px-3 flex items-center justify-between gap-2 overflow-hidden text-[11px] text-slate-500 shrink-0">
        <div class="flex items-center gap-2.5 min-w-0 overflow-hidden">
          <button
            v-if="state.gitBranch.value"
            type="button"
            title="Buka panel Git (Ctrl+Shift+G)"
            class="flex items-center gap-1 text-indigo-300 hover:text-indigo-200 transition shrink-0"
            @click="state.openSidebarTab('git')"
          >
            <i class="fa-solid fa-code-branch text-[10px]"></i>
            <span class="font-mono text-[10px] max-w-[90px] truncate">{{ state.gitBranch.value }}</span>
            <span v-if="state.gitChangedCount.value > 0" class="text-amber-400 font-mono text-[10px]">*{{ state.gitChangedCount.value }}</span>
          </button>
          <span v-if="state.gitBranch.value" class="text-slate-700 shrink-0">|</span>
          <button
            type="button"
            title="Lihat masalah linter"
            class="flex items-center gap-2 hover:text-slate-200 transition shrink-0"
            @click="openProblemsTab"
          >
            <span class="flex items-center gap-1" :class="errorCount > 0 ? 'text-rose-400' : 'text-slate-500'">
              <i class="fa-regular fa-circle-xmark text-[10px]"></i>
              <span class="font-mono text-[10px]">{{ errorCount }}</span>
            </span>
            <span class="flex items-center gap-1" :class="warningCount > 0 ? 'text-amber-400' : 'text-slate-500'">
              <i class="fa-solid fa-triangle-exclamation text-[10px]"></i>
              <span class="font-mono text-[10px]">{{ warningCount }}</span>
            </span>
            <i v-if="state.isLinting.value" class="fa-solid fa-circle-notch fa-spin text-[9px] text-indigo-400"></i>
          </button>
          <span class="text-slate-700 shrink-0">|</span>
          <span class="flex items-center gap-1.5 text-emerald-400 min-w-0 truncate">
            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 shrink-0"></span>
            <span class="truncate">{{ state.agentStatusLabel.value }}</span>
          </span>
          <span class="text-slate-700 hidden lg:inline shrink-0">|</span>
          <span class="text-slate-400 truncate hidden lg:inline">{{ state.statusMessage.value }}</span>
        </div>
        <div class="flex items-center gap-2.5 font-mono text-[10px] shrink-0">
          <span class="hidden sm:inline">{{ charCount }} karakter</span>
          <span>UTF-8</span>
        </div>
      </div>
    </div>
  </main>
</template>
