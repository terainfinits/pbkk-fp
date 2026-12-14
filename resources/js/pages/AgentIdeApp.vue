<!-- Fitur: Halaman IDE dan navigasi
connect with ../../../app/Http/Controllers/AgentIdeController.php, ../app.ts, ../components/agent-ide/ChatPanel.vue
connect with ../components/agent-ide/CreateModal.vue, ../components/agent-ide/EditorPane.vue, ../components/agent-ide/FileDropZone.vue
connect with ../components/agent-ide/HarnessPanel.vue, ../components/agent-ide/HeaderNav.vue, ../components/agent-ide/SettingsModal.vue
connect with ../components/agent-ide/SidebarExplorer.vue, ../components/agent-ide/ToastStack.vue, ../composables/useIdeApi.ts
connect with ../composables/useIdeState.ts -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import HeaderNav from '@/components/agent-ide/HeaderNav.vue';
import SidebarExplorer from '@/components/agent-ide/SidebarExplorer.vue';
import EditorPane from '@/components/agent-ide/EditorPane.vue';
import ChatPanel, { type ChatMode } from '@/components/agent-ide/ChatPanel.vue';
import StreamChatPanel from '@/components/agent-ide/StreamChatPanel.vue';
import ComparePanel from '@/components/agent-ide/ComparePanel.vue';
import HarnessPanel from '@/components/agent-ide/HarnessPanel.vue';
import SettingsModal from '@/components/agent-ide/SettingsModal.vue';
import CreateModal from '@/components/agent-ide/CreateModal.vue';
import ToastStack from '@/components/agent-ide/ToastStack.vue';
import FileDropZone from '@/components/agent-ide/FileDropZone.vue';
import {
    createIdeApi,
    defaultRoutes,
    type IdeRoutes,
} from '@/composables/useIdeApi';
import { useIdeState } from '@/composables/useIdeState';

type Project = {
    id: string;
    name: string;
    workspace: number | null;
    reason: string | null;
};
const props = withDefaults(
    defineProps<{
        projects: Project[];
        owner: number;
        routes?: Partial<IdeRoutes>;
        senopatiConfigured?: boolean;
    }>(),
    {
        routes: () => ({}),
        senopatiConfigured: false,
    },
);

const routes: IdeRoutes = { ...defaultRoutes, ...props.routes };
const storageKey = 'ide.project.' + props.owner;
const queryProject = new URLSearchParams(
    window.location.search,
).get('project');
const project = ref(
    props.projects.find((p) => p.id === queryProject) ??
        props.projects.find((p) => p.id === localStorage.getItem(storageKey)) ??
        props.projects[0],
);
const api = createIdeApi(routes, project.value.id);
const pending = ref('');
const saving = ref(false);
function changeProject(event: Event) {
    const select = event.target as HTMLSelectElement;
    pending.value = select.value;
    select.value = project.value.id;
    if (!state.openTabs.some((t) => t.isDirty)) switchProject(false);
}
async function saveDirty() {
    for (const tab of state.openTabs.filter((t) => t.isDirty)) {
        const content = tab.content;
        const result = await api.saveFile(tab.path, content);
        if (!result.success) throw new Error(result.error);
        if (tab.content !== content)
            throw new Error('Isi editor berubah saat menyimpan. Coba lagi.');
        tab.isDirty = false;
    }
}
async function switchProject(save: boolean) {
    saving.value = true;
    try {
        if (save)
            for (const t of state.openTabs.filter((t) => t.isDirty)) {
                const result = await api.saveFile(t.path, t.content);
                if (!result.success) throw new Error(result.error);
                t.isDirty = false;
            }
        localStorage.setItem(storageKey, pending.value);
        const url = new URL(location.href);
        url.searchParams.set('project', pending.value);
        window.history.replaceState(null, '', url.toString());
        location.reload();
    } catch (e) {
        state.pushToast(String(e), true);
    } finally {
        saving.value = false;
    }
}
async function refreshFiles(paths: string[]) {
    void refreshProject().catch((e) => state.pushToast(String(e), true));
    window.dispatchEvent(new Event('ide:refresh-tree'));
    window.dispatchEvent(new Event('ide:git-refresh'));
    for (const t of state.openTabs.filter(
        (t) => paths.includes(t.path) && !t.isDirty,
    )) {
        const result = await api.readFile(t.path);
        if (t.isDirty) continue;
        if (result.success) t.content = result.content;
        else if (result.error === 'File not found or access denied') {
            state.openTabs.splice(state.openTabs.indexOf(t), 1);
            if (state.activeTabPath.value === t.path)
                state.activeTabPath.value = state.openTabs[0]?.path ?? '';
        }
    }
    if (paths.length > 0) {
        const target = paths[0];
        if (!state.openTabs.some((t) => t.path === target)) {
            window.dispatchEvent(
                new CustomEvent('ide:open-file', { detail: target }),
            );
        } else {
            state.activeTabPath.value = target;
        }
    }
}
async function refreshProject() {
    const response = await fetch('/ide/api/projects', {
        headers: { Accept: 'application/json' },
    });
    if (response.ok) {
        const list: Project[] = await response.json();
        const updated = list.find((p) => p.id === project.value.id);
        if (updated) project.value = updated;
    }
}
const state = useIdeState();

// Modals
const isSettingsOpen = ref(false);
const harness = ref<InstanceType<typeof HarnessPanel>>();
const streamChat = ref<InstanceType<typeof StreamChatPanel>>();
async function startAgent(
    text: string,
    options?: { provider?: string; model?: string; apiKey?: string },
) {
    return (await harness.value?.start(text, options)) ?? false;
}
async function startStream(
    text: string,
    options: { provider: string; model: string; apiKey: string },
) {
    return (await streamChat.value?.sendPrompt(text, options)) ?? false;
}

const CHAT_MODE_KEY = 'agent_chat_mode';
function savedChatMode(): ChatMode {
    try {
        const saved = localStorage.getItem(CHAT_MODE_KEY);
        if (saved === 'compare' || saved === 'stream') return saved;
        return 'normal';
    } catch {
        return 'normal';
    }
}
const chatMode = ref<ChatMode>(savedChatMode());
watch(chatMode, (mode) => {
    try {
        localStorage.setItem(CHAT_MODE_KEY, mode);
    } catch {
        // storage blocked; the mode still applies for this visit
    }
});

// "Pakai di Normal" on a compare card: back to the agent with that model selected.
const chatPanel = ref<InstanceType<typeof ChatPanel>>();
function useModelInNormal(provider: string, model: string) {
    chatMode.value = 'normal';
    chatPanel.value?.selectModel(provider, model);
}

const isCreateOpen = ref(false);
const createType = ref<'file' | 'folder'>('file');

const openCreateModal = (type: 'file' | 'folder') => {
    createType.value = type;
    isCreateOpen.value = true;
};

// Provide to descendants (avoids prop drilling for deep components)
provide('ide', {
    api,
    state,
    projectId: computed(() => project.value.id),
    openCreateModal,
    openSettings: () => (isSettingsOpen.value = true),
    refreshProject,
});

function handleGlobalShortcut(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'b') {
        e.preventDefault();
        state.toggleExplorer();
    } else if ((e.ctrlKey || e.metaKey) && e.shiftKey && !e.altKey && e.key.toLowerCase() === 'g') {
        e.preventDefault();
        state.openSidebarTab('git');
    } else if ((e.ctrlKey || e.metaKey) && e.shiftKey && !e.altKey && e.key.toLowerCase() === 'f') {
        e.preventDefault();
        state.sidebarTab.value = 'search';
        if (!state.isExplorerOpen.value) state.setExplorerOpen(true);
        window.dispatchEvent(new Event('ide:focus-search'));
    } else if (e.altKey && !e.ctrlKey && !e.metaKey && e.key.toLowerCase() === 'a') {
        e.preventDefault();
        state.toggleChat();
    } else if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && e.key === '`') {
        e.preventDefault();
        window.dispatchEvent(new Event('ide:toggle-terminal'));
    }
}

onMounted(() => {
    if (typeof window !== 'undefined') {
        (window as any).IdeRoutes = routes;
        window.addEventListener('keydown', handleGlobalShortcut);
    }
    state.statusMessage.value = 'Siap';
    state.agentStatusLabel.value = 'Agen Siap';
});

onBeforeUnmount(() => {
    if (typeof window !== 'undefined') {
        window.removeEventListener('keydown', handleGlobalShortcut);
    }
});
</script>

<template>
    <div
        class="flex h-screen flex-col bg-[#090d16] text-slate-200 antialiased select-none"
    >
        <FileDropZone />
        <HeaderNav
            :projects="props.projects"
            :current-project-id="project.id"
            @open-settings="isSettingsOpen = true"
            @change-project="changeProject"
        />

        <!-- Unsaved changes dialog when switching projects -->
        <div
            v-if="pending"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/70 backdrop-blur-sm p-4"
        >
            <dialog
                open
                class="relative m-0 w-full max-w-sm rounded-xl border border-slate-700 bg-[#0f172a] p-5 text-slate-100 shadow-2xl space-y-4"
                aria-label="Perubahan belum disimpan"
            >
                <div class="space-y-1">
                    <h3 class="text-sm font-semibold text-white">
                        Perubahan belum disimpan
                    </h3>
                    <p class="text-xs text-slate-400">
                        Beberapa file masih memiliki perubahan yang belum disimpan sebelum berpindah proyek.
                    </p>
                </div>
                <div class="flex flex-wrap justify-end gap-2 pt-1">
                    <button
                        type="button"
                        :disabled="saving"
                        class="rounded-lg border border-slate-700 bg-slate-800 px-3 py-1.5 text-xs text-slate-300 transition hover:bg-slate-700 disabled:opacity-50"
                        @click="pending = ''"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        :disabled="saving"
                        class="rounded-lg border border-rose-500/40 bg-rose-950/60 px-3 py-1.5 text-xs font-medium text-rose-200 transition hover:bg-rose-900/60 disabled:opacity-50"
                        @click="switchProject(false)"
                    >
                        Buang dan pindah
                    </button>
                    <button
                        type="button"
                        :disabled="saving"
                        class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500 disabled:opacity-50"
                        @click="switchProject(true)"
                    >
                        Simpan dan pindah
                    </button>
                </div>
            </dialog>
        </div>

        <div class="flex flex-1 overflow-hidden">
            <SidebarExplorer v-show="state.isExplorerOpen.value && chatMode !== 'compare'" />
            <EditorPane />
            <!-- Compare mode auto-hides Explorer so both editor and comparison cards stay legible. -->
            <section
                v-show="state.isChatOpen.value"
                class="flex min-w-0 shrink-0 flex-col"
                :class="
                    chatMode === 'compare'
                        ? 'w-[clamp(440px,54vw,960px)]'
                        : 'w-[clamp(300px,27vw,410px)]'
                "
            >
                <ChatPanel
                    ref="chatPanel"
                    v-model:mode="chatMode"
                    :blocked-reason="
                        harness?.blockedReason ?? 'Menyiapkan proyek…'
                    "
                    :start-agent="startAgent"
                    :start-stream="startStream"
                    class="min-h-0 !w-full flex-1"
                >
                    <template #agent
                        ><HarnessPanel
                            ref="harness"
                            :key="project.id"
                            :has-dirty="state.openTabs.some((t) => t.isDirty)"
                            :save-dirty="saveDirty"
                            :project="project"
                            @prepared="refreshProject"
                            @applied="refreshFiles"
                            class="min-h-0 !w-full flex-1"
                        /> </template
                    ><template #stream
                        ><StreamChatPanel
                            ref="streamChat"
                            class="min-h-0 flex-1"
                        /> </template
                    ><template #compare
                        ><ComparePanel
                            :senopati-configured="props.senopatiConfigured"
                            class="min-h-0 flex-1"
                            @use-model="useModelInNormal"
                    /></template>
                </ChatPanel>
            </section>
        </div>

        <SettingsModal
            :is-open="isSettingsOpen"
            @close="isSettingsOpen = false"
        />
        <CreateModal
            :is-open="isCreateOpen"
            :type="createType"
            @close="isCreateOpen = false"
        />
        <ToastStack />
    </div>
</template>
