// Fitur: Halaman IDE dan navigasi
// connect with ../components/agent-ide/ChatPanel.vue, ../components/agent-ide/CreateModal.vue, ../components/agent-ide/EditorPane.vue
// connect with ../components/agent-ide/FileDropZone.vue, ../components/agent-ide/GitPanel.vue, ../components/agent-ide/HeaderNav.vue
// connect with ../components/agent-ide/SettingsModal.vue, ../components/agent-ide/SidebarExplorer.vue, ../components/agent-ide/TerminalDrawer.vue
// connect with ../components/agent-ide/ToastStack.vue, ../pages/AgentIdeApp.vue
import { nextTick, reactive, ref } from 'vue';

export interface OpenTab {
  path: string;
  filename: string;
  content: string;
  extension: string;
  isDirty: boolean;
}

export interface Toast {
  id: number;
  message: string;
  isError: boolean;
}

export interface KernelInfo {
  available: boolean;
  version: string;
}

export interface KernelsResponse {
  python?: KernelInfo;
  php?: KernelInfo;
  node?: KernelInfo;
}

export interface EditorProposal {
  path: string;
  code: string;
  before?: string | null;
  isNew?: boolean;
  language: string;
  source?: 'harness' | 'chat';
  runId?: number;
  runStatus?: string;
  canAccept?: boolean;
  canReject?: boolean;
}

export interface LintDiagnostic {
  file: string;
  line: number;
  column: number;
  endLine?: number;
  endColumn?: number;
  severity: 'error' | 'warning';
  source: 'phpstan' | 'php' | 'eslint' | 'stylelint' | 'htmlhint' | 'python';
  rule: string;
  message: string;
}

export interface LinterToolStatus {
  available: boolean;
  label: string;
  extensions: string[];
}

function readBoolStorage(key: string, fallback: boolean): boolean {
  if (typeof localStorage === 'undefined') return fallback;
  try {
    const raw = localStorage.getItem(key);
    if (raw === null) return fallback;
    return raw !== '0' && raw !== 'false';
  } catch {
    return fallback;
  }
}

function writeBoolStorage(key: string, value: boolean) {
  if (typeof localStorage === 'undefined') return;
  try {
    localStorage.setItem(key, value ? '1' : '0');
  } catch {
    // ignore storage quota/privacy restrictions
  }
}

function triggerLayoutResize() {
  if (typeof window === 'undefined') return;
  nextTick(() => {
    window.dispatchEvent(new Event('resize'));
  });
}

export function useIdeState() {
  const openTabs = reactive<OpenTab[]>([]);
  const activeTabPath = ref<string | null>(null);
  const targetDirectory = ref('');
  const workspaceName = ref('PBKK-FP');
  const projectTree = ref<any[]>([]);
  const lastGeneratedCode = ref('');
  const proposal = ref<EditorProposal | null>(null);
  const proposals = ref<EditorProposal[]>([]);
  const lastGeneratedTarget = ref('');
  const statusMessage = ref('Project ready');
  const agentStatusLabel = ref('Agent Engine Ready');
  const kernels = ref<KernelsResponse>({});
  const toasts = ref<Toast[]>([]);

  // Toggleable UI panels (Explorer/Git sidebar & Coding Agent chat panel)
  const isExplorerOpen = ref(readBoolStorage('ide.panel.explorer', true));
  const isChatOpen = ref(readBoolStorage('ide.panel.chat', true));
  const sidebarTab = ref<'explorer' | 'search' | 'git'>('explorer');

  // Git summary state (shared across HeaderNav, SidebarExplorer, Status Bar)
  const gitBranch = ref('');
  const gitChangedCount = ref(0);
  const gitInitialized = ref(false);

  // Linter diagnostics state (shared across EditorPane Monaco markers & TerminalDrawer Problems tab)
  const diagnostics = ref<LintDiagnostic[]>([]);
  const isLinting = ref(false);
  const linterTools = ref<Record<string, LinterToolStatus>>({});

  function closeDeletedTabs(path: string, isDirectory: boolean) {
    const matchesDeletedPath = (tabPath: string) =>
      tabPath === path || (isDirectory && tabPath.startsWith(`${path}/`));
    const activeTabWasDeleted =
      activeTabPath.value !== null && matchesDeletedPath(activeTabPath.value);

    for (let index = openTabs.length - 1; index >= 0; index--) {
      if (matchesDeletedPath(openTabs[index].path)) openTabs.splice(index, 1);
    }

    if (activeTabWasDeleted) activeTabPath.value = openTabs.at(-1)?.path ?? null;
  }

  function setExplorerOpen(open: boolean) {
    isExplorerOpen.value = open;
    writeBoolStorage('ide.panel.explorer', open);
    triggerLayoutResize();
  }

  function toggleExplorer() {
    setExplorerOpen(!isExplorerOpen.value);
  }

  function setChatOpen(open: boolean) {
    isChatOpen.value = open;
    writeBoolStorage('ide.panel.chat', open);
    triggerLayoutResize();
  }

  function toggleChat() {
    setChatOpen(!isChatOpen.value);
  }

  function openSidebarTab(tab: 'explorer' | 'search' | 'git') {
    if (isExplorerOpen.value && sidebarTab.value === tab) {
      setExplorerOpen(false);
      return;
    }
    sidebarTab.value = tab;
    if (!isExplorerOpen.value) {
      setExplorerOpen(true);
    }
  }

  let toastSeq = 0;
  function pushToast(message: string, isError = false) {
    const id = ++toastSeq;
    toasts.value.push({ id, message, isError });
    setTimeout(() => {
      toasts.value = toasts.value.filter(t => t.id !== id);
    }, 3500);
  }

  return {
    openTabs,
    activeTabPath,
    targetDirectory,
    workspaceName,
    projectTree,
    lastGeneratedCode,
    proposal,
    proposals,
    lastGeneratedTarget,
    statusMessage,
    agentStatusLabel,
    kernels,
    toasts,
    isExplorerOpen,
    isChatOpen,
    sidebarTab,
    gitBranch,
    gitChangedCount,
    gitInitialized,
    diagnostics,
    isLinting,
    linterTools,
    setExplorerOpen,
    toggleExplorer,
    setChatOpen,
    toggleChat,
    openSidebarTab,
    closeDeletedTabs,
    pushToast,
  };
}
