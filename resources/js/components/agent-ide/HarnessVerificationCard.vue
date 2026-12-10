<script setup lang="ts">
defineProps<{
    run: {
        plan: { goal: string; files: string[]; steps: string[]; criteria: { description: string; check: string }[] } | null;
        evidence: { summary: string; evidence: string[] } | null;
        checks: Record<string, { revision: string; exit_code: number }>;
    };
}>();
</script>

<template>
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

</template>
