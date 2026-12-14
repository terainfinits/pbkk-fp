<!-- Fitur: Terminal dan eksekusi kode
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ./ChatPanel.vue
connect with ./EditorPane.vue -->
<script setup lang="ts">
import { isLight } from '@/composables/useTheme';
import { computed, inject, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { Terminal } from '@xterm/xterm';
import { FitAddon } from '@xterm/addon-fit';
import '@xterm/xterm/css/xterm.css';
import type { IdeApi, TerminalSessionResponse } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

const { api, state } = inject<{ api: IdeApi; state: ReturnType<typeof useIdeState> }>('ide')!;

/* ─── Terminal state ─── */
const terminalContainer = ref<HTMLDivElement | null>(null);
const outputRef = ref<HTMLDivElement | null>(null);

const activeTab = ref<'shell' | 'kernel' | 'problems'>('shell');
const isMinimized = ref(true);
const execTime = ref<number | null>(null);
const connectionStatus = ref('Siap');
let hasAttemptedConnect = false;
const canReconnect = computed(() =>
  ['Disconnected', 'Offline', 'Error', 'Connection error', 'Exited', 'Terminated'].includes(
    connectionStatus.value,
  ),
);

const errorCount = computed(() =>
  state.diagnostics.value.filter((d) => d.severity === 'error').length,
);
const warningCount = computed(() =>
  state.diagnostics.value.filter((d) => d.severity === 'warning').length,
);
const totalProblems = computed(() => state.diagnostics.value.length);

async function loadLinterTools() {
  try {
    const res = await api.lintTools();
    if (res.success && res.tools) {
      state.linterTools.value = res.tools;
    }
  } catch {
    // ignore
  }
}

async function runProjectLint() {
  state.isLinting.value = true;
  activeTab.value = 'problems';
  if (isMinimized.value) isMinimized.value = false;
  try {
    const res = await api.lintProject();
    if (res.success) {
      state.diagnostics.value = res.diagnostics || [];
      if (res.tools) state.linterTools.value = res.tools;
      const count = state.diagnostics.value.length;
      state.pushToast(
        count === 0
          ? 'Lint proyek selesai: tidak ada masalah ditemukan.'
          : `Lint proyek selesai: ditemukan ${count} masalah.`,
        count > 0,
      );
    } else {
      state.pushToast(res.error || 'Gagal menjalankan linter proyek.', true);
    }
  } catch (err: any) {
    state.pushToast(err?.message || 'Gagal menjalankan linter proyek.', true);
  } finally {
    state.isLinting.value = false;
  }
}

function runActiveFileLint() {
  activeTab.value = 'problems';
  if (isMinimized.value) isMinimized.value = false;
  window.dispatchEvent(new Event('ide:lint-active'));
}

function jumpToDiagnostic(file: string, line: number, column: number) {
  window.dispatchEvent(
    new CustomEvent('ide:reveal-line', { detail: { path: file, line, column } }),
  );
}

function handleOpenProblems() {
  activeTab.value = 'problems';
  if (isMinimized.value) isMinimized.value = false;
}

let term: Terminal | null = null;
let fitAddon: FitAddon | null = null;
let socket: WebSocket | null = null;
let resizeObserver: ResizeObserver | null = null;
let isUnmounting = false;
let isAuthenticated = false;

interface LogItem {
  id: number;
  type: 'command' | 'output' | 'error' | 'system' | 'meta';
  text: string;
  prompt?: string;
}

const kernelLogs = ref<LogItem[]>([]);
let logSeq = 0;
const nextLogId = () => ++logSeq;

const visibleLogs = computed(() => kernelLogs.value);

const scrollToBottom = () => {
  nextTick(() => {
    if (outputRef.value) {
      outputRef.value.scrollTop = outputRef.value.scrollHeight;
    }
  });
};

/* ─── WebSocket Docker terminal ─── */

function sendResize() {
  if (
    !isAuthenticated ||
    !term ||
    !socket ||
    socket.readyState !== WebSocket.OPEN
  ) {
    return;
  }

  socket.send(JSON.stringify({
    type: 'resize',
    cols: term.cols,
    rows: term.rows,
  }));
}

async function connectTerminal() {
  if (!term) return;

  try {
    connectionStatus.value = 'Requesting session';

    const session: TerminalSessionResponse = await api.createTerminalSession();

    console.log('Terminal session response:', session);

    if (isUnmounting) return;

    if (!session.ticket || !session.ws_url) {
      throw new Error('Invalid terminal session response.');
    }

    connectionStatus.value = 'Connecting';

    socket = new WebSocket(session.ws_url);
    socket.binaryType = 'arraybuffer';

    socket.onopen = () => {
      connectionStatus.value = 'Authenticating';

      socket?.send(JSON.stringify({
        type: 'auth',
        ticket: session.ticket,
      }));
    };

    socket.onmessage = async (event: MessageEvent) => {
      if (typeof event.data === 'string') {
        let message: {
          type: string;
          message?: string;
        };

        try {
          message = JSON.parse(event.data);
        } catch {
          term?.writeln('\r\n\x1b[31mInvalid gateway response.\x1b[0m');
          return;
        }

        switch (message.type) {
          case 'attached':
            isAuthenticated = true;
            connectionStatus.value = 'Connected';

            term?.writeln('\r\n\x1b[90mConnected to Docker terminal.\x1b[0m');

            await nextTick();

            fitAddon?.fit();
            sendResize();
            term?.focus();
            break;

          case 'error':
            isAuthenticated = false;
            connectionStatus.value = 'Error';
            term?.writeln(`\r\n\x1b[31m${message.message ?? 'Terminal error'}\x1b[0m`);
            break;

          case 'exit':
            connectionStatus.value = 'Exited';
            term?.writeln('\r\n\x1b[90mTerminal process exited.\x1b[0m');
            break;

          case 'terminated':
            isAuthenticated = false;
            connectionStatus.value = 'Terminated';
            break;
        }

        return;
      }

      if (event.data instanceof ArrayBuffer) {
        term?.write(new Uint8Array(event.data));
        return;
      }

      if (event.data instanceof Blob) {
        const buffer = await event.data.arrayBuffer();
        term?.write(new Uint8Array(buffer));
      }
    };

    socket.onerror = () => {
      connectionStatus.value = 'Connection error';
      term?.writeln(
        '\r\n\x1b[33mLayanan terminal sandbox sedang tidak tersedia. Klik "Hubungkan Ulang" untuk mencoba lagi.\x1b[0m',
      );
    };

    socket.onclose = () => {
      isAuthenticated = false;

      if (!isUnmounting) {
        connectionStatus.value = 'Disconnected';
      }
    };
  } catch (error) {
    isAuthenticated = false;
    connectionStatus.value = 'Offline';

    const message = error instanceof Error
      ? error.message
      : 'Terminal Docker belum aktif.';

    term?.writeln(`\r\n\x1b[33m${message}\x1b[0m`);
  }
}

/* ─── Kernel output ─── */

interface KernelRunDetail {
  code: string;
  language: string;
  path?: string;
}

async function runKernel(detail: KernelRunDetail) {
  activeTab.value = 'kernel';

  if (isMinimized.value) {
    isMinimized.value = false;
  }

  const lang = detail.language
    || (detail.path ? detail.path.split('.').pop() : 'php')
    || 'php';

  kernelLogs.value.push({
    id: nextLogId(),
    type: 'command',
    prompt: '➜',
    text: `Executing ${lang.toUpperCase()} kernel${detail.path ? ` (${detail.path})` : ''}...`,
  });

  scrollToBottom();

  const data = await api.runCode(detail.code, lang, detail.path || '');

  execTime.value = data.executionTimeMs ?? null;

  if (data.success) {
    if (data.stdout) {
      kernelLogs.value.push({
        id: nextLogId(),
        type: 'output',
        text: data.stdout,
      });
    }

    if (data.stderr) {
      kernelLogs.value.push({
        id: nextLogId(),
        type: 'error',
        text: data.stderr,
      });
    }

    if (!data.stdout && !data.stderr) {
      kernelLogs.value.push({
        id: nextLogId(),
        type: 'meta',
        text: `[Process exited with code ${data.exitCode} (No output)]`,
      });
    }

    kernelLogs.value.push({
      id: nextLogId(),
      type: 'meta',
      text: `Exit Code: ${data.exitCode} | Time: ${data.executionTimeMs}ms`,
    });

    state.pushToast(`Code executed in ${data.kernel} (${data.executionTimeMs}ms)`);
  } else {
    kernelLogs.value.push({
      id: nextLogId(),
      type: 'error',
      text: `Error: ${data.error || 'Execution failed'}`,
    });
  }

  scrollToBottom();
}

function handleKernelRun(event: Event) {
  const customEvent = event as CustomEvent<KernelRunDetail>;
  void runKernel(customEvent.detail);
}

/* ─── Terminal controls ─── */

function clearActive() {
  if (activeTab.value === 'shell') {
    term?.clear();
  } else if (activeTab.value === 'kernel') {
    kernelLogs.value = [];
  } else {
    state.diagnostics.value = [];
  }
}

function handleTerminalInput(data: string) {
  if (activeTab.value !== 'shell') return;
  if (!isAuthenticated || socket?.readyState !== WebSocket.OPEN) return;

  socket.send(new TextEncoder().encode(data));
}

const terminalTheme = () =>
  isLight.value
    ? { background: '#f3f4f6', foreground: '#1e293b', cursor: '#0f172a', selectionBackground: '#c7d2fe', green: '#047857', yellow: '#a16207', cyan: '#0e7490', white: '#475569', brightGreen: '#059669', brightYellow: '#b45309', brightCyan: '#0891b2', brightWhite: '#0f172a' }
    : { background: '#0c101c', foreground: '#cccccc', cursor: '#ffffff' };

watch(isLight, () => {
  if (term) term.options.theme = terminalTheme();
});

/* ─── Lifecycle ─── */

onMounted(() => {
  term = new Terminal({
    cursorBlink: true,
    fontFamily: 'monospace',
    fontSize: 11,
    theme: terminalTheme(),
  });

  fitAddon = new FitAddon();
  term.loadAddon(fitAddon);

  if (terminalContainer.value) {
    term.open(terminalContainer.value);
    fitAddon.fit();
  }

  term.onData(handleTerminalInput);

  if (terminalContainer.value) {
    resizeObserver = new ResizeObserver(() => {
      if (!isMinimized.value && activeTab.value === 'shell') {
        fitAddon?.fit();
        sendResize();
      }
    });

    resizeObserver.observe(terminalContainer.value);
  }

  window.addEventListener('ide:kernel-run', handleKernelRun);
  window.addEventListener('ide:open-problems', handleOpenProblems);
  window.addEventListener('ide:toggle-terminal', toggleTerminalDrawer);
  void loadLinterTools();
});

function ensureTerminalConnected() {
  if (hasAttemptedConnect || !term) return;
  hasAttemptedConnect = true;
  term.writeln('\x1b[90mMenghubungkan ke terminal proyek...\x1b[0m');
  void connectTerminal();
}

function reconnectTerminal() {
  if (!term) return;
  if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) {
    socket.close();
  }
  socket = null;
  isAuthenticated = false;
  hasAttemptedConnect = true;
  term.writeln('\r\n\x1b[90mMenghubungkan ulang ke terminal proyek...\x1b[0m');
  void connectTerminal();
}

function toggleTerminalDrawer() {
  isMinimized.value = !isMinimized.value;
}

function selectTab(tab: 'shell' | 'kernel' | 'problems') {
  activeTab.value = tab;
  if (isMinimized.value) {
    isMinimized.value = false;
  }
}

onUnmounted(() => {
  isUnmounting = true;
  isAuthenticated = false;

  window.removeEventListener('ide:kernel-run', handleKernelRun);
  window.removeEventListener('ide:open-problems', handleOpenProblems);
  window.removeEventListener('ide:toggle-terminal', toggleTerminalDrawer);

  resizeObserver?.disconnect();

  if (socket?.readyState === WebSocket.OPEN) {
    socket.send(JSON.stringify({ type: 'detach' }));
    socket.close();
  } else {
    socket?.close();
  }

  term?.dispose();
});

watch(isMinimized, (minimized) => {
  nextTick(() => {
    if (!minimized && activeTab.value === 'shell') {
      ensureTerminalConnected();
      fitAddon?.fit();
      sendResize();
    }
  });
});

watch(activeTab, () => {
  nextTick(() => {
    if (!isMinimized.value && activeTab.value === 'shell') {
      ensureTerminalConnected();
      fitAddon?.fit();
      sendResize();
      term?.focus();
    } else {
      scrollToBottom();
    }
  });
});
</script>

<template>
  <div
    class="bg-[#080c14] border-t border-slate-800 flex flex-col shrink-0 transition-all duration-200"
    :style="{ height: isMinimized ? '32px' : '220px' }"
  >
    <!-- Tab bar -->
    <div class="h-8 bg-[#0d1322] px-3 flex items-center justify-between border-b border-slate-800 text-xs select-none shrink-0">
      <div class="flex items-center gap-1">
        <button
          class="terminal-tab px-2.5 py-1 rounded-t flex items-center gap-1.5 font-medium transition"
          :class="!isMinimized && activeTab === 'shell'
            ? 'text-slate-100 bg-[#080c14] border border-slate-700 border-b-0 -mb-px relative z-10'
            : 'text-slate-400 hover:text-slate-200 bg-transparent border border-transparent'"
          @click="selectTab('shell')"
        >
          <i class="fa-solid fa-terminal text-slate-400 text-[10px]"></i>
          <span>Terminal</span>
        </button>

        <button
          class="terminal-tab px-2.5 py-1 rounded-t flex items-center gap-1.5 font-medium transition"
          :class="!isMinimized && activeTab === 'kernel'
            ? 'text-slate-100 bg-[#080c14] border border-slate-700 border-b-0 -mb-px relative z-10'
            : 'text-slate-400 hover:text-slate-200 bg-transparent border border-transparent'"
          @click="selectTab('kernel')"
        >
          <i class="fa-solid fa-microchip text-slate-400 text-[10px]"></i>
          <span>Output</span>
        </button>

        <button
          class="terminal-tab px-2.5 py-1 rounded-t flex items-center gap-1.5 font-medium transition"
          :class="!isMinimized && activeTab === 'problems'
            ? 'text-slate-100 bg-[#080c14] border border-slate-700 border-b-0 -mb-px relative z-10'
            : 'text-slate-400 hover:text-slate-200 bg-transparent border border-transparent'"
          @click="selectTab('problems')"
        >
          <i class="fa-solid fa-shield-halved text-slate-400 text-[10px]"></i>
          <span>Masalah</span>
          <span
            v-if="totalProblems > 0"
            class="px-1.5 rounded-full font-mono text-[10px] leading-4"
            :class="errorCount > 0 ? 'bg-rose-500/25 text-rose-300' : 'bg-amber-500/25 text-amber-300'"
          >
            {{ totalProblems }}
          </span>
        </button>

        <span
          v-if="!isMinimized && activeTab === 'shell'"
          class="ml-2 hidden sm:inline px-2 py-0.5 rounded bg-slate-800/80 text-slate-300 border border-slate-700/70 text-[10px] font-mono"
        >
          {{ connectionStatus }}
        </span>

        <button
          v-if="!isMinimized && activeTab === 'shell' && canReconnect"
          type="button"
          class="ml-1 px-2 py-0.5 rounded border border-indigo-500/40 bg-indigo-600/20 hover:bg-indigo-600/30 text-indigo-200 text-[10px] font-medium transition"
          @click="reconnectTerminal"
        >
          <i class="fa-solid fa-rotate-right mr-1 text-[9px]"></i>Hubungkan Ulang
        </button>

        <span
          v-else-if="!isMinimized && activeTab === 'kernel'"
          class="ml-2 hidden sm:inline px-2 py-0.5 rounded bg-slate-800/80 text-slate-300 border border-slate-700/70 text-[10px] font-mono"
        >
          Kernel Siap
        </span>

        <span
          v-else-if="!isMinimized"
          class="ml-2 hidden sm:inline px-2 py-0.5 rounded text-[10px] font-mono border"
          :class="
            state.isLinting.value
              ? 'bg-indigo-500/20 text-indigo-300 border-indigo-500/30'
              : errorCount > 0
                ? 'bg-rose-500/15 text-rose-300 border-rose-500/30'
                : 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30'
          "
        >
          {{ state.isLinting.value ? 'Memeriksa…' : `${errorCount} error, ${warningCount} peringatan` }}
        </span>

        <span v-if="execTime !== null" class="text-[10px] text-slate-500 font-mono">
          {{ execTime }}ms
        </span>
      </div>

      <div class="flex items-center gap-1.5 text-[11px]">
        <button
          v-if="!isMinimized"
          class="px-2 py-0.5 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 transition"
          @click="clearActive"
        >
          <i class="fa-solid fa-trash-can mr-1 text-[10px]"></i> Bersihkan
        </button>

        <button
          :title="isMinimized ? 'Buka panel bawah (Ctrl+`)' : 'Lipat panel bawah (Ctrl+`)'"
          class="px-2 py-0.5 rounded hover:bg-slate-800 text-slate-400 hover:text-slate-200 transition"
          @click="isMinimized = !isMinimized"
        >
          <i
            class="fa-solid text-[10px]"
            :class="isMinimized ? 'fa-chevron-up' : 'fa-chevron-down'"
          ></i>
        </button>
      </div>
    </div>

    <!-- Docker terminal: shell tab only -->
    <div
      v-show="!isMinimized && activeTab === 'shell'"
      ref="terminalContainer"
      class="flex-1 p-1 bg-[#0c101c] overflow-hidden select-text"
    ></div>

    <!-- Original independent kernel output -->
    <div
      v-show="!isMinimized && activeTab === 'kernel'"
      ref="outputRef"
      class="flex-1 p-3 overflow-y-auto font-mono text-[11px] leading-5 text-slate-300 bg-[#060910] space-y-1 select-text"
    >
      <div v-for="log in visibleLogs" :key="log.id">
        <div
          v-if="log.type === 'command'"
          class="flex items-center gap-2 text-slate-200 font-semibold mt-1"
        >
          <span class="text-cyan-400 font-bold">{{ log.prompt }}</span>
          <span>{{ log.text }}</span>
        </div>

        <pre
          v-else-if="log.type === 'output'"
          class="text-slate-300 whitespace-pre-wrap pl-4"
        >{{ log.text }}</pre>

        <pre
          v-else-if="log.type === 'error'"
          class="text-rose-400 whitespace-pre-wrap pl-4"
        >{{ log.text }}</pre>

        <div
          v-else-if="log.type === 'meta'"
          class="text-[10px] text-slate-500 pl-4"
        >
          {{ log.text }}
        </div>
      </div>
    </div>
    <!-- Linter Problems output -->
    <div
      v-show="!isMinimized && activeTab === 'problems'"
      class="flex-1 flex flex-col overflow-hidden bg-[#060910]"
    >
      <div class="px-3 py-1.5 border-b border-slate-800/80 bg-[#0b101d] flex flex-wrap items-center justify-between gap-2 text-[11px]">
        <div class="flex flex-wrap items-center gap-1.5">
          <span
            v-for="(tool, key) in state.linterTools.value"
            :key="key"
            class="px-1.5 py-0.5 rounded font-mono text-[10px] border"
            :class="
              tool.available
                ? 'bg-emerald-950/50 text-emerald-300 border-emerald-500/30'
                : 'bg-slate-900 text-slate-500 border-slate-800'
            "
            :title="`${tool.label} (.${tool.extensions.join(', .')})`"
          >
            {{ tool.label }}
          </span>
        </div>
        <div class="flex items-center gap-1.5">
          <button
            type="button"
            :disabled="state.isLinting.value || !state.activeTabPath.value"
            class="px-2 py-0.5 rounded border border-slate-700 bg-slate-800 hover:bg-slate-700 text-slate-200 text-[10px] font-medium disabled:opacity-40 transition"
            @click="runActiveFileLint"
          >
            <i class="fa-solid fa-file-circle-check mr-1 text-indigo-400"></i>
            Lint File
          </button>
          <button
            type="button"
            :disabled="state.isLinting.value"
            class="px-2 py-0.5 rounded border border-indigo-500/40 bg-indigo-600/25 hover:bg-indigo-600/35 text-indigo-200 text-[10px] font-medium disabled:opacity-40 transition"
            @click="runProjectLint"
          >
            <i class="fa-solid fa-magnifying-glass-chart mr-1"></i>
            Lint Proyek
          </button>
        </div>
      </div>

      <div class="flex-1 overflow-y-auto p-2 space-y-1 font-mono text-[11px] select-text">
        <div v-if="state.isLinting.value" class="p-3 text-slate-400 flex items-center gap-2">
          <i class="fa-solid fa-circle-notch fa-spin text-indigo-400"></i>
          <span>Menjalankan pemeriksaan linter...</span>
        </div>

        <div
          v-else-if="state.diagnostics.value.length === 0"
          class="p-3 text-emerald-400/90 flex items-center gap-2 font-sans text-xs"
        >
          <i class="fa-solid fa-circle-check"></i>
          <span>Tidak ada masalah ditemukan. Simpan file atau klik <strong>Lint Proyek</strong> untuk memeriksa seluruh workspace.</span>
        </div>

        <button
          v-for="(item, idx) in state.diagnostics.value"
          :key="`${item.file}:${item.line}:${item.column}:${idx}`"
          type="button"
          class="w-full text-left flex items-start gap-2 rounded px-2 py-1.5 hover:bg-slate-800/70 transition"
          @click="jumpToDiagnostic(item.file, item.line, item.column)"
        >
          <i
            class="mt-0.5 text-[11px] shrink-0"
            :class="
              item.severity === 'error'
                ? 'fa-regular fa-circle-xmark text-rose-400'
                : 'fa-solid fa-triangle-exclamation text-amber-400'
            "
          ></i>
          <div class="min-w-0 flex-1 space-y-0.5">
            <div class="flex flex-wrap items-center gap-1.5">
              <span class="text-slate-200 break-words">{{ item.message }}</span>
              <span class="rounded bg-slate-800 px-1.5 py-0 text-[10px] text-indigo-300">
                {{ item.source }}
              </span>
              <span v-if="item.rule" class="text-[10px] text-slate-500">
                {{ item.rule }}
              </span>
            </div>
            <div class="text-[10px] text-slate-500">
              {{ item.file }}:{{ item.line }}:{{ item.column }}
            </div>
          </div>
        </button>
      </div>
    </div>
  </div>
</template>
