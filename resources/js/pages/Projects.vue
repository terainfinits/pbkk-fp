<!-- Fitur: Manajemen proyek
connect with ../../app/Services/AgentIde/Projects.php, ../../app/Http/Controllers/AuthController.php, ../../app/Http/Controllers/SiteController.php
connect with ../../routes/web.php, ../pages/AgentIdeApp.vue
connect with ../components/agent-ide/HeaderNav.vue -->
<script setup lang="ts">
import { isLight, toggleTheme } from '@/composables/useTheme';
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';

type Project = {
    id: string;
    name: string;
    workspace: number | null;
    reason: string | null;
    role: 'owner' | 'member';
    owner_name: string | null;
};

type Member = { id: number; name: string; email: string; role: 'owner' | 'member' };

const props = defineProps<{ projects: Project[] }>();

const mine = computed(() => props.projects.filter((p) => p.role === 'owner'));
const shared = computed(() => props.projects.filter((p) => p.role === 'member'));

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

async function api<T = any>(
    url: string,
    method: 'POST' | 'PUT' | 'DELETE' = 'POST',
    body?: unknown,
): Promise<T> {
    const res = await fetch(url, {
        method,
        headers: {
            'X-XSRF-TOKEN': csrfToken(),
            Accept: 'application/json',
            ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    const data = (await res.json().catch(() => ({}))) as any;
    if (!res.ok) {
        throw new Error(data.error || data.message || `HTTP ${res.status}`);
    }
    return data as T;
}

// --- Buat proyek ---
const templates = [
    { id: 'php', label: 'PHP Starter', icon: 'fa-brands fa-php' },
    { id: 'html', label: 'HTML / CSS / JS', icon: 'fa-brands fa-html5' },
    { id: 'python', label: 'Python', icon: 'fa-brands fa-python' },
    { id: 'node', label: 'Node.js', icon: 'fa-brands fa-node-js' },
] as const;
const newName = ref('');
const selectedTemplate = ref<'php' | 'html' | 'python' | 'node'>('php');
const creating = ref(false);
const createError = ref('');
async function createProject() {
    creating.value = true;
    createError.value = '';
    try {
        await api('/projects', 'POST', {
            name: newName.value,
            template: selectedTemplate.value,
        });
        newName.value = '';
        await router.reload();
    } catch (e) {
        createError.value = String(e instanceof Error ? e.message : e);
    } finally {
        creating.value = false;
    }
}

// --- Ubah nama ---
const renameTarget = ref<Project | null>(null);
const renameValue = ref('');
const renameError = ref('');
const renaming = ref(false);
function openRename(p: Project) {
    renameTarget.value = p;
    renameValue.value = p.name;
    renameError.value = '';
}
async function saveRename() {
    if (!renameTarget.value) return;
    renaming.value = true;
    renameError.value = '';
    try {
        await api(`/projects/${renameTarget.value.workspace}`, 'PUT', {
            name: renameValue.value,
        });
        renameTarget.value = null;
        await router.reload();
    } catch (e) {
        renameError.value = String(e instanceof Error ? e.message : e);
    } finally {
        renaming.value = false;
    }
}

// --- Bagikan ---
const shareTarget = ref<Project | null>(null);
const members = ref<Member[]>([]);
const shareEmail = ref('');
const shareError = ref('');
const sharing = ref(false);
async function loadMembers(p: Project) {
    members.value = await api<Member[]>(
        `/projects/${p.workspace}/members`,
    ).catch(() => []);
}
async function openShare(p: Project) {
    shareTarget.value = p;
    shareEmail.value = '';
    shareError.value = '';
    await loadMembers(p);
}
async function addMember() {
    if (!shareTarget.value) return;
    sharing.value = true;
    shareError.value = '';
    try {
        await api(`/projects/${shareTarget.value.workspace}/members`, 'POST', {
            email: shareEmail.value,
        });
        shareEmail.value = '';
        await loadMembers(shareTarget.value);
    } catch (e) {
        shareError.value = String(e instanceof Error ? e.message : e);
    } finally {
        sharing.value = false;
    }
}
async function removeMember(id: number) {
    if (!shareTarget.value) return;
    shareError.value = '';
    try {
        await api(
            `/projects/${shareTarget.value.workspace}/members/${id}`,
            'DELETE',
        );
        await loadMembers(shareTarget.value);
    } catch (e) {
        shareError.value = String(e instanceof Error ? e.message : e);
    }
}

// --- Hapus ---
const deleteTarget = ref<Project | null>(null);
const deleteError = ref('');
const deleting = ref(false);
async function confirmDelete() {
    if (!deleteTarget.value) return;
    deleting.value = true;
    deleteError.value = '';
    try {
        await api(`/projects/${deleteTarget.value.workspace}`, 'DELETE');
        deleteTarget.value = null;
        await router.reload();
    } catch (e) {
        deleteError.value = String(e instanceof Error ? e.message : e);
    } finally {
        deleting.value = false;
    }
}

const ideUrl = (p: Project) => `/ide?project=${encodeURIComponent(p.id)}`;
const siteUrl = (p: Project) => `/site/${encodeURIComponent(p.id)}/`;
const downloadUrl = (p: Project) =>
    p.id === 'ide'
        ? '/ide/api/project/download?project=ide'
        : `/projects/${encodeURIComponent(String(p.workspace ?? p.id))}/download`;
</script>

<template>
    <Head title="Proyek" />
    <div class="min-h-screen bg-[#090d16] text-slate-200 antialiased">
        <header
            class="border-b border-slate-800/80 bg-[#0e1424] px-5"
        >
            <div
                class="mx-auto flex h-14 max-w-5xl items-center justify-between"
            >
                <div class="flex items-center gap-2.5">
                    <div
                        class="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-tr from-blue-600 via-indigo-600 to-purple-500 text-white shadow-md shadow-indigo-500/20"
                    >
                        <i class="fa-solid fa-atom text-sm"></i>
                    </div>
                    <span
                        class="font-bold text-sm tracking-tight text-white"
                        >MAGENTIC
                        <span class="text-indigo-300">IDE</span></span
                    >
                </div>
                <div class="flex items-center gap-2">
      <a
        href="/api-tokens"
        title="Kelola token Sanctum dan log Chat API"
        class="flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs font-medium text-slate-200 transition hover:bg-slate-800"
      >
        <i class="fa-solid fa-shield-halved text-indigo-400"></i>
        <span>API Hub</span>
      </a>
      <button
        type="button"
        :title="isLight ? 'Pakai mode gelap' : 'Pakai mode terang'"
        :aria-label="isLight ? 'Pakai mode gelap' : 'Pakai mode terang'"
        class="rounded-md px-2.5 py-1.5 text-xs text-slate-400 transition hover:text-slate-100"
        @click="toggleTheme"
      >
        <i :class="isLight ? 'fa-solid fa-moon' : 'fa-solid fa-sun'"></i>
      </button>

      <form action="/logout" method="POST">
                    <input type="hidden" name="_token" :value="csrfToken" />
                    <button
                        type="submit"
                        class="flex items-center gap-1.5 rounded-md border border-indigo-500/30 bg-indigo-600/20 px-3 py-1.5 text-xs font-semibold text-indigo-300 transition hover:bg-indigo-600/30"
                    >
                        <i class="fa-solid fa-right-from-bracket"></i>
                        <span>Logout</span>
                    </button>
                </form>
                </div>
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-5 py-10">
            <h1 class="text-2xl font-bold text-white">Proyek</h1>
            <p class="mt-1 text-sm text-slate-400">
                Pilih proyek untuk dibuka di IDE, atau buat proyek baru.
            </p>

            <form
                class="mt-8 max-w-2xl space-y-3"
                @submit.prevent="createProject"
            >
                <div class="flex gap-3">
                    <input
                        v-model="newName"
                        type="text"
                        maxlength="60"
                        required
                        placeholder="Nama proyek baru…"
                        class="flex-1 rounded-lg border border-slate-700 bg-slate-900 px-3 py-2.5 text-sm text-white outline-none focus:border-indigo-400"
                    />
                    <button
                        type="submit"
                        :disabled="creating"
                        class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-indigo-500 disabled:cursor-wait disabled:opacity-60"
                    >
                        {{ creating ? 'Membuat…' : 'Buat Proyek' }}
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="text-slate-500">Template:</span>
                    <button
                        v-for="tpl in templates"
                        :key="tpl.id"
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 transition"
                        :class="
                            selectedTemplate === tpl.id
                                ? 'border-indigo-500 bg-indigo-600/20 text-indigo-200 font-semibold'
                                : 'border-slate-700 bg-slate-900 text-slate-400 hover:text-slate-200'
                        "
                        @click="selectedTemplate = tpl.id"
                    >
                        <i :class="tpl.icon"></i>
                        <span>{{ tpl.label }}</span>
                    </button>
                </div>
            </form>
            <p v-if="createError" class="mt-2 max-w-xl text-sm text-red-400">
                {{ createError }}
            </p>

            <section v-if="mine.length" class="mt-10">
                <h2
                    class="mb-3 text-xs font-semibold uppercase tracking-widest text-slate-500"
                >
                    Proyek saya
                </h2>
                <ul class="grid gap-3 sm:grid-cols-2">
                    <li
                        v-for="p in mine"
                        :key="p.id"
                        class="rounded-xl border border-slate-800 bg-[#0e1424] p-4 transition hover:border-slate-700"
                    >
                        <div class="flex items-start gap-3">
                            <div
                                class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-800 text-amber-400"
                            >
                                <i class="fa-solid fa-folder"></i>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2">
                                    <p
                                        class="truncate font-semibold text-white"
                                    >
                                        {{ p.name }}
                                    </p>
                                    <span
                                        v-if="p.id === 'ide'"
                                        class="shrink-0 rounded bg-slate-700/60 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-300"
                                    >
                                        Standar
                                    </span>
                                </div>
                                <p
                                    v-if="p.reason"
                                    class="mt-0.5 truncate text-xs text-amber-400/80"
                                >
                                    {{ p.reason }}
                                </p>
                                <div
                                    class="mt-3 flex flex-wrap items-center gap-2"
                                >
                                    <a
                                        :href="ideUrl(p)"
                                        class="inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500"
                                    >
                                        <i
                                            class="fa-solid fa-up-right-from-square"
                                        ></i>
                                        Buka di IDE
                                    </a>
                                    <a
                                        v-if="p.id !== 'ide'"
                                        :href="siteUrl(p)"
                                        target="_blank"
                                        title="Buka situs proyek di tab baru"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs font-medium text-slate-200 transition hover:bg-slate-800"
                                    >
                                        <i
                                            class="fa-solid fa-globe text-emerald-400"
                                        ></i>
                                        Buka situs
                                    </a>
                                    <a
                                        :href="downloadUrl(p)"
                                        title="Unduh proyek sebagai ZIP"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-300 transition hover:bg-slate-800"
                                    >
                                        <i class="fa-solid fa-file-zipper"></i>
                                    </a>
                                    <template
                                        v-if="
                                            p.role === 'owner' &&
                                            p.id !== 'ide'
                                        "
                                    >
                                        <button
                                            title="Ubah nama"
                                            @click="openRename(p)"
                                            class="rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-300 transition hover:bg-slate-800"
                                        >
                                            <i class="fa-regular fa-pen-to-square"></i>
                                        </button>
                                        <button
                                            title="Bagikan"
                                            @click="openShare(p)"
                                            class="rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-300 transition hover:bg-slate-800"
                                        >
                                            <i class="fa-solid fa-user-group"></i>
                                        </button>
                                        <button
                                            title="Hapus"
                                            @click="
                                                deleteTarget = p;
                                                deleteError = '';
                                            "
                                            class="rounded-md border border-red-900/60 bg-red-950/40 px-2.5 py-1.5 text-xs text-red-400 transition hover:bg-red-900/40"
                                        >
                                            <i class="fa-regular fa-trash-can"></i>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>

            <section v-if="shared.length" class="mt-10">
                <h2
                    class="mb-3 text-xs font-semibold uppercase tracking-widest text-slate-500"
                >
                    Dibagikan ke saya
                </h2>
                <ul class="grid gap-3 sm:grid-cols-2">
                    <li
                        v-for="p in shared"
                        :key="p.id"
                        class="rounded-xl border border-slate-800 bg-[#0e1424] p-4 transition hover:border-slate-700"
                    >
                        <div class="flex items-start gap-3">
                            <div
                                class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-slate-800 text-sky-400"
                            >
                                <i class="fa-regular fa-folder-open"></i>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p
                                    class="truncate font-semibold text-white"
                                >
                                    {{ p.name }}
                                </p>
                                <p
                                    v-if="p.owner_name"
                                    class="mt-0.5 truncate text-xs text-slate-400"
                                >
                                    oleh {{ p.owner_name }}
                                </p>
                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <a
                                        :href="ideUrl(p)"
                                        class="inline-flex items-center gap-1.5 rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500"
                                    >
                                        <i
                                            class="fa-solid fa-up-right-from-square"
                                        ></i>
                                        Buka di IDE
                                    </a>
                                    <a
                                        :href="siteUrl(p)"
                                        target="_blank"
                                        title="Buka situs proyek di tab baru"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs font-medium text-slate-200 transition hover:bg-slate-800"
                                    >
                                        <i
                                            class="fa-solid fa-globe text-emerald-400"
                                        ></i>
                                        Buka situs
                                    </a>
                                    <a
                                        :href="downloadUrl(p)"
                                        title="Unduh proyek sebagai ZIP"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-xs text-slate-300 transition hover:bg-slate-800"
                                    >
                                        <i class="fa-solid fa-file-zipper"></i>
                                    </a>
                                </div>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>

            <div
                v-if="!mine.length && !shared.length"
                class="mt-10 rounded-xl border border-dashed border-slate-700 p-10 text-center text-sm text-slate-400"
            >
                Belum ada proyek. Buat proyek pertama Anda di atas.
            </div>
        </main>

        <!-- Ubah nama -->
        <dialog
            :open="!!renameTarget"
            class="fixed inset-0 m-auto h-fit w-fit z-50 rounded-xl bg-slate-800 p-5 text-white shadow-2xl"
            aria-label="Ubah nama proyek"
        >
            <h3 class="text-sm font-bold">Ubah nama proyek</h3>
            <form class="mt-3 space-y-3" @submit.prevent="saveRename">
                <input
                    v-model="renameValue"
                    required
                    maxlength="60"
                    class="w-full rounded-lg border border-slate-600 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-indigo-400"
                />
                <p
                    v-if="renameError"
                    class="text-sm text-red-400"
                >
                    {{ renameError }}
                </p>
                <div class="flex justify-end gap-2">
                    <button
                        type="button"
                        @click="renameTarget = null"
                        class="rounded-md border border-slate-600 px-3 py-1.5 text-xs text-slate-300 transition hover:bg-slate-700"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="renaming"
                        class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500 disabled:opacity-60"
                    >
                        {{ renaming ? 'Menyimpan…' : 'Simpan' }}
                    </button>
                </div>
            </form>
        </dialog>

        <!-- Bagikan -->
        <dialog
            :open="!!shareTarget"
            class="fixed inset-0 m-auto h-fit w-fit z-50 rounded-xl bg-slate-800 p-5 text-white shadow-2xl"
            aria-label="Bagikan proyek"
        >
            <h3 class="text-sm font-bold">Bagikan proyek</h3>
            <p class="mt-1 text-xs text-slate-400">
                Masukkan email pengguna yang ingin diberikan akses ke proyek
                ini.
            </p>
            <form class="mt-3 flex gap-2" @submit.prevent="addMember">
                <input
                    v-model="shareEmail"
                    type="email"
                    required
                    placeholder="email@contoh.com"
                    class="flex-1 rounded-lg border border-slate-600 bg-slate-900 px-3 py-2 text-sm text-white outline-none focus:border-indigo-400"
                />
                <button
                    type="submit"
                    :disabled="sharing"
                    class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-indigo-500 disabled:opacity-60"
                >
                    {{ sharing ? 'Menambah…' : 'Tambah' }}
                </button>
            </form>
            <p v-if="shareError" class="mt-2 text-sm text-red-400">
                {{ shareError }}
            </p>
            <ul v-if="members.length" class="mt-4 space-y-2">
                <li
                    v-for="m in members"
                    :key="m.id"
                    class="flex items-center justify-between gap-3 rounded-lg bg-slate-900/70 px-3 py-2"
                >
                    <div class="min-w-0">
                        <p class="truncate text-sm">
                            {{ m.name }}
                            <span class="text-xs text-slate-500">
                                ({{ m.email }})
                            </span>
                        </p>
                        <span
                            :class="
                                'mt-0.5 inline-block rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide ' +
                                (m.role === 'owner'
                                    ? 'bg-indigo-500/20 text-indigo-300'
                                    : 'bg-slate-700/60 text-slate-300')
                            "
                        >
                            {{ m.role === 'owner' ? 'Pemilik' : 'Anggota' }}
                        </span>
                    </div>
                    <button
                        v-if="m.role !== 'owner'"
                        title="Cabut akses"
                        @click="removeMember(m.id)"
                        class="shrink-0 text-red-400 transition hover:text-red-300"
                    >
                        <i class="fa-solid fa-user-minus"></i>
                    </button>
                </li>
            </ul>
            <div class="mt-4 flex justify-end">
                <button
                    @click="shareTarget = null"
                    class="rounded-md border border-slate-600 px-3 py-1.5 text-xs text-slate-300 transition hover:bg-slate-700"
                >
                    Tutup
                </button>
            </div>
        </dialog>

        <!-- Hapus -->
        <dialog
            :open="!!deleteTarget"
            class="fixed inset-0 m-auto h-fit w-fit z-50 rounded-xl bg-slate-800 p-5 text-white shadow-2xl"
            aria-label="Hapus proyek"
        >
            <h3 class="text-sm font-bold">Hapus proyek?</h3>
            <p class="mt-2 text-sm text-slate-300">
                Proyek
                <strong class="text-white">{{
                    deleteTarget?.name
                }}</strong>
                dan seluruh isinya akan dihapus permanen. Anggota yang sudah
                dibagikan akan kehilangan akses.
            </p>
            <p v-if="deleteError" class="mt-2 text-sm text-red-400">
                {{ deleteError }}
            </p>
            <div class="mt-4 flex justify-end gap-2">
                <button
                    :disabled="deleting"
                    @click="deleteTarget = null"
                    class="rounded-md border border-slate-600 px-3 py-1.5 text-xs text-slate-300 transition hover:bg-slate-700 disabled:opacity-60"
                >
                    Batal
                </button>
                <button
                    :disabled="deleting"
                    @click="confirmDelete"
                    class="rounded-md bg-red-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-red-500 disabled:opacity-60"
                >
                    {{ deleting ? 'Menghapus…' : 'Hapus' }}
                </button>
            </div>
        </dialog>
    </div>
</template>
