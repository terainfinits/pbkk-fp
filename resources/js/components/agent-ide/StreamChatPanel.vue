<!-- Fitur: Chat SSE Streaming real-time di IDE
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ./ChatPanel.vue -->
<script setup lang="ts">
import { inject, nextTick, ref, onBeforeUnmount, onMounted } from 'vue';
import { marked } from 'marked';
import DOMPurify from 'dompurify';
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

interface ChatSessionItem {
  id: number;
  title: string;
  provider?: string;
  model?: string;
  messages_count?: number;
  created_at: string;
  updated_at: string;
}

/* ─── Riwayat sesi chat (disimpan di database) + pencarian ─── */
const sessions = ref<ChatSessionItem[]>([]);
const sessionSearchQuery = ref('');
const isLoadingSessions = ref(false);
let searchDebounceTimer: ReturnType<typeof setTimeout> | null = null;
let sessionsRequestSeq = 0;

async function loadSessions(search = sessionSearchQuery.value.trim()) {
  const requestId = ++sessionsRequestSeq;
  isLoadingSessions.value = true;
  try {
    const res = await api.fetchChatSessions(search);
    // Abaikan respons lama jika pengguna sudah mengetik kata kunci baru.
    if (requestId !== sessionsRequestSeq) return;
    if (res?.success && Array.isArray(res.sessions)) {
      sessions.value = res.sessions;
    }
  } catch (e) {
    console.error('Gagal memuat riwayat sesi chat:', e);
  } finally {
    if (requestId === sessionsRequestSeq) isLoadingSessions.value = false;
  }
}

function onSearchInput() {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
  searchDebounceTimer = setTimeout(() => {
    loadSessions(sessionSearchQuery.value.trim());
  }, 250);
}

function clearSearch() {
  sessionSearchQuery.value = '';
  loadSessions('');
}

async function selectSession(id: number) {
  if (isStreaming.value || sessionId.value === id) return;
  try {
    const res = await api.fetchChatSession(id);
    if (res?.success && res.session) {
      sessionId.value = res.session.id;
      messages.value = (res.session.messages || []).map((m: any) => ({
        id: ++seq,
        role: m.role === 'user' ? 'user' : 'assistant',
        content: m.content || '',
        provider: res.session.provider || undefined,
        model: res.session.model || undefined,
      }));
      scrollBottom();
    }
  } catch (e: any) {
    state.pushToast('Gagal memuat percakapan: ' + (e?.message || 'error'), true);
  }
}

function onSessionChange(e: Event) {
  const val = (e.target as HTMLSelectElement).value;
  if (!val) {
    clearChat();
  } else {
    selectSession(Number(val));
  }
}

function exportCurrentSession() {
  if (!sessionId.value) return;
  const a = document.createElement('a');
  a.href = api.exportChatUrl(sessionId.value);
  a.target = '_blank';
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  state.pushToast('Mengunduh riwayat percakapan (.md)...');
}

async function deleteCurrentSession() {
  if (!sessionId.value || isStreaming.value) return;
  const idToDelete = sessionId.value;
  if (!confirm('Hapus riwayat percakapan ini?')) return;
  try {
    await api.deleteChatSession(idToDelete);
    sessions.value = sessions.value.filter((s) => s.id !== idToDelete);
    clearChat();
    state.pushToast('Percakapan dihapus.');
  } catch {
    state.pushToast('Gagal menghapus percakapan.', true);
  }
}

onMounted(() => loadSessions(''));
onBeforeUnmount(() => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
});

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

// Fungsi helper untuk merender Markdown dan mensanitasinya secara aman
function renderMarkdown(content: string): string {
  if (!content) return '';
  try {
    const rawHtml = marked.parse(content, { async: false, gfm: true }) as string;
    return DOMPurify.sanitize(rawHtml);
  } catch {
    return content;
  }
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
    // Sesi baru / jumlah pesan berubah, segarkan daftar (tetap menghormati kata kunci).
    void loadSessions();
  }
}

defineExpose({ sendPrompt, stopStreaming, isStreaming });
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col bg-[#0b0f1a]">
    <div class="flex items-center justify-between border-b border-slate-800/80 bg-[#0c111e] px-3 py-1.5 text-[11px]">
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

    <!-- Riwayat percakapan: cari, pilih, ekspor, hapus -->
    <div class="space-y-1.5 border-b border-slate-800/80 bg-[#0c111e] px-3 py-2">
      <div class="relative">
        <i class="fa-solid fa-magnifying-glass absolute left-2 top-2 text-[10px] text-slate-500"></i>
        <input
          v-model="sessionSearchQuery"
          type="text"
          aria-label="Cari riwayat percakapan"
          placeholder="Cari riwayat percakapan..."
          class="w-full rounded border border-slate-700/80 bg-slate-900 px-2 py-1 pl-6 pr-6 text-[11px] text-slate-200 placeholder-slate-500 outline-none transition focus:border-indigo-500"
          @input="onSearchInput"
          @keydown.esc.stop.prevent="clearSearch"
        />
        <button
          v-if="sessionSearchQuery"
          type="button"
          aria-label="Hapus kata kunci"
          class="absolute right-2 top-1.5 text-[10px] text-slate-500 hover:text-slate-300"
          @click="clearSearch"
        >
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
      <div class="flex items-center gap-1.5">
        <select
          :value="sessionId || ''"
          :disabled="isStreaming"
          aria-label="Pilih percakapan"
          class="min-w-0 flex-1 truncate rounded border border-slate-700/80 bg-slate-900 px-2 py-1 text-[11px] text-slate-200 outline-none transition focus:border-indigo-500 disabled:opacity-50"
          @change="onSessionChange"
        >
          <option value="" class="bg-slate-900 text-slate-400">✨ Percakapan Baru</option>
          <option
            v-for="s in sessions"
            :key="s.id"
            :value="s.id"
            class="bg-slate-900 text-slate-200"
          >
            💬 {{ s.title }} ({{ s.messages_count ?? 0 }} pesan)
          </option>
          <option
            v-if="sessions.length === 0 && sessionSearchQuery && !isLoadingSessions"
            disabled
            class="bg-slate-900 italic text-slate-500"
          >
            (Tidak ditemukan percakapan yang cocok)
          </option>
        </select>
        <button
          type="button"
          :disabled="!sessionId"
          title="Ekspor percakapan (.md)"
          aria-label="Ekspor percakapan"
          class="shrink-0 rounded border border-slate-700 bg-slate-800/80 px-2 py-1 text-[10px] text-slate-300 transition hover:bg-slate-700 disabled:opacity-40"
          @click="exportCurrentSession"
        >
          <i class="fa-solid fa-file-arrow-down"></i>
        </button>
        <button
          type="button"
          :disabled="!sessionId || isStreaming"
          title="Hapus percakapan"
          aria-label="Hapus percakapan"
          class="shrink-0 rounded border border-slate-700 bg-slate-800/80 px-2 py-1 text-[10px] text-slate-300 transition hover:bg-rose-900/50 hover:text-rose-300 disabled:opacity-40"
          @click="deleteCurrentSession"
        >
          <i class="fa-regular fa-trash-can"></i>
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
          <!-- Render Markdown menggunakan kelas .markdown-body -->
          <div
            v-else
            class="markdown-body text-slate-200 leading-relaxed font-sans"
            v-html="renderMarkdown(msg.content)"
          ></div>
          <!-- Kursor berkedip ketika masih proses streaming -->
          <span v-if="msg.streaming" class="inline-block w-1.5 h-3.5 ml-0.5 bg-indigo-400 animate-pulse align-middle"></span>

          <p v-if="msg.notice" class="text-[10px] text-amber-300/90 border-t border-slate-800 pt-1">
            {{ msg.notice }}
          </p>
        </div>
      </div>
    </div>
  </div>
</template>
