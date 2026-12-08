<!-- Fitur: Harness tugas coding
connect with ../../../../app/Console/Commands/RegisterWorkspace.php, ../../../../routes/harness.php, ../../pages/AgentIdeApp.vue
connect with ./DiffViewer.vue -->
<script setup lang="ts">
import { computed, inject, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import DiffViewer from './DiffViewer.vue';
import type { EditorProposal, useIdeState } from '@/composables/useIdeState';

const props = defineProps<{
    hasDirty: boolean;
    saveDirty: () => Promise<void>;
    project: {
        id: string;
        name: string;
        workspace: number | null;
        reason: string | null;
    };
}>();
const emit = defineEmits<{ prepared: []; applied: [paths: string[]] }>();
const ide = inject<{ state: ReturnType<typeof useIdeState> } | undefined>('ide', undefined);
const confirmSave = ref(false);
const startOptions = ref<{ provider?: string; model?: string; apiKey?: string }>({});

const providerDisplayNames: Record<string, string> = {
    senopati: 'Senopati',
    gemini: 'Google Gemini',
    gpt: 'OpenAI',
    claude: 'Anthropic Claude',
    deepseek: 'DeepSeek',
    kimi: 'Moonshot Kimi',
    ollama_cloud: 'Ollama',
};

function inferLanguage(path: string): string {
    const ext = path.split('.').pop()?.toLowerCase() || 'plaintext';
    const map: Record<string, string> = {
        js: 'javascript',
        mjs: 'javascript',
        ts: 'typescript',
        tsx: 'typescript',
        jsx: 'javascript',
        py: 'python',
        md: 'markdown',
        yml: 'yaml',
        yaml: 'yaml',
        sh: 'shell',
        html: 'html',
        htm: 'html',
        css: 'css',
        json: 'json',
        php: 'php',
        vue: 'html',
    };
    return map[ext] || ext;
}

type Workspace = { id: number; name: string; latest: number | null };
type RunEvent = {
    id: number;
    kind: string;
    message: string;
    exit_code: number | null;
    time_ms: number | null;
    turn: number | null;
    activity?: string | null;
    duration_ms: number | null;
};
type Change = { path: string; before: string | null; after: string | null };
type Plan = {
    goal: string;
    files: string[];
    steps: string[];
    criteria: { description: string; check: string }[];
};
type Run = {
    id: number;
    status: string;
    phase: string;
    question: string | null;
    stop_reason: string | null;
    plan: Plan | null;
    evidence: { summary: string; evidence: string[] } | null;
    checks: Record<string, { revision: string; exit_code: number }>;
    task: string;
    provider?: string;
    model?: string | null;
    patch: string | null;
    events: RunEvent[];
    changes: Change[];
};
type ToolMeta = {
    icon: string;
    actionLabel: string;
    targetBadge: string | null;
    metaText: string | null;
    subText: string | null;
    command: string | null;
};
type AgentStep = ToolMeta & {
    turn: number;
    state: 'thinking' | 'running_tool' | 'done' | 'error';
    deferredNote: string | null;
    output: string | null;
    startedAtMs: number | null;
    durationMs: number | null;
};

const answer = ref('');
const inspecting = ref<Change>();
const expandedSteps = ref<Record<number, boolean>>({});

const workspaces = ref<Workspace[]>([]);
const selected = ref<number>();
const run = ref<Run>();
const task = ref('');
const error = ref('');
const busy = ref(false);
let timer: ReturnType<typeof setTimeout>;
let generation = 0;
const clock = ref(Date.now());
const ticker = setInterval(() => {
    clock.value = Date.now();
}, 1000);

const showTrace = ref(false);
const traceLabels: Record<string, string> = {
    trace_message: 'Pesan konteks baru',
    trace_instruction: 'Instruksi sistem langkah ini',
    trace_reply: 'Respons JSON model',
    trace_result: 'Output eksekusi tool',
};

const diagnosticEvents = computed(
    () =>
        run.value?.events.filter(
            (e) =>
                !e.kind.startsWith('raw_') &&
                (showTrace.value || !traceLabels[e.kind]),
        ) ?? [],
);
const rawHttpEvents = computed(
    () => run.value?.events.filter((e) => e.kind.startsWith('raw_')) ?? [],
);

const statusLabels: Record<string, string> = {
    queued: 'Dalam antrean',
    running: 'Sedang bekerja',
    cancelling: 'Membatalkan…',
    review: 'Perlu ditinjau',
    verified: 'Siap diterapkan',
    awaiting_input: 'Menunggu konfirmasi',
    conflict: 'Konflik file',
    applied: 'Diterapkan',
    rejected: 'Ditolak',
    cancelled: 'Dibatalkan',
    failed: 'Gagal',
};

function statusDotClass(status: string): string {
    if (['applied', 'verified'].includes(status)) return 'bg-emerald-400';
    if (['running', 'queued', 'cancelling'].includes(status))
        return 'bg-indigo-400 animate-pulse';
    if (['awaiting_input', 'review', 'conflict'].includes(status))
        return 'bg-amber-400';
    if (['failed'].includes(status)) return 'bg-rose-400';
    return 'bg-slate-500';
}

function statusBadgeClass(status: string, isEmptyReview = false): string {
    if (isEmptyReview) return 'border-slate-700 bg-slate-800/80 text-slate-300';
    if (['applied', 'verified'].includes(status))
        return 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300';
    if (['running', 'queued', 'cancelling'].includes(status))
        return 'border-indigo-500/30 bg-indigo-500/15 text-indigo-200';
    if (['awaiting_input', 'review', 'conflict'].includes(status))
        return 'border-amber-500/30 bg-amber-500/15 text-amber-200';
    if (['failed'].includes(status))
        return 'border-rose-500/30 bg-rose-500/15 text-rose-200';
    return 'border-slate-700 bg-slate-800/80 text-slate-400';
}

function parseFallbackLabel(text: string): ToolMeta {
    const line = text.split('\n')[0].trim();
    if (line.startsWith('Membaca ')) {
        const target = line.slice(8).trim() || null;
        return {
            icon: 'fa-regular fa-file-lines',
            actionLabel: 'Membaca file',
            targetBadge: target,
            metaText: null,
            subText: null,
            command: target ? `read ${target}` : 'read',
        };
    }
    if (line.startsWith('Mengedit ')) {
        const target = line.slice(9).trim() || null;
        return {
            icon: 'fa-solid fa-pen-to-square',
            actionLabel: 'Mengedit file',
            targetBadge: target,
            metaText: null,
            subText: null,
            command: target ? `edit ${target}` : 'edit',
        };
    }
    if (line.toLowerCase().includes('patch')) {
        return {
            icon: 'fa-solid fa-file-pen',
            actionLabel: 'Menerapkan patch perubahan',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'git apply --index --whitespace=nowarn',
        };
    }
    if (line.toLowerCase().includes('daftar file')) {
        return {
            icon: 'fa-solid fa-folder-tree',
            actionLabel: 'Memeriksa daftar file proyek',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'git ls-files (tool: list)',
        };
    }
    const searchMatch = line.match(/^Mencari\s+"(.+)"\s+dalam repository$/i);
    if (searchMatch) {
        return {
            icon: 'fa-solid fa-magnifying-glass',
            actionLabel: 'Mencari di repositori',
            targetBadge: `"${searchMatch[1]}"`,
            metaText: null,
            subText: null,
            command: `search "${searchMatch[1]}"`,
        };
    }
    if (line.toLowerCase().includes('mencari')) {
        return {
            icon: 'fa-solid fa-magnifying-glass',
            actionLabel: 'Mencari di repositori',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'search',
        };
    }
    if (
        line.toLowerCase().includes('tes') ||
        line.toLowerCase().includes('test')
    ) {
        return {
            icon: 'fa-solid fa-flask',
            actionLabel: line,
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'docker run --rm <runner-image> (tool: test)',
        };
    }
    if (line.toLowerCase().includes('rencana')) {
        return {
            icon: 'fa-solid fa-list-check',
            actionLabel: 'Menyusun rencana pengerjaan',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'plan',
        };
    }
    if (line.toLowerCase().includes('klarifikasi')) {
        return {
            icon: 'fa-regular fa-circle-question',
            actionLabel: 'Meminta klarifikasi pengguna',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'ask',
        };
    }
    if (
        line.toLowerCase().includes('syarat selesai') ||
        line.toLowerCase().includes('verifikasi')
    ) {
        return {
            icon: 'fa-solid fa-flag-checkered',
            actionLabel: 'Memverifikasi penyelesaian tugas',
            targetBadge: null,
            metaText: null,
            subText: null,
            command: 'finish',
        };
    }
    return {
        icon: 'fa-solid fa-terminal',
        actionLabel: line.slice(0, 120) || 'Menjalankan aksi',
        targetBadge: null,
        metaText: null,
        subText: null,
        command: line.slice(0, 120) || null,
    };
}

function describeToolCall(
    replyRaw: string | undefined,
    startedMsg: string | undefined,
    requestedMsg: string | undefined,
    hasDeferredTest: boolean,
): ToolMeta {
    if (hasDeferredTest && startedMsg) {
        return {
            icon: 'fa-solid fa-flask',
            actionLabel: startedMsg.split('\n')[0].slice(0, 120),
            targetBadge: null,
            metaText: null,
            subText:
                requestedMsg && requestedMsg !== startedMsg
                    ? requestedMsg
                    : null,
            command: 'docker run --rm <runner-image> (baseline test)',
        };
    }
    if (replyRaw) {
        try {
            const parsed = JSON.parse(replyRaw) as Record<string, unknown>;
            const tool = typeof parsed.tool === 'string' ? parsed.tool : '';
            const path = typeof parsed.path === 'string' ? parsed.path : null;
            const progress =
                typeof parsed.progress === 'string' &&
                parsed.progress.trim() !== ''
                    ? parsed.progress.trim()
                    : null;

            switch (tool) {
                case 'read': {
                    const start =
                        typeof parsed.start === 'number' ? parsed.start : 1;
                    const count =
                        typeof parsed.count === 'number' ? parsed.count : 250;
                    const range =
                        typeof parsed.start === 'number'
                            ? `L${start}–${start + count - 1}`
                            : null;
                    return {
                        icon: 'fa-regular fa-file-lines',
                        actionLabel: 'Membaca file',
                        targetBadge: path,
                        metaText: range,
                        subText: progress,
                        command: `read ${path ?? ''} --start ${start} --count ${count}`.trim(),
                    };
                }
                case 'edit': {
                    const isCreateOrOverwrite =
                        typeof parsed.old !== 'string' || parsed.old === '';
                    return {
                        icon: 'fa-solid fa-pen-to-square',
                        actionLabel: isCreateOrOverwrite
                            ? 'Menulis file'
                            : 'Mengedit file',
                        targetBadge: path,
                        metaText: null,
                        subText: progress,
                        command: `edit ${path ?? ''} ${isCreateOrOverwrite ? '--mode write' : '--mode replace'}`.trim(),
                    };
                }
                case 'patch':
                    return {
                        icon: 'fa-solid fa-file-pen',
                        actionLabel: 'Menerapkan patch perubahan',
                        targetBadge: null,
                        metaText: null,
                        subText: progress,
                        command: 'git apply --index --whitespace=nowarn (tool: patch)',
                    };
                case 'list':
                    return {
                        icon: 'fa-solid fa-folder-tree',
                        actionLabel: 'Memeriksa daftar file proyek',
                        targetBadge: null,
                        metaText: null,
                        subText: progress,
                        command: 'git ls-files (tool: list)',
                    };
                case 'search': {
                    const rawQuery =
                        typeof parsed.text === 'string'
                            ? parsed.text.trim()
                            : '';
                    const query = rawQuery
                        ? `"${rawQuery.slice(0, 36)}"`
                        : null;
                    return {
                        icon: 'fa-solid fa-magnifying-glass',
                        actionLabel: 'Mencari di repositori',
                        targetBadge: query,
                        metaText: null,
                        subText: progress,
                        command: `search "${rawQuery}"`,
                    };
                }
                case 'plan': {
                    const filesList = Array.isArray(parsed.files)
                        ? parsed.files.filter((f): f is string => typeof f === 'string')
                        : [];
                    const fileCount = filesList.length
                        ? `${filesList.length} file`
                        : null;
                    return {
                        icon: 'fa-solid fa-list-check',
                        actionLabel: 'Menyusun rencana pengerjaan',
                        targetBadge: fileCount,
                        metaText: null,
                        subText: progress,
                        command: filesList.length
                            ? `plan --files ${filesList.join(', ')}`
                            : 'plan',
                    };
                }
                case 'test':
                    return {
                        icon: 'fa-solid fa-flask',
                        actionLabel:
                            startedMsg || 'Menjalankan pengujian di Docker',
                        targetBadge: null,
                        metaText: null,
                        subText: progress,
                        command: 'docker run --rm <runner-image> (tool: test)',
                    };
                case 'ask': {
                    const q =
                        typeof parsed.question === 'string'
                            ? parsed.question.slice(0, 80)
                            : '';
                    return {
                        icon: 'fa-regular fa-circle-question',
                        actionLabel: 'Meminta klarifikasi pengguna',
                        targetBadge: null,
                        metaText: null,
                        subText: progress,
                        command: q ? `ask "${q}"` : 'ask',
                    };
                }
                case 'finish':
                    return {
                        icon: 'fa-solid fa-flag-checkered',
                        actionLabel: 'Memverifikasi penyelesaian tugas',
                        targetBadge: null,
                        metaText: null,
                        subText: progress,
                        command: 'finish',
                    };
            }
        } catch {
            // Invalid JSON from model will fall through to started/requested/tool_error handling
        }
    }
    if (startedMsg) {
        const meta = parseFallbackLabel(startedMsg);
        if (
            requestedMsg &&
            requestedMsg !== startedMsg &&
            !requestedMsg.startsWith(meta.actionLabel)
        ) {
            meta.subText = requestedMsg;
        }
        return meta;
    }
    if (requestedMsg) {
        return parseFallbackLabel(requestedMsg);
    }
    return {
        icon: 'fa-solid fa-bolt',
        actionLabel: 'Memproses aksi',
        targetBadge: null,
        metaText: null,
        subText: null,
        command: null,
    };
}

const steps = computed<AgentStep[]>(() => {
    const current = run.value;
    if (!current) return [];
    const isRunActive = ['queued', 'running', 'cancelling'].includes(
        current.status,
    );
    const byTurn = new Map<number, RunEvent[]>();

    for (const ev of current.events) {
        if (ev.turn && ev.turn > 0) {
            const list = byTurn.get(ev.turn);
            if (list) list.push(ev);
            else byTurn.set(ev.turn, [ev]);
        }
    }

    const turns = Array.from(byTurn.keys()).sort((a, b) => a - b);
    return turns.map((turn, idx) => {
        const evs = byTurn.get(turn) ?? [];
        const isLatestTurn = idx === turns.length - 1;
        const waitEv = evs.find((e) => e.kind === 'provider_wait');
        const lastWaitEv = [...evs]
            .reverse()
            .find((e) => e.kind === 'provider_wait');
        const retryEv = [...evs]
            .reverse()
            .find((e) => e.kind === 'provider_retry');
        const providerFailedEv = evs.find((e) => e.kind === 'provider_failed');
        const providerDoneEv = evs.find((e) => e.kind === 'provider_done');
        const replyEv = evs.find((e) => e.kind === 'trace_reply');
        const requestedEv = evs.find((e) => e.kind === 'requested');
        const deferredEv = evs.find((e) => e.kind === 'deferred');
        const startedEv = evs.find((e) => e.kind === 'started');
        const completedEv = evs.find((e) => e.kind === 'completed');
        const toolErrorEv = evs.find((e) => e.kind === 'tool_error');
        const traceResultEv = evs.find((e) => e.kind === 'trace_result');
        const testEvs = evs.filter((e) => e.kind === 'test');
        const failedTest = testEvs.some(
            (e) => e.exit_code !== null && e.exit_code !== 0,
        );

        const startedAtMs =
            lastWaitEv?.time_ms ??
            waitEv?.time_ms ??
            startedEv?.time_ms ??
            null;
        const endEv =
            completedEv ?? toolErrorEv ?? providerFailedEv ?? providerDoneEv;
        const durationMs =
            waitEv?.time_ms && endEv?.time_ms && endEv.time_ms >= waitEv.time_ms
                ? endEv.time_ms - waitEv.time_ms
                : (providerDoneEv?.duration_ms ?? null);

        // Phase 1: Waiting for LLM response
        if (
            !providerDoneEv &&
            !providerFailedEv &&
            !replyEv &&
            !requestedEv &&
            !startedEv &&
            !toolErrorEv
        ) {
            return {
                turn,
                state: isRunActive && isLatestTurn ? 'thinking' : 'done',
                icon: 'fa-solid fa-brain',
                actionLabel: retryEv
                    ? 'Mencoba ulang koneksi model…'
                    : 'Berpikir…',
                targetBadge: null,
                metaText: null,
                subText: retryEv?.message ?? null,
                command: null,
                deferredNote: null,
                output: null,
                startedAtMs,
                durationMs,
            };
        }

        // Provider transport failure
        if (providerFailedEv && !replyEv) {
            const providerTitle =
                providerDisplayNames[current.provider ?? 'senopati'] ??
                current.provider ??
                'provider AI';
            return {
                turn,
                state: 'error',
                icon: 'fa-solid fa-plug-circle-xmark',
                actionLabel: `Gagal menghubungi ${providerTitle}`,
                targetBadge: null,
                metaText: null,
                subText: null,
                command: null,
                deferredNote: null,
                output: providerFailedEv.message,
                startedAtMs,
                durationMs,
            };
        }

        const meta = describeToolCall(
            replyEv?.message,
            startedEv?.message,
            requestedEv?.message,
            !!deferredEv,
        );
        if (testEvs.length > 0 && !meta.metaText) {
            meta.metaText = failedTest ? 'tes gagal' : 'tes lulus';
        }

        const rawOutput =
            toolErrorEv?.message ??
            traceResultEv?.message ??
            (testEvs.length ? testEvs.map((t) => t.message).join('\n') : null);
        const trimmedOutput =
            rawOutput && rawOutput.trim() !== ''
                ? rawOutput.trim().slice(0, 2400)
                : null;

        let state: AgentStep['state'] = 'done';
        if (toolErrorEv || providerFailedEv || failedTest) {
            state = 'error';
        } else if (!completedEv && isRunActive && isLatestTurn) {
            state = 'running_tool';
        }

        if (toolErrorEv && !replyEv && !startedEv && !requestedEv) {
            meta.icon = 'fa-solid fa-triangle-exclamation';
            meta.actionLabel = 'Format aksi model tidak valid';
        }

        return {
            turn,
            state,
            ...meta,
            deferredNote: deferredEv?.message ?? null,
            output: trimmedOutput,
            startedAtMs,
            durationMs,
        };
    });
});

const fatalRunError = computed(() => {
    const evs = run.value?.events ?? [];
    return [...evs].reverse().find((e) => e.kind === 'error')?.message ?? null;
});

function isStepOpen(step: AgentStep): boolean {
    if (step.turn in expandedSteps.value) {
        return expandedSteps.value[step.turn];
    }
    return step.state === 'error' && !!step.output;
}

function toggleStep(step: AgentStep) {
    if (!step.command && !step.output && !step.subText) return;
    expandedSteps.value[step.turn] = !isStepOpen(step);
}

const emptyReview = computed(
    () => run.value?.status === 'review' && !run.value.patch,
);
const history = ref<{ id: number; task: string; status: string }[]>([]);
const page = ref(1);
const more = ref(false);

async function fetchHistory(id: number, n = 1) {
    const data = await request('workspaces/' + id + '/runs?page=' + n);
    if (selected.value !== id) return;
    history.value = n === 1 ? data.data : [...history.value, ...data.data];
    page.value = n;
    more.value = !!data.next_page_url;
}

function inspect(id: number) {
    clearTimeout(timer);
    inspecting.value = undefined;
    expandedSteps.value = {};
    run.value = undefined;
    void load(id, ++generation);
}

const active = computed(() => {
    const current = run.value;
    return current?.status === 'review'
        ? !!current.patch
        : [
              'queued',
              'running',
              'cancelling',
              'verified',
              'awaiting_input',
              'conflict',
          ].includes(current?.status ?? '');
});

async function request(path: string, data?: object) {
    const res = await fetch('/ide/api/harness/' + path, {
        method: data ? 'POST' : 'GET',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN':
                document.querySelector<HTMLMetaElement>(
                    'meta[name="csrf-token"]',
                )?.content ?? '',
        },
        body: data ? JSON.stringify(data) : undefined,
    });
    if (!res.ok) throw new Error((await res.json()).message ?? res.statusText);
    return res.status === 204 ? null : res.json();
}

function report(e: unknown) {
    error.value = e instanceof Error ? e.message : String(e);
}

let lastPreviewSignature = '';

function clearHarnessPreview() {
    if (!ide) return;
    if (ide.state.proposal.value?.source === 'harness') {
        ide.state.proposal.value = null;
    }
    if (ide.state.proposals.value.some((p) => p.source === 'harness')) {
        ide.state.proposals.value = ide.state.proposals.value.filter(
            (p) => p.source !== 'harness',
        );
    }
    lastPreviewSignature = '';
}

function openChangeInEditor(change: Change) {
    if (!ide || !run.value) {
        inspecting.value = change;
        return;
    }
    const existing = ide.state.proposals.value.find(
        (p) => p.source === 'harness' && p.path === change.path,
    );
    if (existing) {
        ide.state.proposal.value = existing;
    } else {
        const canAccept =
            run.value.status === 'verified' ||
            (run.value.status === 'review' && !!run.value.patch);
        const canReject =
            ['verified', 'review', 'conflict'].includes(run.value.status) &&
            !!run.value.patch;
        ide.state.proposal.value = {
            path: change.path,
            code: change.after ?? '',
            before: change.before ?? '',
            isNew: change.before === null || change.before === '',
            language: inferLanguage(change.path),
            source: 'harness',
            runId: run.value.id,
            runStatus: run.value.status,
            canAccept,
            canReject,
        };
    }
}

function syncLivePreview(current: Run | undefined) {
    if (!ide) return;
    if (
        !current ||
        !['running', 'verified', 'review', 'conflict'].includes(
            current.status,
        ) ||
        !current.changes.length
    ) {
        clearHarnessPreview();
        return;
    }
    const canAccept =
        current.status === 'verified' ||
        (current.status === 'review' && !!current.patch);
    const canReject =
        ['verified', 'review', 'conflict'].includes(current.status) &&
        !!current.patch;
    const items: EditorProposal[] = current.changes.map((c) => ({
        path: c.path,
        code: c.after ?? '',
        before: c.before ?? '',
        isNew: c.before === null || c.before === '',
        language: inferLanguage(c.path),
        source: 'harness',
        runId: current.id,
        runStatus: current.status,
        canAccept,
        canReject,
    }));
    const sig = JSON.stringify([
        current.id,
        current.status,
        items.map((i) => [i.path, i.code.length]),
    ]);
    ide.state.proposals.value = items;
    if (sig !== lastPreviewSignature) {
        lastPreviewSignature = sig;
        const activePath = ide.state.proposal.value?.path;
        const matched = items.find((i) => i.path === activePath);
        ide.state.proposal.value = matched ?? items[items.length - 1];
    } else if (ide.state.proposal.value?.source === 'harness') {
        const matched = items.find(
            (i) => i.path === ide.state.proposal.value?.path,
        );
        if (matched) ide.state.proposal.value = matched;
    }
}

function handleEditorDecision(event: Event) {
    const detail = (
        event as CustomEvent<{
            action: 'apply' | 'reject';
            runId?: number;
            files?: { path: string; content: string }[];
        }>
    ).detail;
    if (!detail || !run.value) return;
    if (detail.runId && detail.runId !== run.value.id) return;
    if (busy.value) return;
    void act(detail.action, detail.files ? { files: detail.files } : undefined);
}

async function load(id: number, version: number) {
    clearTimeout(timer);
    const previous = run.value?.events ?? [];
    const previousStatus = run.value?.status;
    try {
        const data: Run = await request(
            'runs/' + id + '?after=' + (previous[previous.length - 1]?.id ?? 0),
        );
        if (generation !== version) return;
        if (data.status !== run.value?.status && selected.value)
            void fetchHistory(selected.value).catch(report);
        run.value = { ...data, events: [...previous, ...data.events] };
        syncLivePreview(run.value);
        if (data.status === 'applied' && previousStatus !== 'applied') {
            clearHarnessPreview();
            emit(
                'applied',
                data.changes.map((c) => c.path),
            );
        }
        error.value = '';
        if (!['queued', 'running', 'cancelling'].includes(data.status)) return;
    } catch {
        if (generation !== version) return;
        error.value = 'Koneksi terputus, mencoba kembali…';
    }
    timer = setTimeout(() => load(id, version), 1500);
}

watch(selected, (id) => {
    generation++;
    clearTimeout(timer);
    run.value = undefined;
    inspecting.value = undefined;
    expandedSteps.value = {};
    const latest = workspaces.value.find((w) => w.id === id)?.latest;
    history.value = [];
    more.value = false;
    if (id) {
        void fetchHistory(id).catch(report);
    }
    if (latest) void load(latest, generation);
});

onMounted(async () => {
    window.addEventListener('ide:harness-decision', handleEditorDecision);
    try {
        workspaces.value = await request('workspaces');
        selected.value = props.project.workspace ?? undefined;
    } catch (e) {
        report(e);
    }
});

onUnmounted(() => {
    window.removeEventListener('ide:harness-decision', handleEditorDecision);
    clearInterval(ticker);
    generation++;
    clearTimeout(timer);
});

async function act(action: string, payload?: Record<string, unknown>) {
    busy.value = true;
    error.value = '';
    let version = ++generation;
    clearTimeout(timer);
    let id = run.value?.id;
    try {
        if (action === 'start') {
            if (props.hasDirty) {
                if (!confirmSave.value) {
                    confirmSave.value = true;
                    return;
                }
                await props.saveDirty();
            }
            confirmSave.value = false;
            const path =
                props.project.id === 'ide'
                    ? 'folder/runs'
                    : 'workspaces/' + selected.value + '/runs';
            const started = await request(path, {
                task: task.value,
                provider: startOptions.value.provider || 'senopati',
                model: startOptions.value.model || undefined,
                api_key: startOptions.value.apiKey || undefined,
            });
            id = started.id;
            if (selected.value !== started.workspace) {
                selected.value = started.workspace;
                await nextTick();
                version = ++generation;
                emit('prepared');
            }
            run.value = undefined;
            expandedSteps.value = {};
            const space = workspaces.value.find((w) => w.id === selected.value);
            if (space) {
                space.latest = id ?? null;
                await fetchHistory(space.id);
            }
        } else {
            await request(
                'runs/' + id + '/' + action,
                action === 'answer'
                    ? { answer: answer.value }
                    : (payload ?? {}),
            );
            answer.value = '';
        }
        if (id) await load(id, version);
    } catch (e) {
        if (id) await load(id, version);
        report(e);
    } finally {
        busy.value = false;
    }
}

const blockedReason = computed(() => {
    if (props.project.reason) return props.project.reason;
    if (confirmSave.value)
        return 'Konfirmasi penyimpanan file editor untuk memulai.';
    if (busy.value) return 'Memproses permintaan…';
    if (!selected.value && props.project.id !== 'ide')
        return 'Menyiapkan proyek…';
    if (!active.value) return '';
    if (run.value?.status === 'awaiting_input')
        return 'Jawab pertanyaan klarifikasi di atas untuk melanjutkan.';
    if (['review', 'verified', 'conflict'].includes(run.value?.status ?? ''))
        return 'Tinjau dan terapkan/tolak perubahan sebelum mengirim tugas baru.';
    return 'Agent masih mengerjakan tugas aktif.';
});

const blocked = computed(() => !!blockedReason.value);

async function start(
    text: string,
    options?: { provider?: string; model?: string; apiKey?: string },
) {
    if (blocked.value) return false;
    task.value = text;
    startOptions.value = options ?? {};
    await act('start');
    return !error.value && !confirmSave.value;
}

defineExpose({ blocked, blockedReason, start });
</script>

<template>
    <aside
        class="w-full min-w-0 space-y-3 overflow-x-hidden overflow-y-auto px-3.5 py-3 text-xs leading-relaxed [overflow-wrap:anywhere] text-slate-300 select-text"
        aria-label="Tugas coding"
    >
        <!-- Riwayat Tugas -->
        <details v-if="history.length" class="task-detail group">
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
                        >{{ history.length }}</span
                    >
                </span>
                <i
                    class="fa-solid fa-chevron-down text-[9px] text-slate-500 transition-transform group-open:rotate-180"
                ></i>
            </summary>
            <div class="mt-2 max-h-44 space-y-1 overflow-y-auto pr-0.5">
                <button
                    v-for="item in history"
                    :key="item.id"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-[11px] transition hover:bg-slate-800/90"
                    :class="
                        run?.id === item.id
                            ? 'border border-indigo-500/30 bg-indigo-500/15 text-indigo-200'
                            : 'border border-transparent text-slate-300'
                    "
                    @click="inspect(item.id)"
                >
                    <span class="min-w-0 flex-1 truncate">{{ item.task }}</span>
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
                    v-if="more && selected"
                    type="button"
                    class="mt-1 w-full rounded-md border border-slate-800 py-1 text-center text-[11px] text-indigo-400 transition hover:bg-slate-800/60 hover:text-indigo-300"
                    @click="fetchHistory(selected, page + 1).catch(report)"
                >
                    Muat lebih banyak
                </button>
            </div>
        </details>

        <!-- Kartu Konfirmasi Simpan File Editor -->
        <div
            v-if="confirmSave"
            role="dialog"
            aria-label="Simpan perubahan"
            class="space-y-2.5 rounded-xl border border-amber-500/35 bg-amber-950/25 p-3 text-xs text-slate-200"
        >
            <div class="flex items-start gap-2">
                <i class="fa-solid fa-floppy-disk mt-0.5 text-amber-400"></i>
                <div>
                    <p class="font-semibold text-amber-200">
                        File editor belum disimpan
                    </p>
                    <p class="mt-0.5 text-[11px] text-slate-300">
                        Simpan perubahan di tab aktif agar Agent membaca versi
                        kode terbaru.
                    </p>
                </div>
            </div>
            <div class="flex items-center justify-end gap-1.5">
                <button
                    type="button"
                    class="rounded-lg border border-slate-700 bg-slate-800/90 px-2.5 py-1 text-[11px] text-slate-300 transition hover:bg-slate-700 disabled:opacity-50"
                    :disabled="busy"
                    @click="confirmSave = false"
                >
                    Batal
                </button>
                <button
                    type="button"
                    class="rounded-lg bg-indigo-600 px-3 py-1 text-[11px] font-semibold text-white transition hover:bg-indigo-500 disabled:opacity-50"
                    :disabled="busy"
                    @click="act('start')"
                >
                    Simpan &amp; Mulai
                </button>
            </div>
        </div>

        <!-- Alert Error Jaringan / API -->
        <p
            v-if="error"
            role="alert"
            class="flex items-start gap-2 rounded-xl border border-rose-500/40 bg-rose-950/40 px-3 py-2 text-[11px] text-rose-200"
        >
            <i
                class="fa-solid fa-triangle-exclamation mt-0.5 shrink-0 text-rose-400"
            ></i>
            <span>{{ error }}</span>
        </p>

        <!-- Empty State -->
        <div
            v-if="!run && !history.length"
            class="rounded-xl border border-slate-800 bg-[#0d1322] p-3.5"
        >
            <div
                class="flex items-center gap-2 text-xs font-semibold text-slate-200"
            >
                <i class="fa-solid fa-wand-magic-sparkles text-indigo-400"></i>
                <h3>Siap mengerjakan tugas coding</h3>
            </div>
            <p class="mt-1 text-[11px] text-slate-400">
                Agent akan memeriksa file, menyusun rencana, menerapkan
                perubahan, dan memverifikasinya dengan pengujian otomatis.
            </p>
            <p
                class="mt-2 rounded-lg border border-slate-800/90 bg-slate-950/70 px-2.5 py-1.5 font-mono text-[10px] text-slate-400"
            >
                Contoh: “Perbaiki fungsi penjumlahan, lalu jalankan tes.”
            </p>
        </div>

        <!-- Active / Selected Run -->
        <section v-if="run" class="space-y-2.5">
            <!-- Bubble Prompt Pengguna (13px, sedikit lebih menonjol dari log agent 12px) -->
            <div class="flex justify-end">
                <h3
                    class="w-fit max-w-[88%] rounded-2xl rounded-tr-sm border border-indigo-400/20 bg-indigo-600/90 px-3.5 py-2 text-[13px] leading-snug font-normal break-words whitespace-pre-wrap text-white shadow-sm"
                >
                    {{ run.task }}
                </h3>
            </div>

            <!-- Panel Respons & Stream Langkah Agent -->
            <div class="task-card">
                <header
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800/90 pb-2.5"
                >
                    <div class="flex items-center gap-2">
                        <span
                            class="flex h-5 w-5 items-center justify-center rounded-md bg-indigo-500/15 text-indigo-300"
                        >
                            <i
                                class="fa-solid fa-robot text-[11px]"
                                aria-hidden="true"
                            ></i>
                        </span>
                        <span class="text-xs font-semibold text-slate-200">{{
                            providerDisplayNames[run.provider ?? 'senopati'] ??
                            run.provider ??
                            'Senopati'
                        }}</span>
                        <span
                            v-if="run.model"
                            class="rounded bg-slate-800/90 px-1.5 py-0.5 font-mono text-[9px] text-slate-400"
                            >{{ run.model }}</span
                        >
                    </div>
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[10px] font-medium"
                        :class="statusBadgeClass(run.status, emptyReview)"
                    >
                        <span
                            class="h-1.5 w-1.5 rounded-full"
                            :class="statusDotClass(run.status)"
                        ></span>
                        <span>{{
                            emptyReview
                                ? 'Selesai tanpa perubahan'
                                : (statusLabels[run.status] ?? run.status)
                        }}</span>
                    </span>
                </header>

                <!-- Catatan Mode Folder Workspace -->
                <p
                    v-if="project.id === 'ide' && run.status === 'applied'"
                    class="flex items-center gap-1.5 rounded-lg border border-emerald-500/25 bg-emerald-950/25 px-2.5 py-1.5 text-[11px] text-emerald-300"
                >
                    <i class="fa-solid fa-circle-check text-[10px]"></i>
                    <span
                        >Perubahan telah diterapkan otomatis ke
                        <code class="font-mono">folder-generated</code>.</span
                    >
                </p>
                <p
                    v-else-if="
                        project.id === 'ide' && run.status === 'conflict'
                    "
                    class="flex items-center gap-1.5 rounded-lg border border-amber-500/30 bg-amber-950/25 px-2.5 py-1.5 text-[11px] text-amber-300"
                >
                    <i class="fa-solid fa-triangle-exclamation text-[10px]"></i>
                    <span
                        >Konflik saat menulis ke
                        <code class="font-mono">folder-generated</code>. Periksa
                        detail di bawah.</span
                    >
                </p>
                <p
                    v-else-if="
                        project.id === 'ide' &&
                        ['queued', 'running'].includes(run.status)
                    "
                    class="text-[11px] text-slate-400"
                >
                    Bekerja di salinan terisolasi · perubahan terverifikasi akan
                    ditulis ke
                    <code class="font-mono text-slate-300"
                        >folder-generated</code
                    >.
                </p>

                <!-- Worker Gagal Dimulai -->
                <div
                    v-if="
                        run.status === 'queued' &&
                        run.stop_reason === 'worker_launch_failed'
                    "
                    role="alert"
                    class="flex items-center justify-between gap-2 rounded-lg border border-amber-500/35 bg-amber-950/25 px-2.5 py-2 text-[11px] text-amber-200"
                >
                    <span class="flex items-center gap-1.5">
                        <i
                            class="fa-solid fa-triangle-exclamation text-amber-400"
                        ></i>
                        <span
                            >Worker gagal dimulai. Tugas masih dalam
                            antrean.</span
                        >
                    </span>
                    <button
                        type="button"
                        class="shrink-0 rounded-md border border-amber-400/40 bg-amber-500/20 px-2.5 py-1 text-[10px] font-semibold text-amber-200 hover:bg-amber-500/30 disabled:opacity-50"
                        :disabled="busy"
                        @click="act('retry-worker')"
                    >
                        <i class="fa-solid fa-rotate-right mr-1"></i>Coba lagi
                    </button>
                </div>

                <!-- Baris Antrean Awal (sebelum iterasi ke-1 dimulai) -->
                <div
                    v-else-if="run.status === 'queued' && !steps.length"
                    role="status"
                    class="flex items-center gap-2 rounded-lg border border-slate-800/90 bg-[#0b1120] px-2.5 py-1.5 text-[11px] text-slate-300"
                >
                    <i
                        class="fa-solid fa-circle-notch fa-spin text-[11px] text-indigo-400"
                    ></i>
                    <span>Menyiapkan worker eksekusi…</span>
                </div>

                <!-- Stream Iterasi & Tool Calling (Gaya Antigravity / Claude Code: 1 baris per iterasi) -->
                <ol
                    v-if="steps.length"
                    class="space-y-1"
                    aria-label="Langkah pengerjaan agent"
                >
                    <li
                        v-for="step in steps"
                        :key="step.turn"
                        class="rounded-lg border transition-colors"
                        :class="
                            step.state === 'error'
                                ? 'border-rose-500/35 bg-rose-950/15'
                                : step.state === 'thinking' ||
                                    step.state === 'running_tool'
                                  ? 'border-indigo-500/35 bg-[#0e1629]'
                                  : 'border-slate-800/80 bg-[#0b1120] hover:border-slate-700/80'
                        "
                    >
                        <button
                            type="button"
                            class="flex w-full items-center gap-2 px-2.5 py-1.5 text-left text-[11px]"
                            :class="
                                step.command || step.output || step.subText
                                    ? 'cursor-pointer'
                                    : 'cursor-default'
                            "
                            @click="toggleStep(step)"
                        >
                            <!-- Spinner saat iterasi aktif / Check atau Error saat selesai -->
                            <span
                                class="flex h-3.5 w-3.5 shrink-0 items-center justify-center"
                            >
                                <i
                                    v-if="
                                        step.state === 'thinking' ||
                                        step.state === 'running_tool'
                                    "
                                    class="fa-solid fa-circle-notch fa-spin text-[11px] text-indigo-400"
                                ></i>
                                <i
                                    v-else-if="step.state === 'error'"
                                    class="fa-solid fa-circle-xmark text-[11px] text-rose-400"
                                ></i>
                                <i
                                    v-else
                                    class="fa-solid fa-check text-[10px] text-emerald-400"
                                ></i>
                            </span>

                            <!-- Ikon spesifik tool -->
                            <i
                                :class="[
                                    step.icon,
                                    'w-3.5 shrink-0 text-center text-[11px] text-slate-400',
                                ]"
                                aria-hidden="true"
                            ></i>

                            <!-- Keterangan aksi + badge file/argumen -->
                            <span
                                class="min-w-0 flex-1 truncate text-slate-200"
                            >
                                <span>{{ step.actionLabel }}</span>
                                <code
                                    v-if="step.targetBadge"
                                    class="ml-1.5 inline-block max-w-[165px] truncate overflow-hidden rounded border border-slate-700/70 bg-slate-900 px-1.5 py-0.5 align-bottom font-mono text-[10px] text-indigo-300"
                                    >{{ step.targetBadge }}</code
                                >
                                <span
                                    v-if="step.metaText"
                                    class="ml-1.5 text-[10px] text-slate-500"
                                    >{{ step.metaText }}</span
                                >
                            </span>

                            <!-- Timer live atau durasi langkah -->
                            <span
                                v-if="
                                    (step.state === 'thinking' ||
                                        step.state === 'running_tool') &&
                                    step.startedAtMs
                                "
                                class="shrink-0 font-mono text-[10px] text-indigo-300"
                            >
                                {{
                                    Math.max(
                                        0,
                                        Math.floor(
                                            (clock - step.startedAtMs) / 1000,
                                        ),
                                    )
                                }}s
                            </span>
                            <span
                                v-else-if="step.durationMs != null"
                                class="shrink-0 font-mono text-[10px] text-slate-500"
                            >
                                {{ (step.durationMs / 1000).toFixed(1) }}s
                            </span>

                            <i
                                v-if="
                                    step.command || step.output || step.subText
                                "
                                class="fa-solid fa-chevron-right text-[9px] text-slate-500 transition-transform"
                                :class="{ 'rotate-90': isStepOpen(step) }"
                            ></i>
                        </button>

                        <!-- Info penundaan otomatis untuk baseline test -->
                        <div
                            v-if="step.deferredNote"
                            class="border-t border-slate-800/60 px-2.5 py-1 text-[10px] text-amber-300/90"
                        >
                            <i class="fa-solid fa-clock-rotate-left mr-1"></i
                            >{{ step.deferredNote }}
                        </div>

                        <!-- Panel detail command & output tool (expandable) -->
                        <div
                            v-if="
                                isStepOpen(step) &&
                                (step.command || step.subText || step.output)
                            "
                            class="space-y-1.5 border-t border-slate-800/70 bg-[#070b14] px-2.5 py-2 text-[11px]"
                        >
                            <div
                                v-if="step.command"
                                class="flex items-start gap-1.5 rounded border border-indigo-500/25 bg-[#0a1020] px-2 py-1 font-mono text-[10px] text-indigo-200"
                            >
                                <span class="select-none text-indigo-400"
                                    >$</span
                                >
                                <span
                                    class="min-w-0 flex-1 break-words whitespace-pre-wrap"
                                    >{{ step.command }}</span
                                >
                            </div>
                            <p
                                v-if="step.subText"
                                class="text-[10px] text-slate-400"
                            >
                                {{ step.subText }}
                            </p>
                            <pre
                                v-if="step.output"
                                class="max-h-40 overflow-auto rounded border border-slate-800/80 bg-slate-950/80 p-2 font-mono text-[10px] leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap text-slate-300"
                                >{{ step.output }}</pre>
                        </div>
                    </li>
                </ol>

                <!-- Error fatal di luar iterasi (misal worker timeout / apply conflict) -->
                <p
                    v-if="
                        fatalRunError &&
                        ['failed', 'conflict'].includes(run.status) &&
                        steps[steps.length - 1]?.output !== fatalRunError
                    "
                    role="alert"
                    class="rounded-lg border border-rose-500/35 bg-rose-950/30 px-2.5 py-2 font-mono text-[10px] text-rose-200"
                >
                    {{ fatalRunError }}
                </p>

                <!-- Info Selesai Tanpa Perubahan -->
                <p
                    v-if="emptyReview"
                    class="rounded-lg border border-slate-800 bg-slate-900/60 px-2.5 py-2 text-[11px] text-slate-300"
                >
                    Tugas selesai tanpa perubahan file. Anda dapat langsung
                    mengirim instruksi baru.
                </p>

                <!-- Kartu Rencana Pengerjaan -->
                <details v-if="run.plan" class="task-detail group">
                    <summary
                        class="flex items-center justify-between text-[11px] font-medium text-slate-200"
                    >
                        <span class="flex items-center gap-1.5">
                            <i
                                class="fa-solid fa-list-check text-[10px] text-indigo-400"
                            ></i>
                            <span>Rencana Pengerjaan</span>
                        </span>
                        <i
                            class="fa-solid fa-chevron-down text-[9px] text-slate-500 transition-transform group-open:rotate-180"
                        ></i>
                    </summary>
                    <div
                        class="mt-2 space-y-2 border-t border-slate-800/80 pt-2 text-[11px]"
                    >
                        <p class="font-medium text-slate-200">
                            {{ run.plan.goal }}
                        </p>
                        <div
                            v-if="run.plan.files.length"
                            class="flex flex-wrap gap-1"
                        >
                            <code
                                v-for="file in run.plan.files"
                                :key="file"
                                class="rounded border border-slate-700/80 bg-slate-900 px-1.5 py-0.5 font-mono text-[10px] text-indigo-300"
                                >{{ file }}</code
                            >
                        </div>
                        <ol class="list-decimal space-y-1 pl-4 text-slate-300">
                            <li
                                v-for="stepText in run.plan.steps"
                                :key="stepText"
                            >
                                {{ stepText }}
                            </li>
                        </ol>
                        <div
                            v-if="run.plan.criteria.length"
                            class="space-y-1 border-t border-slate-800/70 pt-1.5"
                        >
                            <p
                                class="text-[10px] font-semibold tracking-wide text-slate-400 uppercase"
                            >
                                Kriteria Verifikasi
                            </p>
                            <ul class="space-y-1">
                                <li
                                    v-for="(criterion, i) in run.plan.criteria"
                                    :key="i"
                                    class="rounded bg-slate-900/70 px-2 py-1 text-[10px]"
                                >
                                    <div
                                        class="flex items-center justify-between gap-2 text-slate-200"
                                    >
                                        <span>{{ criterion.description }}</span>
                                        <span
                                            class="shrink-0 rounded bg-slate-800 px-1.5 py-0.5 font-mono text-[9px] text-slate-400"
                                        >
                                            {{
                                                criterion.check === 'manual'
                                                    ? 'manual'
                                                    : criterion.check
                                            }}
                                        </span>
                                    </div>
                                    <p
                                        v-if="run.evidence?.evidence[i]"
                                        class="mt-0.5 text-emerald-300/90"
                                    >
                                        ✓ {{ run.evidence.evidence[i] }}
                                    </p>
                                </li>
                            </ul>
                        </div>
                    </div>
                </details>

                <!-- Ringkasan Penyelesaian & Hasil Checks -->
                <p
                    v-if="run.evidence"
                    class="rounded-lg border border-emerald-500/20 bg-emerald-950/15 px-2.5 py-2 text-[11px] leading-relaxed text-slate-200"
                >
                    {{ run.evidence.summary }}
                </p>

                <div
                    v-if="Object.keys(run.checks).length"
                    class="flex flex-wrap gap-1.5"
                >
                    <span
                        v-for="(check, name) in run.checks"
                        :key="name"
                        class="inline-flex items-center gap-1.5 rounded-md border px-2 py-1 font-mono text-[10px]"
                        :class="
                            check.exit_code === 0
                                ? 'border-emerald-500/30 bg-emerald-950/25 text-emerald-300'
                                : 'border-amber-500/30 bg-amber-950/25 text-amber-300'
                        "
                    >
                        <i
                            :class="
                                check.exit_code === 0
                                    ? 'fa-solid fa-check'
                                    : 'fa-solid fa-xmark'
                            "
                        ></i>
                        <span
                            >{{ name }}:
                            {{
                                check.exit_code === 0
                                    ? 'Lulus'
                                    : `Gagal (exit ${check.exit_code})`
                            }}</span
                        >
                    </span>
                </div>

                <!-- Fitur Meminta Klarifikasi / Input Pengguna (awaiting_input) -->
                <div
                    v-if="run.status === 'awaiting_input'"
                    class="space-y-2.5 rounded-xl border border-amber-500/40 bg-amber-950/20 p-3"
                >
                    <div
                        class="flex items-center gap-1.5 text-[11px] font-semibold text-amber-300"
                    >
                        <i class="fa-regular fa-circle-question"></i>
                        <span>Membutuhkan Klarifikasi Anda</span>
                    </div>
                    <p
                        class="text-xs leading-relaxed font-medium text-slate-100"
                    >
                        {{ run.question }}
                    </p>
                    <textarea
                        v-model="answer"
                        rows="2"
                        aria-label="Jawaban klarifikasi"
                        placeholder="Ketik jawaban atau detail tambahan untuk agent…"
                        class="block w-full resize-y rounded-lg border border-slate-700 bg-slate-950/90 px-2.5 py-2 text-xs text-slate-200 outline-none placeholder:text-slate-500 focus:border-amber-400"
                        @keydown.ctrl.enter.prevent="
                            answer.trim() && !busy && act('answer')
                        "
                    />
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-mono text-[10px] text-slate-500"
                            >Ctrl+Enter untuk kirim</span
                        >
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                class="rounded-lg border border-slate-700 bg-slate-800/80 px-2.5 py-1 text-[11px] text-slate-300 transition hover:bg-slate-700 disabled:opacity-50"
                                :disabled="busy"
                                @click="act('reject')"
                            >
                                Akhiri Tugas
                            </button>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-amber-500 px-3 py-1 text-[11px] font-semibold text-slate-950 transition hover:bg-amber-400 disabled:opacity-50"
                                :disabled="busy || !answer.trim()"
                                @click="act('answer')"
                            >
                                <i
                                    class="fa-solid fa-paper-plane text-[10px]"
                                ></i>
                                <span>Kirim Jawaban</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Daftar File Berubah & Review Diff -->
                <div
                    v-if="run.changes.length"
                    class="space-y-1.5 rounded-lg border border-slate-800 bg-[#0b1120] p-2.5"
                >
                    <div
                        class="flex items-center justify-between text-[11px] font-medium text-slate-300"
                    >
                        <span class="flex items-center gap-1.5">
                            <i
                                class="fa-solid fa-code-compare text-[10px] text-indigo-400"
                            ></i>
                            <span
                                >Perubahan File ({{ run.changes.length }})</span
                            >
                        </span>
                        <span class="text-[10px] text-slate-500"
                            >Klik untuk tinjau diff</span
                        >
                    </div>
                    <div class="space-y-1">
                        <button
                            v-for="change in run.changes"
                            :key="change.path"
                            type="button"
                            class="flex w-full items-center justify-between gap-2 rounded-md border border-slate-800/90 bg-slate-900/70 px-2.5 py-1.5 text-left transition hover:border-indigo-500/40 hover:bg-slate-800/80"
                            @click="openChangeInEditor(change)"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <i
                                    class="fa-regular fa-file-code shrink-0 text-[11px] text-indigo-300"
                                ></i>
                                <code
                                    class="truncate font-mono text-[11px] text-slate-200"
                                    >{{ change.path }}</code
                                >
                            </span>
                            <span
                                class="shrink-0 rounded px-1.5 py-0.5 font-mono text-[9px] font-semibold uppercase"
                                :class="
                                    change.before === null
                                        ? 'bg-emerald-500/15 text-emerald-300'
                                        : 'bg-amber-500/15 text-amber-300'
                                "
                            >
                                {{ change.before === null ? 'Baru' : 'Ubah' }}
                            </span>
                        </button>
                    </div>
                </div>

                <DiffViewer
                    v-if="inspecting"
                    visible
                    review-only
                    :is-new-file="inspecting.before === null"
                    :target-path="inspecting.path"
                    :original-code="inspecting.before ?? ''"
                    :modified-code="inspecting.after ?? ''"
                    @close="inspecting = undefined"
                />

                <!-- Patch Mentah & Diagnostik Transkrip (Lipat di bawah agar tampilan utama tetap bersih) -->
                <details v-if="run.patch" class="task-detail group">
                    <summary
                        class="flex items-center justify-between text-[11px] text-slate-400"
                    >
                        <span>Unified Diff Mentah</span>
                        <i
                            class="fa-solid fa-chevron-down text-[9px] text-slate-500 transition-transform group-open:rotate-180"
                        ></i>
                    </summary>
                    <pre
                        class="mt-2 max-h-48 overflow-auto rounded border border-slate-800 bg-slate-950 p-2 font-mono text-[10px] text-slate-300"
                        >{{ run.patch }}</pre>
                </details>

                <details class="task-detail group">
                    <summary
                        class="flex items-center justify-between text-[11px] text-slate-400"
                    >
                        <span>Log Diagnostik &amp; Raw HTTP</span>
                        <i
                            class="fa-solid fa-chevron-down text-[9px] text-slate-500 transition-transform group-open:rotate-180"
                        ></i>
                    </summary>
                    <div
                        class="mt-2 space-y-2 border-t border-slate-800/80 pt-2 text-[11px]"
                    >
                        <p
                            v-if="run.stop_reason"
                            class="font-mono text-[10px] text-slate-400"
                        >
                            Kode berhenti: {{ run.stop_reason }}
                        </p>
                        <label
                            class="flex cursor-pointer items-center gap-2 text-[11px] text-slate-300"
                        >
                            <input
                                v-model="showTrace"
                                type="checkbox"
                                class="rounded border-slate-700 bg-slate-900 text-indigo-500"
                            />
                            <span>Tampilkan transkrip konteks internal</span>
                        </label>
                        <p
                            v-if="
                                showTrace &&
                                run.events.some(
                                    (e) => e.kind === 'provider_done',
                                ) &&
                                !run.events.some((e) => traceLabels[e.kind])
                            "
                            class="text-[10px] text-slate-500"
                        >
                            Transkrip internal tidak tersedia untuk run lama.
                        </p>
                        <section
                            v-if="rawHttpEvents.length"
                            aria-label="Raw HTTP Senopati"
                            class="space-y-1"
                        >
                            <h4
                                class="text-[10px] font-semibold tracking-wide text-slate-400 uppercase"
                            >
                                Arsip Raw HTTP
                            </h4>
                            <a
                                v-for="e in rawHttpEvents"
                                :key="e.id"
                                :href="`/ide/api/harness/runs/${run.id}/events/${e.id}/body`"
                                target="_blank"
                                rel="noopener"
                                class="block truncate font-mono text-[10px] text-indigo-400 hover:underline"
                            >
                                Langkah #{{ e.turn }} · {{ e.message }}
                            </a>
                        </section>
                        <div class="max-h-52 space-y-1 overflow-y-auto pr-0.5">
                            <details
                                v-for="event in diagnosticEvents"
                                :key="event.id"
                                :open="
                                    event.kind === 'tool_error' ||
                                    event.kind === 'error'
                                "
                                class="rounded border border-slate-800/80 bg-slate-950/60 px-2 py-1"
                            >
                                <summary
                                    class="cursor-pointer text-[10px] text-slate-300"
                                >
                                    <span
                                        v-if="event.turn"
                                        class="font-mono text-slate-500"
                                        >#{{ event.turn }} ·
                                    </span>
                                    <span>{{
                                        traceLabels[event.kind] ||
                                        event.message
                                            .split('\n')[0]
                                            .slice(0, 140)
                                    }}</span>
                                    <span
                                        v-if="event.duration_ms != null"
                                        class="ml-1 font-mono text-slate-500"
                                        >({{
                                            (event.duration_ms / 1000).toFixed(
                                                1,
                                            )
                                        }}s)</span
                                    >
                                    <span
                                        v-if="event.exit_code != null"
                                        class="ml-1 font-mono text-slate-500"
                                        >[exit {{ event.exit_code }}]</span
                                    >
                                </summary>
                                <pre
                                    class="mt-1 max-h-36 overflow-auto font-mono text-[10px] [overflow-wrap:anywhere] whitespace-pre-wrap text-slate-400"
                                    >{{ event.message }}</pre>
                            </details>
                        </div>
                    </div>
                </details>

                <!-- Baris Tombol Aksi Utama (Terapkan / Tolak / Batalkan) -->
                <div
                    v-if="
                        ['queued', 'running'].includes(run.status) ||
                        run.status === 'verified' ||
                        (!emptyReview &&
                            ['verified', 'review', 'conflict'].includes(
                                run.status,
                            ))
                    "
                    class="flex flex-wrap items-center justify-end gap-2 border-t border-slate-800/80 pt-2"
                >
                    <button
                        v-if="['queued', 'running'].includes(run.status)"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-rose-500/35 bg-rose-950/30 px-2.5 py-1 text-[11px] font-medium text-rose-200 transition hover:bg-rose-900/40 disabled:opacity-50"
                        :disabled="busy"
                        @click="act('cancel')"
                    >
                        <i class="fa-solid fa-stop text-[9px]"></i>
                        <span>Batalkan Tugas</span>
                    </button>
                    <button
                        v-if="
                            !emptyReview &&
                            ['verified', 'review', 'conflict'].includes(
                                run.status,
                            )
                        "
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-700 bg-slate-800/80 px-2.5 py-1 text-[11px] font-medium text-slate-300 transition hover:bg-slate-700 disabled:opacity-50"
                        :disabled="busy"
                        @click="act('reject')"
                    >
                        <i class="fa-solid fa-xmark text-[10px]"></i>
                        <span>Tolak (Reject)</span>
                    </button>
                    <button
                        v-if="
                            run.status === 'verified' ||
                            (run.status === 'review' && !emptyReview)
                        "
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1 text-[11px] font-semibold text-white shadow-sm shadow-emerald-600/20 transition hover:bg-emerald-500 disabled:opacity-50"
                        :disabled="busy"
                        @click="act('apply')"
                    >
                        <i class="fa-solid fa-check text-[10px]"></i>
                        <span>Terima (Accept)</span>
                    </button>
                </div>
            </div>
        </section>
    </aside>
</template>

<style scoped>
.task-card {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 0.625rem;
    border: 1px solid rgba(51, 65, 85, 0.75);
    border-radius: 0.75rem;
    background: #0e1424;
    padding: 0.75rem;
}

.task-detail {
    border: 1px solid rgba(51, 65, 85, 0.7);
    border-radius: 0.5rem;
    background: #0b1120;
    padding: 0.5rem 0.625rem;
}

.task-detail summary {
    cursor: pointer;
    list-style: none;
}

.task-detail summary::-webkit-details-marker {
    display: none;
}
</style>
