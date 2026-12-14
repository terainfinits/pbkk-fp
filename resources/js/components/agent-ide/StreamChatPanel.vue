<!-- Fitur: Chat SSE Streaming real-time di IDE
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ./ChatPanel.vue -->
<script setup lang="ts">
import { inject, nextTick, ref } from 'vue';
import type { IdeApi } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

export interface StreamStartOptions {
  provider: string;
  model: string;
  apiKey: string;
}

interface StreamMessage {
  id: number;
  role: 'user' | 'assistant';
  content: string;
  streaming?: boolean;
  notice?: string | null;
  error?: string | null;
  provider?: string;
  model?: string;
}

const { api, state } = inject<{
  api: IdeApi;
  state: ReturnType<typeof useIdeState>;
}>('ide')!;

const messages = ref<StreamMessage[]>([]);
const sessionId = ref<number | null>(null);
const isStreaming = ref(false);
const listRef = ref<HTMLDivElement | null>(null);
let seq = 0;
let activeController: AbortController | null = null;

function csrf(): string {
  if (typeof document === 'undefined') return '';
  return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';
}

function scrollBottom() {
  nextTick(() => {
    if (listRef.value) {
      listRef.value.scrollTop = listRef.value.scrollHeight;
    }
  });
}

function clearChat() {
  stopStreaming();
  messages.value = [];
  sessionId.value = null;
}

function stopStreaming() {
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
  isStreaming.value = false;
  messages.value.forEach((m) => {
    m.streaming = false;
  });
}

async function sendPrompt(text: string, options: StreamStartOptions): Promise<boolean> {
  const trimmed = text.trim();
  if (!trimmed || isStreaming.value) return false;

  const activeTab = state.openTabs.find((t) => t.path === state.activeTabPath.value);
  const history = messages.value
    .filter((m) => !m.error && m.content.trim() !== '')
    .slice(-10)
    .map((m) => ({ role: m.role, content: m.content }));

  messages.value.push({
    id: ++seq,
    role: 'user',
    content: trimmed,
  });

  const assistantMsg: StreamMessage = {
    id: ++seq,
    role: 'assistant',
    content: '',
    streaming: true,
    provider: options.provider,
    model: options.model,
  };
  messages.value.push(assistantMsg);
  const reactiveAssistant = messages.value[messages.value.length - 1];
  scrollBottom();

  isStreaming.value = true;
  activeController = new AbortController();

  try {
    const response = await fetch(api.agentStreamUrl(), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf(),
        Accept: 'text/event-stream',
      },
      body: JSON.stringify({
        provider: options.provider,
        model: options.model,
        apiKey: options.apiKey,
        prompt: trimmed,
        targetDirectory: state.targetDirectory.value || '',
        targetFile: activeTab?.path || '',
        currentCode: activeTab?.content || '',
        history,
        sessionId: sessionId.value,
      }),
      signal: activeController.signal,
    });

    if (!response.ok || !response.body) {
      const errText = await response.text().catch(() => '');
      throw new Error(errText || `HTTP ${response.status}`);
    }

    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let currentEvent = 'message';

    const processLine = (line: string) => {
      if (line.startsWith('event:')) {
        currentEvent = line.slice(6).trim();
        return;
      }
      if (!line.startsWith('data:')) return;
      const raw = line.slice(5).trim();
      if (!raw) return;

      try {
        const data = JSON.parse(raw) as Record<string, any>;
        if (currentEvent === 'meta' && typeof data.sessionId === 'number') {
          sessionId.value = data.sessionId;
        } else if (currentEvent === 'delta' && typeof data.text === 'string') {
          reactiveAssistant.content += data.text;
          scrollBottom();
        } else if (currentEvent === 'done') {
          if (typeof data.sessionId === 'number') sessionId.value = data.sessionId;
          if (data.fallbackNotice) reactiveAssistant.notice = String(data.fallbackNotice);
          reactiveAssistant.streaming = false;
        } else if (currentEvent === 'error') {
          reactiveAssistant.error = String(data.message || 'Streaming gagal.');
          reactiveAssistant.streaming = false;
        }
      } catch {
        // ignore malformed chunk
      }
    };

    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      let idx = buffer.indexOf('\n');
      while (idx !== -1) {
        const line = buffer.slice(0, idx).replace(/\r$/, '');
        buffer = buffer.slice(idx + 1);
        processLine(line);
        idx = buffer.indexOf('\n');
      }
    }
    if (buffer.trim() !== '') {
      processLine(buffer.trim());
    }
    reactiveAssistant.streaming = false;
    return true;
  } catch (err: any) {
    if (err?.name === 'AbortError') {
      reactiveAssistant.notice = 'Streaming dihentikan.';
    } else {
      reactiveAssistant.error = err?.message || 'Gagal memulai streaming chat.';
    }
    reactiveAssistant.streaming = false;
    return false;
  } finally {
    isStreaming.value = false;
    activeController = null;
    scrollBottom();
  }
}

defineExpose({ sendPrompt, stopStreaming, isStreaming });
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col bg-[#0b0f1a]">
    <div class="flex items-center justify-between border-b border-slate-800/80 bg-[#0c111e] px-3 py-1.5 text-[11px]">
      <span class="flex items-center gap-1.5 text-slate-300 font-medium">
        <i class="fa-solid fa-bolt text-amber-400 text-[10px]"></i>
        Chat Streaming (SSE)
      </span>
      <div class="flex items-center gap-1.5">
        <button
          v-if="isStreaming"
          type="button"
          class="rounded border border-rose-500/40 bg-rose-950/40 px-2 py-0.5 text-[10px] text-rose-300 hover:bg-rose-900/50 transition"
          @click="stopStreaming"
        >
          <i class="fa-solid fa-stop mr-1 text-[9px]"></i>Stop
        </button>
        <button
          v-if="messages.length > 0 && !isStreaming"
          type="button"
          class="rounded border border-slate-700 bg-slate-800/80 px-2 py-0.5 text-[10px] text-slate-300 hover:bg-slate-700 transition"
          @click="clearChat"
        >
          Sesi Baru
        </button>
      </div>
    </div>

    <div ref="listRef" class="flex-1 overflow-y-auto p-3 space-y-3 text-xs select-text">
      <div
        v-if="messages.length === 0"
        class="rounded-xl border border-slate-800 bg-[#0e1424] p-3.5 text-slate-400 space-y-1.5"
      >
        <p class="font-semibold text-slate-200 flex items-center gap-1.5">
          <i class="fa-solid fa-bolt text-indigo-400"></i>
          Mode Chat Streaming Real-Time
        </p>
        <p class="text-[11px] leading-relaxed">
          Kirim pertanyaan kode untuk menerima jawaban mengalir per token (SSE) secara langsung dengan konteks file aktif Anda.
        </p>
      </div>

      <div
        v-for="msg in messages"
        :key="msg.id"
        class="flex flex-col gap-1"
        :class="msg.role === 'user' ? 'items-end' : 'items-start'"
      >
        <div
          v-if="msg.role === 'user'"
          class="max-w-[88%] rounded-xl bg-indigo-600 px-3 py-2 text-white whitespace-pre-wrap break-words"
        >
          {{ msg.content }}
        </div>
        <div
          v-else
          class="w-full rounded-xl border border-slate-800 bg-[#0e1424] p-3 space-y-1.5"
        >
          <div class="flex items-center justify-between text-[10px] text-slate-400">
            <span class="font-mono text-indigo-300">{{ msg.provider }} · {{ msg.model }}</span>
            <span v-if="msg.streaming" class="text-amber-300 flex items-center gap-1">
              <i class="fa-solid fa-circle-notch fa-spin text-[9px]"></i>Streaming…
            </span>
          </div>
          <div v-if="msg.error" class="text-rose-300 text-[11px] whitespace-pre-wrap break-words">
            {{ msg.error }}
          </div>
          <div v-else class="text-slate-200 whitespace-pre-wrap break-words leading-relaxed font-sans">
            {{ msg.content }}<span v-if="msg.streaming" class="inline-block w-1.5 h-3.5 ml-0.5 bg-indigo-400 animate-pulse align-middle"></span>
          </div>
          <p v-if="msg.notice" class="text-[10px] text-amber-300/90 border-t border-slate-800 pt-1">
            {{ msg.notice }}
          </p>
        </div>
      </div>
    </div>
  </div>
</template>
