<script setup lang="ts">
defineProps<{
    run: { status: string; provider?: string; model?: string | null };
    emptyReview: boolean;
    providerDisplayNames: Record<string, string>;
    statusLabels: Record<string, string>;
    statusBadgeClass: (status: string, isEmptyReview?: boolean) => string;
    statusDotClass: (status: string) => string;
}>();
</script>

<template>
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
</template>
