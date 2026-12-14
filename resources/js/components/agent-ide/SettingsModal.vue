<!-- Fitur: Panel chat dan pengaturan model
connect with ../../composables/useIdeApi.ts, ../../composables/useIdeState.ts, ../../pages/AgentIdeApp.vue -->
<script setup lang="ts">
import { inject, reactive, ref, watch } from 'vue';
import type { IdeApi, ProviderProbeResponse } from '@/composables/useIdeApi';
import type { useIdeState } from '@/composables/useIdeState';

const props = defineProps<{ isOpen: boolean }>();
const emit = defineEmits<{ close: [] }>();

const { api, state } = inject<{ api: IdeApi; state: ReturnType<typeof useIdeState> }>('ide')!;

const fields = [
  { key: 'gemini', label: 'Google Gemini API Key', placeholder: 'AIzaSy...' },
  { key: 'claude', label: 'Anthropic Claude API Key', placeholder: 'sk-ant-...' },
  { key: 'gpt', label: 'OpenAI API Key (GPT)', placeholder: 'sk-...' },
  { key: 'kimi', label: 'Moonshot Kimi API Key', placeholder: 'sk-...' },
  { key: 'deepseek', label: 'DeepSeek API Key', placeholder: 'sk-...' },
  { key: 'ollama_cloud', label: 'Ollama Cloud API Key (kosongkan untuk lokal)', placeholder: 'fe...' },
  { key: 'senopati', label: 'Senopati API Key (opsional jika server sudah diset)', placeholder: 'sk-...' },
];
const keys = reactive<Record<string, string>>({});
const probing = reactive<Record<string, boolean>>({});
const probeResults = reactive<Record<string, ProviderProbeResponse | null>>({});
const storageError = ref('');

watch(
  () => props.isOpen,
  (open) => {
    if (!open) return;
    storageError.value = '';
    try {
      fields.forEach((f) => {
        keys[f.key] = localStorage.getItem('agent_key_' + f.key) || '';
        probeResults[f.key] = null;
      });
    } catch {
      storageError.value = 'Browser memblokir penyimpanan API key. Izinkan penyimpanan situs lalu coba kembali.';
    }
  },
  { immediate: true },
);

async function testKey(providerKey: string) {
  probing[providerKey] = true;
  probeResults[providerKey] = null;
  try {
    const res = await api.testProviderConnection(providerKey, (keys[providerKey] || '').trim());
    probeResults[providerKey] = res;
    if (res.models && res.models.length > 0) {
      try {
        localStorage.setItem('agent_models_' + providerKey, JSON.stringify(res.models));
        window.dispatchEvent(new Event('ide:keys-updated'));
      } catch {
        // ignore storage errors
      }
    }
  } catch (err: any) {
    probeResults[providerKey] = {
      success: false,
      category: 'network',
      httpStatus: null,
      message: err?.message || 'Gagal menguji koneksi provider.',
      models: [],
      latencyMs: 0,
    };
  } finally {
    probing[providerKey] = false;
  }
}

function save() {
  storageError.value = '';
  try {
    fields.forEach((f) => {
      const v = (keys[f.key] || '').trim();
      localStorage.setItem('agent_key_' + f.key, v);
      if (f.key === 'ollama_cloud') localStorage.setItem('agent_key_ollama', v);
    });
  } catch {
    storageError.value = 'API key gagal disimpan. Periksa izin penyimpanan browser lalu coba kembali.';
    return;
  }
  state.pushToast('API Keys berhasil disimpan!');
  window.dispatchEvent(new Event('ide:keys-updated'));
  emit('close');
}
</script>

<template>
  <div v-if="isOpen" class="fixed inset-0 bg-black/70 backdrop-blur-sm z-50 flex items-center justify-center p-4">
    <div class="w-full max-w-lg max-h-[90vh] overflow-y-auto bg-[#0f172a] border border-slate-700 rounded-2xl shadow-2xl p-6 space-y-5">
      <div class="flex items-center justify-between border-b border-slate-800 pb-3">
        <div class="flex items-center gap-2">
          <i class="fa-solid fa-key text-amber-400"></i>
          <h3 class="font-bold text-sm text-slate-100">Kunci API Provider LLM</h3>
        </div>
        <button type="button" class="text-slate-400 hover:text-white" @click="emit('close')">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <p class="text-xs text-slate-400 leading-relaxed">
        Masukkan API key untuk provider AI yang ingin dipakai, lalu klik <strong>Tes</strong> untuk memeriksa koneksi dan memuat daftar model aktif.
      </p>

      <div class="space-y-3 text-xs">
        <div v-for="f in fields" :key="f.key" class="space-y-1">
          <label :for="'key-' + f.key" class="block font-medium text-slate-300">{{ f.label }}</label>
          <div class="flex items-center gap-2">
            <input
              :id="'key-' + f.key"
              v-model="keys[f.key]"
              type="password"
              autocomplete="off"
              :placeholder="f.placeholder"
              class="flex-1 bg-slate-900 border border-slate-700 rounded px-3 py-1.5 text-slate-200 outline-none focus:border-indigo-500"
            />
            <button
              type="button"
              :disabled="probing[f.key]"
              class="shrink-0 px-2.5 py-1.5 rounded border border-slate-700 bg-slate-800 hover:bg-slate-700 text-slate-200 text-[11px] font-medium disabled:opacity-50 transition"
              @click="testKey(f.key)"
            >
              <i
                v-if="probing[f.key]"
                class="fa-solid fa-circle-notch fa-spin mr-1 text-indigo-400"
              ></i>
              <i v-else class="fa-solid fa-plug-circle-check mr-1 text-indigo-400"></i>
              {{ probing[f.key] ? 'Menguji…' : 'Tes' }}
            </button>
          </div>
          <div
            v-if="probeResults[f.key]"
            class="rounded-md px-2.5 py-1.5 text-[11px] flex items-start gap-1.5 border"
            :class="
              probeResults[f.key]?.success && probeResults[f.key]?.category === 'ok'
                ? 'bg-emerald-950/40 border-emerald-500/30 text-emerald-300'
                : probeResults[f.key]?.category === 'model_missing'
                  ? 'bg-amber-950/40 border-amber-500/30 text-amber-200'
                  : 'bg-rose-950/40 border-rose-500/30 text-rose-300'
            "
          >
            <i
              class="mt-0.5 shrink-0 text-[10px]"
              :class="
                probeResults[f.key]?.success && probeResults[f.key]?.category === 'ok'
                  ? 'fa-solid fa-circle-check'
                  : probeResults[f.key]?.category === 'model_missing'
                    ? 'fa-solid fa-triangle-exclamation'
                    : 'fa-solid fa-circle-xmark'
              "
            ></i>
            <span class="break-words">
              {{ probeResults[f.key]?.message }}
              <span v-if="probeResults[f.key]?.latencyMs" class="opacity-75 font-mono">
                ({{ probeResults[f.key]?.latencyMs }}ms)
              </span>
            </span>
          </div>
        </div>
      </div>

      <p v-if="storageError" role="alert" class="text-xs text-red-300">{{ storageError }}</p>
      <div class="flex justify-end gap-2 pt-2 border-t border-slate-800">
        <button
          type="button"
          class="px-3 py-2 border border-slate-700 bg-slate-800 hover:bg-slate-700 text-slate-300 rounded-lg text-xs font-medium transition"
          @click="emit('close')"
        >
          Batal
        </button>
        <button
          type="button"
          class="px-4 py-2 bg-indigo-600 hover:bg-indigo-500 text-white rounded-lg text-xs font-semibold transition"
          @click="save"
        >
          Simpan Kunci API
        </button>
      </div>
    </div>
  </div>
</template>
