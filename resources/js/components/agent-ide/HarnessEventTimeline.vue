<script setup lang="ts">
type Step = {
    turn: number;
    state: 'thinking' | 'running_tool' | 'done' | 'recovered' | 'error';
    icon: string;
    actionLabel: string;
    targetBadge: string | null;
    metaText: string | null;
    subText: string | null;
    friendlyNote: string | null;
    command: string | null;
    deferredNote: string | null;
    output: string | null;
    startedAtMs: number | null;
    durationMs: number | null;
};

defineProps<{
    steps: Step[];
    clock: number;
    isStepOpen: (step: Step) => boolean;
    toggleStep: (step: Step) => void;
}>();
</script>

<template>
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
                    : step.state === 'thinking' || step.state === 'running_tool'
                      ? 'border-indigo-500/35 bg-[#0e1629]'
                      : step.state === 'recovered'
                        ? 'border-slate-800/80 bg-[#0b1120]/80 hover:border-slate-700/80'
                        : 'border-slate-800/80 bg-[#0b1120] hover:border-slate-700/80'
            "
        >
            <button
                type="button"
                class="flex w-full items-center gap-2 px-2.5 py-1.5 text-left text-[11px]"
                :class="
                    step.friendlyNote || step.command || step.output || step.subText
                        ? 'cursor-pointer'
                        : 'cursor-default'
                "
                @click="toggleStep(step)"
            >
                <!-- Indikator status: Spinner / Penyesuaian Otomatis (tenang) / Check / Error Fatal -->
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
                        v-else-if="step.state === 'recovered'"
                        class="fa-solid fa-rotate text-[10px] text-amber-400/80"
                        title="Penyesuaian otomatis"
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

                <!-- Keterangan aksi + badge file/argumen (tanpa scrollbar horizontal) -->
                <span
                    class="min-w-0 flex-1 truncate overflow-hidden"
                    :class="
                        step.state === 'recovered'
                            ? 'text-slate-400'
                            : 'text-slate-200'
                    "
                >
                    <span>{{ step.actionLabel }}</span>
                    <code
                        v-if="step.targetBadge"
                        class="ml-1.5 inline-block max-w-[150px] truncate overflow-hidden rounded border border-slate-700/70 bg-slate-900 px-1.5 py-0.5 align-bottom font-mono text-[10px] text-indigo-300"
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
                            Math.floor((clock - step.startedAtMs) / 1000),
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
                        step.friendlyNote ||
                        step.command ||
                        step.output ||
                        step.subText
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

            <!-- Panel detail bahasa Indonesia + detail teknis lipat -->
            <div
                v-if="
                    isStepOpen(step) &&
                    (step.friendlyNote ||
                        step.command ||
                        step.subText ||
                        step.output)
                "
                class="space-y-1.5 border-t border-slate-800/70 bg-[#070b14] px-2.5 py-2 text-[11px]"
            >
                <!-- Keterangan Bahasa Indonesia yang ramah untuk end user -->
                <p
                    v-if="step.friendlyNote"
                    class="leading-relaxed"
                    :class="
                        step.state === 'error'
                            ? 'text-rose-200'
                            : 'text-slate-300'
                    "
                >
                    {{ step.friendlyNote }}
                </p>
                <p
                    v-else-if="step.subText"
                    class="leading-relaxed text-slate-300"
                >
                    {{ step.subText }}
                </p>

                <!-- Detail teknis: terlipat otomatis pada langkah penyesuaian agar tidak membingungkan -->
                <details
                    v-if="step.command || step.output"
                    :open="step.state !== 'recovered'"
                    class="group/tech"
                >
                    <summary
                        class="cursor-pointer list-none text-[10px] text-slate-500 hover:text-slate-300"
                    >
                        <i
                            class="fa-solid fa-terminal mr-1 text-[9px]"
                            aria-hidden="true"
                        ></i>
                        <span>Detail teknis</span>
                    </summary>
                    <div class="mt-1.5 space-y-1.5">
                        <div
                            v-if="step.command"
                            class="flex items-start gap-1.5 rounded border border-indigo-500/20 bg-[#0a1020] px-2 py-1 font-mono text-[10px] text-indigo-200"
                        >
                            <span class="select-none text-indigo-400">$</span>
                            <span
                                class="min-w-0 flex-1 break-words whitespace-pre-wrap"
                                >{{ step.command }}</span
                            >
                        </div>
                        <pre
                            v-if="step.output"
                            class="max-h-36 overflow-auto rounded border border-slate-800/80 bg-slate-950/80 p-2 font-mono text-[10px] leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap text-slate-300"
                            >{{ step.output }}</pre>
                    </div>
                </details>
            </div>
        </li>
    </ol>
</template>
