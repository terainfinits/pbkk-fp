// Fitur: Halaman IDE dan navigasi
// connect with ../../../routes/web.php, ../components/agent-ide/ChatPanel.vue, ../components/agent-ide/CreateModal.vue
// connect with ../components/agent-ide/EditorPane.vue, ../components/agent-ide/FileDropZone.vue, ../components/agent-ide/GitPanel.vue
// connect with ../components/agent-ide/HeaderNav.vue, ../components/agent-ide/SidebarExplorer.vue, ../components/agent-ide/TerminalDrawer.vue, ../pages/AgentIdeApp.vue
// Centralized API client. Replaces all the inline `fetch(...)` calls in the Blade file.

import type { LintDiagnostic, LinterToolStatus } from './useIdeState';

export interface IdeRoutes {
  tree: string;
  fileRead: string;
  fileSave: string;
  fileCreate: string;
  fileDelete: string;
  fileRename: string;
  fileUpload: string;
  kernels: string;
  codeRun: string;
  agentPrompt: string;
  agentStream?: string;
  agentTest?: string;
  fileSearch?: string;
  projectDownload?: string;
  compare?: string;
  chats?: string;
  terminalExecute: string;
  terminalSession: string;
  gitStatus?: string;
  gitInit?: string;
  gitStage?: string;
  gitUnstage?: string;
  gitDiscard?: string;
  gitCommit?: string;
  gitDiff?: string;
  gitBranch?: string;
  lintFile?: string;
  lintProject?: string;
  lintTools?: string;
}

export const defaultRoutes: IdeRoutes = {
  tree: '/ide/api/tree',
  fileRead: '/ide/api/file/read',
  fileSave: '/ide/api/file/save',
  fileCreate: '/ide/api/file/create',
  fileDelete: '/ide/api/file/delete',
  fileRename: '/ide/api/file/rename',
  fileUpload: '/ide/api/file/upload',
  kernels: '/ide/api/kernels',
  codeRun: '/ide/api/code/run',
  agentPrompt: '/ide/api/agent/prompt',
  agentStream: '/ide/api/agent/stream',
  agentTest: '/ide/api/agent/test-connection',
  fileSearch: '/ide/api/file/search',
  projectDownload: '/ide/api/project/download',
  compare: '/ide/api/compare',
  chats: '/ide/api/chats',
  terminalExecute: '/ide/api/terminal/execute',
  terminalSession: '/ide/api/terminal/session',
  gitStatus: '/ide/api/git/status',
  gitInit: '/ide/api/git/init',
  gitStage: '/ide/api/git/stage',
  gitUnstage: '/ide/api/git/unstage',
  gitDiscard: '/ide/api/git/discard',
  gitCommit: '/ide/api/git/commit',
  gitDiff: '/ide/api/git/diff',
  gitBranch: '/ide/api/git/branch',
  lintFile: '/ide/api/lint/file',
  lintProject: '/ide/api/lint/project',
  lintTools: '/ide/api/lint/tools',
};

export interface GitFileChange {
  path: string;
  status: string;
  staged: boolean;
  unstaged: boolean;
  untracked: boolean;
}

export interface GitCommitInfo {
  hash: string;
  shortHash: string;
  author: string;
  date: string;
  relativeDate: string;
  message: string;
}

export interface GitStatusResponse {
  success: boolean;
  initialized: boolean;
  branch: string;
  branches: string[];
  hasHead: boolean;
  isClean: boolean;
  changes: GitFileChange[];
  commits: GitCommitInfo[];
  error?: string;
}

export interface GitDiffResponse {
  success: boolean;
  path: string;
  before: string;
  after: string;
  language: string;
  isNew: boolean;
  error?: string;
}

export type CompareCheckStatus = 'pass' | 'fail' | 'skipped';

export interface CompareCheck {
  id: 'lint' | 'run';
  label: string;
  status: CompareCheckStatus;
  detail: string;
}

export interface CompareCriterionScore {
  score: number;
  weight: number;
  evidence: string;
}

/** One model's answer in a saved comparison, with its checks and scores. */
export interface CompareAnswer {
  key: string;
  provider: string;
  model: string;
  status: 'pending' | 'done' | 'error';
  text: string | null;
  error: string | null;
  latencyMs: number | null;
  usage: { input: number | null; output: number | null };
  costUsd: number | null;
  checkable: boolean;
  checks: CompareCheck[] | null;
  checksScore: number | null;
  judgeScore: number | null;
  /** Final quality score out of 100: the judge's score, blended with the code checks when there are any. */
  score: number | null;
  rank: number | null;
  lowConfidence: boolean;
  criteria: Record<string, CompareCriterionScore> | null;
  summary: string | null;
}

export interface CompareJudgeInfo {
  provider: string;
  model: string;
  passes: number;
  error: string | null;
}

export interface Comparison {
  id: number;
  prompt: string;
  createdAt: string | null;
  preset: string | null;
  weights: Record<string, number> | null;
  judges: CompareJudgeInfo[];
  judgedAt: string | null;
  bestId: string | null;
  userPickKey: string | null;
  agrees: boolean | null;
  answers: CompareAnswer[];
}

export interface CompareHistoryItem {
  id: number;
  prompt: string;
  createdAt: string | null;
  models: string[];
  answered: number;
  best: { key: string; model: string; score: number | null } | null;
  userPickKey: string | null;
  agrees: boolean | null;
}

export interface CompareModelStats {
  key: string;
  provider: string;
  model: string;
  runs: number;
  answered: number;
  scored: number;
  avgScore: number | null;
  avgLatencyMs: number | null;
  totalCostUsd: number | null;
  judgeWins: number;
  userPicks: number;
}

export interface CompareStats {
  totals: {
    comparisons: number;
    judged: number;
    voted: number;
    agreed: number;
    agreementRate: number | null;
  };
  models: CompareModelStats[];
}

export interface CompareJudgeTarget {
  provider: string;
  model: string;
  apiKey: string;
}

export interface CompareJudgePayload {
  preset: string;
  weights?: Record<string, number>;
  judge: CompareJudgeTarget;
  secondJudge?: CompareJudgeTarget | null;
}

type Ok<T> = T & { success: boolean; error?: string };

export interface LintResponse {
  success: boolean;
  diagnostics: LintDiagnostic[];
  tools?: Record<string, LinterToolStatus>;
  error?: string;
}

export interface ProviderProbeResponse {
  success: boolean;
  category: 'ok' | 'auth' | 'model_missing' | 'network' | 'provider';
  httpStatus: number | null;
  message: string;
  models: string[];
  latencyMs: number;
  error?: string;
}

export interface SearchMatch {
  path: string;
  line: number;
  column: number;
  preview: string;
  matchLength: number;
}

export interface SearchResponse {
  success: boolean;
  matches: SearchMatch[];
  filesSearched: number;
  truncated: boolean;
  error?: string;
}

function csrf(): string {
  if (typeof document === 'undefined') return '';
  return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';
}

async function post<T = any>(url: string, body: unknown): Promise<T> {
  const res = await fetch(url, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrf(),
      'Accept': 'application/json',
    },
    body: JSON.stringify(body),
  });
  const ct = res.headers.get('content-type') || '';
  if (ct.includes('application/json')) {
    const data = await res.json();
    if (!res.ok) {
      return { ...data, success: false, error: res.status === 419
        ? 'Sesi berakhir. Muat ulang halaman lalu coba kembali.'
        : data.error || data.message || `HTTP ${res.status}` } as T;
    }
    return data;
  }
  const text = await res.text();
  return { success: false, error: text || `HTTP ${res.status}` } as T;
}

async function del<T = any>(url: string): Promise<T> {
  const res = await fetch(url, {
    method: 'DELETE',
    headers: {
      'X-CSRF-TOKEN': csrf(),
      'Accept': 'application/json',
    },
  });
  const ct = res.headers.get('content-type') || '';
  if (ct.includes('application/json')) return res.json();
  const text = await res.text();
  return { success: false, error: text || `HTTP ${res.status}` } as T;
}

async function get<T = any>(url: string): Promise<T> {
  const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
  const ct = res.headers.get('content-type') || '';
  if (ct.includes('application/json')) {
    const data = await res.json();
    if (!res.ok) {
      return { ...data, success: false, error: data.error || data.message || `HTTP ${res.status}` } as T;
    }
    return data;
  }
  const text = await res.text();
  return { success: false, error: text || `HTTP ${res.status}` } as T;
}

export function createIdeApi(routes: IdeRoutes, project = 'ide') {
  const chatsEndpoint = routes.chats || '/ide/api/chats';
  const compareBase = routes.compare || defaultRoutes.compare!;
  const scope = (url: string) => url + (url.includes('?') ? '&' : '?') + 'project=' + encodeURIComponent(project);
  return {
    routes,
    fetchTree: () => get(scope(routes.tree)),
    readFile: (path: string) => post(scope(routes.fileRead), { path }),
    saveFile: (path: string, content: string) => post(scope(routes.fileSave), { path, content }),
    createFile: (path: string, type: 'file' | 'directory', content = '') =>
      post(scope(routes.fileCreate), { path, type, content }),
    renameFile: (path: string, newName: string) =>
      post(scope(routes.fileRename), { path, newName }),
    uploadFile: (file: File, targetDirectory: string) => {
      const formData = new FormData();
      formData.append('upload', file);
      formData.append('targetDirectory', targetDirectory || '');
      return fetch(scope(routes.fileUpload), {
        method: 'POST',
        headers: {
          'X-CSRF-TOKEN': csrf(),
          'Accept': 'application/json',
        },
        body: formData,
      }).then(async (res) => {
        const ct = res.headers.get('content-type') || '';
        if (ct.includes('application/json')) {
          const data = await res.json();
          return { success: data.success ?? false, error: data.error ?? `HTTP ${res.status}` };
        }
        const status = res.status;
        const concise = status === 413 ? 'File terlalu besar (batas upload terlampaui).'
          : status === 419 ? 'Sesi berakhir / CSRF mismatch.'
          : status === 400 ? 'Permintaan tidak valid.'
          : status === 401 ? 'Belum terautentikasi.'
          : status === 0 ? 'Tidak ada koneksi ke server.'
          : `HTTP ${status}`;
        return { success: false, error: concise };
      });
    },
    deleteFile: (path: string) => post(scope(routes.fileDelete), { path }),
    fetchKernels: () => get(scope(routes.kernels)),
    runCode: (code: string, language: string, path = '') =>
      post(scope(routes.codeRun), { code, language, path }),
    agentPrompt: (payload: {
      provider: string;
      model: string;
      apiKey: string;
      prompt: string;
      targetDirectory: string;
      targetFile: string;
      currentCode: string;
      sessionId?: number | null;
    }) => post(scope(routes.agentPrompt), payload),
    testProviderConnection: (provider: string, apiKey: string, model?: string) =>
      post<ProviderProbeResponse>(scope(routes.agentTest || defaultRoutes.agentTest!), { provider, apiKey, model }),
    agentStreamUrl: () => scope(routes.agentStream || defaultRoutes.agentStream!),
    searchFiles: (query: string, options?: { caseSensitive?: boolean; regex?: boolean }) =>
      post<SearchResponse>(scope(routes.fileSearch || defaultRoutes.fileSearch!), {
        query,
        caseSensitive: options?.caseSensitive ?? false,
        regex: options?.regex ?? false,
      }),
    projectDownloadUrl: () => scope(routes.projectDownload || defaultRoutes.projectDownload!),
    // Compare mode: one prompt, several models, saved for history and stats.
    compareCreate: (prompt: string, models: { provider: string; model: string }[]) =>
      post<Ok<{ comparison?: Comparison }>>(scope(compareBase), { prompt, models }),
    compareRun: (id: number, key: string, apiKey: string) =>
      post<Ok<{ answer?: CompareAnswer }>>(scope(`${compareBase}/${id}/run`), { key, apiKey }),
    compareCheck: (id: number, key: string) =>
      post<Ok<{ answer?: CompareAnswer }>>(scope(`${compareBase}/${id}/check`), { key }),
    compareJudge: (id: number, payload: CompareJudgePayload) =>
      post<Ok<{ comparison?: Comparison; judges?: CompareJudgeInfo[] }>>(scope(`${compareBase}/${id}/judge`), payload),
    compareVote: (id: number, key: string | null) =>
      post<Ok<{ userPickKey?: string | null; agrees?: boolean | null }>>(scope(`${compareBase}/${id}/vote`), { key }),
    compareHistory: () => get<Ok<{ comparisons?: CompareHistoryItem[] }>>(scope(compareBase)),
    compareShow: (id: number) => get<Ok<{ comparison?: Comparison }>>(scope(`${compareBase}/${id}`)),
    compareDelete: (id: number) => del<Ok<object>>(scope(`${compareBase}/${id}`)),
    compareStats: () => get<Ok<Partial<CompareStats>>>(scope(`${compareBase}/stats`)),
    fetchChatSessions: (search = '') =>
      get(scope(`${chatsEndpoint}${search ? `?search=${encodeURIComponent(search)}` : ''}`)),
    createChatSession: (title?: string, provider?: string, model?: string) =>
      post(scope(chatsEndpoint), { title, provider, model }),
    fetchChatSession: (id: number) => get(scope(`${chatsEndpoint}/${id}`)),
    exportChatUrl: (id: number) => scope(`${chatsEndpoint}/${id}/export`),
    deleteChatSession: (id: number) => del(scope(`${chatsEndpoint}/${id}`)),
    terminalExecute: (command: string, cwd = '') =>
      post(scope(routes.terminalExecute), { command, cwd }),
    createTerminalSession: () =>
      post<TerminalSessionResponse>(scope(routes.terminalSession), {}),

    // Interactive Git API
    gitStatus: () => get<GitStatusResponse>(scope(routes.gitStatus || defaultRoutes.gitStatus!)),
    gitInit: () => post<GitStatusResponse>(scope(routes.gitInit || defaultRoutes.gitInit!), {}),
    gitStage: (payload: { path?: string; all?: boolean }) =>
      post<GitStatusResponse>(scope(routes.gitStage || defaultRoutes.gitStage!), payload),
    gitUnstage: (payload: { path?: string; all?: boolean }) =>
      post<GitStatusResponse>(scope(routes.gitUnstage || defaultRoutes.gitUnstage!), payload),
    gitDiscard: (path: string) =>
      post<GitStatusResponse>(scope(routes.gitDiscard || defaultRoutes.gitDiscard!), { path }),
    gitCommit: (message: string, stageAll = false) =>
      post<GitStatusResponse & { hash?: string }>(scope(routes.gitCommit || defaultRoutes.gitCommit!), { message, stageAll }),
    gitDiff: (path: string, staged = false) =>
      post<GitDiffResponse>(scope(routes.gitDiff || defaultRoutes.gitDiff!), { path, staged }),
    gitBranch: (action: 'checkout' | 'create', branch: string) =>
      post<GitStatusResponse>(scope(routes.gitBranch || defaultRoutes.gitBranch!), { action, branch }),

    // Code Linter API
    lintFile: (path: string, content?: string) =>
      post<LintResponse>(scope(routes.lintFile || defaultRoutes.lintFile!), content !== undefined ? { path, content } : { path }),
    lintProject: () =>
      post<LintResponse>(scope(routes.lintProject || defaultRoutes.lintProject!), {}),
    lintTools: () =>
      get<{ success: boolean; tools: Record<string, LinterToolStatus> }>(scope(routes.lintTools || defaultRoutes.lintTools!)),
  };
}

export interface TerminalSessionResponse {
  session_id: string;
  ticket: string;
  ws_url: string;
  expires_in: number;
}

export type IdeApi = ReturnType<typeof createIdeApi>;
