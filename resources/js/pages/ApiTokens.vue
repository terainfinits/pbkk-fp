<!-- Fitur: API chat bertoken dan log penggunaan (Manajemen token Sanctum & log UI)
connect with ../../app/Http/Controllers/ApiTokenController.php, ../../routes/web.php, ./Projects.vue -->
<script setup lang="ts">
import { isLight, toggleTheme } from '@/composables/useTheme';
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';

interface TokenItem {
  id: number;
  name: string;
  abilities: string[];
  last_used_at: string | null;
  expires_at: string | null;
  expired: boolean;
  created_at: string | null;
}

interface ChatLogItem {
  id: number;
  prompt: string;
  ai_response: string;
  model_used: string;
  tokens_consumed: number | null;
  created_at: string | null;
}

interface ApiStats {
  total_requests: number;
  total_tokens: number;
  active_tokens: number;
  last_model: string | null;
}

const props = defineProps<{
  tokens: TokenItem[];
  logs: ChatLogItem[];
  stats: ApiStats;
  appUrl: string;
}>();

const tokenName = ref('');
const expiresDays = ref<number>(7);
const creating = ref(false);
const createError = ref('');
const newlyCreatedToken = ref('');
const copied = ref(false);
const revokingId = ref<number | null>(null);
const logSearch = ref('');
const expandedLogId = ref<number | null>(null);

function csrfToken(): string {
  if (typeof document === 'undefined') return '';
  const cookie = document.cookie
    .split('; ')
    .find((entry) => entry.startsWith('XSRF-TOKEN='))
    ?.slice('XSRF-TOKEN='.length);
  if (!cookie) return '';
  try {
    return decodeURIComponent(cookie);
  } catch {
    return cookie;
  }
}

const filteredLogs = computed(() => {
  const q = logSearch.value.trim().toLowerCase();
  if (!q) return props.logs;
  return props.logs.filter(
    (item) =>
      item.prompt.toLowerCase().includes(q) ||
      item.ai_response.toLowerCase().includes(q) ||
      item.model_used.toLowerCase().includes(q),
  );
});

const curlExample = computed(() => {
  const bearer = newlyCreatedToken.value || '<TOKEN_SANCTUM_ANDA>';
  return `curl -X POST ${props.appUrl}/api/chat-ai \\
  -H "Authorization: Bearer ${bearer}" \\
  -H "Accept: application/json" \\
  -H "Content-Type: application/json" \\
  -d '{"prompt":"Jelaskan middleware di Laravel!"}'`;
});

const curlStreamExample = computed(() => {
  const bearer = newlyCreatedToken.value || '<TOKEN_SANCTUM_ANDA>';
  return `curl -N -X POST ${props.appUrl}/api/chat-ai/stream \\
  -H "Authorization: Bearer ${bearer}" \\
  -H "Accept: text/event-stream" \\
  -H "Content-Type: application/json" \\
  -d '{"prompt":"Buatkan contoh middleware Laravel"}'`;
});

async function createToken() {
  creating.value = true;
  createError.value = '';
  newlyCreatedToken.value = '';
  try {
    const res = await fetch('/api-tokens', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': csrfToken(),
        Accept: 'application/json',
      },
      body: JSON.stringify({
        name: tokenName.value,
        expires_days: expiresDays.value,
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data.message || data.error || `HTTP ${res.status}`);
    }
    newlyCreatedToken.value = data.plainTextToken || '';
    tokenName.value = '';
    await router.reload({ only: ['tokens', 'stats'] });
  } catch (e) {
    createError.value = String(e instanceof Error ? e.message : e);
  } finally {
    creating.value = false;
  }
}

async function revokeToken(id: number) {
  if (!confirm('Cabut token ini? Klien yang memakai token ini tidak akan bisa mengakses API lagi.')) {
    return;
  }
  revokingId.value = id;
  try {
    const res = await fetch(`/api-tokens/${id}`, {
      method: 'DELETE',
      headers: {
        'X-XSRF-TOKEN': csrfToken(),
        Accept: 'application/json',
      },
    });
    if (!res.ok) {
      const data = await res.json().catch(() => ({}));
      throw new Error(data.message || `HTTP ${res.status}`);
    }
    await router.reload({ only: ['tokens', 'stats'] });
  } catch (e) {
    createError.value = String(e instanceof Error ? e.message : e);
  } finally {
    revokingId.value = null;
  }
}

async function copyText(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    copied.value = true;
    setTimeout(() => {
      copied.value = false;
    }, 2000);
  } catch {
    // ignore clipboard restrictions
  }
}
</script>

<template>
  <Head title="API Hub — Token & Log" />
  <div class="min-h-screen bg-[#090d16] text-slate-200 antialiased">
    <header class="border-b border-slate-800/80 bg-[#0e1424] px-5">
      <div class="mx-auto flex h-14 max-w-5xl items-center justify-between">
        <div class="flex items-center gap-3">
          <a href="/projects" class="flex items-center gap-2.5">
            <div class="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-tr from-blue-600 via-indigo-600 to-purple-500 text-white shadow-md shadow-indigo-500/20">
              <i class="fa-solid fa-atom text-sm"></i>
            </div>
            <span class="font-bold text-sm tracking-tight text-white">
              MAGENTIC <span class="text-indigo-300">API HUB</span>
            </span>
          </a>
        </div>
        <div class="flex items-center gap-2">
          <a
            href="/projects"
            class="rounded-md border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs font-medium text-slate-200 transition hover:bg-slate-800"
          >
            <i class="fa-regular fa-folder mr-1.5"></i>Proyek
          </a>
          <a
            href="/ide"
            class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500"
          >
            <i class="fa-solid fa-code mr-1.5"></i>IDE
          </a>
          <button
            type="button"
            :title="isLight ? 'Pakai mode gelap' : 'Pakai mode terang'"
            class="rounded-md px-2.5 py-1.5 text-xs text-slate-400 transition hover:text-slate-100"
            @click="toggleTheme"
          >
            <i :class="isLight ? 'fa-solid fa-moon' : 'fa-solid fa-sun'"></i>
          </button>
        </div>
      </div>
    </header>

    <main class="mx-auto max-w-5xl px-5 py-8 space-y-8">
      <div>
        <h1 class="text-2xl font-bold text-white">Secure LLM Chat API Hub</h1>
        <p class="mt-1 text-sm text-slate-400">
          Kelola Bearer Token Sanctum untuk <code class="font-mono text-indigo-300">POST /api/chat-ai</code> &amp; <code class="font-mono text-indigo-300">POST /api/chat-ai/stream</code> serta pantau riwayat penggunaan API Anda.
        </p>
      </div>

      <!-- Summary stats -->
      <section class="grid gap-3 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4">
          <p class="text-[11px] uppercase tracking-wider text-slate-500">Token Aktif</p>
          <p class="mt-1 text-2xl font-bold text-white">{{ stats.active_tokens }}</p>
        </div>
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4">
          <p class="text-[11px] uppercase tracking-wider text-slate-500">Total Request</p>
          <p class="mt-1 text-2xl font-bold text-white">{{ stats.total_requests }}</p>
        </div>
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4">
          <p class="text-[11px] uppercase tracking-wider text-slate-500">Total Token LLM</p>
          <p class="mt-1 text-2xl font-bold text-indigo-300">{{ stats.total_tokens.toLocaleString() }}</p>
        </div>
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4">
          <p class="text-[11px] uppercase tracking-wider text-slate-500">Model Terakhir</p>
          <p class="mt-1 truncate font-mono text-sm font-semibold text-emerald-300">
            {{ stats.last_model || '—' }}
          </p>
        </div>
      </section>

      <!-- Create token -->
      <section class="rounded-xl border border-slate-800 bg-[#0e1424] p-5 space-y-4">
        <h2 class="text-sm font-semibold text-white">Buat Token Sanctum Baru</h2>
        <form class="flex flex-wrap gap-3" @submit.prevent="createToken">
          <input
            v-model="tokenName"
            type="text"
            required
            maxlength="80"
            placeholder="Nama token (mis. demo-postman, mobile-app)…"
            class="min-w-[220px] flex-1 rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-indigo-400"
          />
          <select
            v-model.number="expiresDays"
            aria-label="Masa berlaku token"
            class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-slate-200 outline-none focus:border-indigo-400"
          >
            <option :value="1">Berlaku 1 hari</option>
            <option :value="7">Berlaku 7 hari</option>
            <option :value="30">Berlaku 30 hari</option>
            <option :value="90">Berlaku 90 hari</option>
          </select>
          <button
            type="submit"
            :disabled="creating"
            class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-500 disabled:opacity-60"
          >
            {{ creating ? 'Membuat…' : 'Buat Token' }}
          </button>
        </form>
        <p v-if="createError" class="text-xs text-rose-400">{{ createError }}</p>

        <div
          v-if="newlyCreatedToken"
          class="rounded-lg border border-emerald-500/40 bg-emerald-950/30 p-3.5 space-y-2"
        >
          <p class="text-xs font-semibold text-emerald-300">
            <i class="fa-solid fa-circle-check mr-1"></i>
            Token berhasil dibuat! Salin sekarang karena hanya ditampilkan sekali:
          </p>
          <div class="flex items-center gap-2">
            <code class="flex-1 overflow-x-auto rounded bg-slate-950 px-3 py-2 font-mono text-xs text-emerald-200 select-all">
              {{ newlyCreatedToken }}
            </code>
            <button
              type="button"
              class="shrink-0 rounded-md bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-500 transition"
              @click="copyText(newlyCreatedToken)"
            >
              {{ copied ? 'Tersalin!' : 'Salin' }}
            </button>
          </div>
        </div>

        <!-- Token list -->
        <div class="pt-2">
          <h3 class="mb-2 text-xs font-semibold uppercase tracking-wider text-slate-500">Daftar Token</h3>
          <div v-if="tokens.length === 0" class="rounded-lg border border-dashed border-slate-700 p-4 text-center text-xs text-slate-400">
            Belum ada token Sanctum. Buat token di atas untuk mulai menggunakan API.
          </div>
          <ul v-else class="divide-y divide-slate-800 rounded-lg border border-slate-800 bg-slate-900/50">
            <li
              v-for="t in tokens"
              :key="t.id"
              class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-xs"
            >
              <div class="min-w-0 space-y-0.5">
                <div class="flex items-center gap-2">
                  <span class="font-semibold text-white">{{ t.name }}</span>
                  <span
                    class="rounded px-1.5 py-0.5 text-[10px] font-semibold"
                    :class="t.expired ? 'bg-rose-500/20 text-rose-300' : 'bg-emerald-500/20 text-emerald-300'"
                  >
                    {{ t.expired ? 'Kedaluwarsa' : 'Aktif' }}
                  </span>
                </div>
                <p class="text-[11px] text-slate-400">
                  Dibuat: {{ t.created_at || '—' }} · Kedaluwarsa: {{ t.expires_at || 'Tidak ada' }} · Terakhir dipakai: {{ t.last_used_at || 'Belum pernah' }}
                </p>
              </div>
              <button
                type="button"
                :disabled="revokingId === t.id"
                class="rounded-md border border-rose-900/60 bg-rose-950/40 px-2.5 py-1.5 text-xs text-rose-300 hover:bg-rose-900/50 disabled:opacity-50 transition"
                @click="revokeToken(t.id)"
              >
                <i class="fa-regular fa-trash-can mr-1"></i>
                {{ revokingId === t.id ? 'Mencabut…' : 'Cabut' }}
              </button>
            </li>
          </ul>
        </div>
      </section>

      <!-- Curl examples -->
      <section class="grid gap-4 md:grid-cols-2">
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4 space-y-2">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold text-slate-200">Contoh JSON (`POST /api/chat-ai`)</h3>
            <button type="button" class="text-[11px] text-indigo-300 hover:underline" @click="copyText(curlExample)">Salin</button>
          </div>
          <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-[11px] text-slate-300 select-all">{{ curlExample }}</pre>
        </div>
        <div class="rounded-xl border border-slate-800 bg-[#0e1424] p-4 space-y-2">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold text-slate-200">Contoh SSE Streaming (`POST /api/chat-ai/stream`)</h3>
            <button type="button" class="text-[11px] text-indigo-300 hover:underline" @click="copyText(curlStreamExample)">Salin</button>
          </div>
          <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-[11px] text-slate-300 select-all">{{ curlStreamExample }}</pre>
        </div>
      </section>

      <!-- Logs -->
      <section class="rounded-xl border border-slate-800 bg-[#0e1424] p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="text-sm font-semibold text-white">Riwayat Log API (`ai_chat_logs`)</h2>
          <input
            v-model="logSearch"
            type="search"
            placeholder="Cari prompt, jawaban, atau model…"
            class="w-full sm:w-64 rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs text-slate-200 outline-none focus:border-indigo-400"
          />
        </div>

        <div v-if="filteredLogs.length === 0" class="rounded-lg border border-dashed border-slate-700 p-6 text-center text-xs text-slate-400">
          Belum ada catatan panggilan API.
        </div>
        <div v-else class="space-y-2">
          <div
            v-for="log in filteredLogs"
            :key="log.id"
            class="rounded-lg border border-slate-800 bg-slate-900/50 p-3 text-xs space-y-1.5"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2">
                <span class="rounded bg-indigo-500/20 px-1.5 py-0.5 font-mono text-[10px] text-indigo-300">
                  #{{ log.id }}
                </span>
                <span class="font-mono text-[11px] text-emerald-300">{{ log.model_used }}</span>
                <span v-if="log.tokens_consumed !== null" class="text-[11px] text-slate-400">
                  {{ log.tokens_consumed }} token
                </span>
              </div>
              <div class="flex items-center gap-2 text-[11px] text-slate-500">
                <span>{{ log.created_at }}</span>
                <button
                  type="button"
                  class="text-indigo-300 hover:underline"
                  @click="expandedLogId = expandedLogId === log.id ? null : log.id"
                >
                  {{ expandedLogId === log.id ? 'Ringkas' : 'Detail' }}
                </button>
              </div>
            </div>
            <p class="font-medium text-slate-100 break-words">{{ log.prompt }}</p>
            <p
              class="text-slate-400 whitespace-pre-wrap break-words"
              :class="expandedLogId === log.id ? '' : 'line-clamp-2'"
            >
              {{ log.ai_response }}
            </p>
          </div>
        </div>
      </section>
    </main>
  </div>
</template>
