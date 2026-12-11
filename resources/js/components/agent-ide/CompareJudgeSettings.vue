<!-- Fitur: Mode bandingkan model
connect with ./ComparePanel.vue, ../../lib/compare.ts, ../../lib/aiProviders.ts -->
<script setup lang="ts">
import { computed } from 'vue';
import type { ProviderConfig } from '@/lib/aiProviders';
import {
    CRITERIA,
    CRITERION_LABELS,
    RUBRIC_PRESETS,
    compareKey,
    splitCompareKey,
    type RubricPreset,
} from '@/lib/compare';

const props = defineProps<{
    usableProviders: ProviderConfig[];
    /** The judge actually used, after resolving "automatic". */
    effectiveJudge: string;
    disabled: boolean;
}>();

/** '' = automatic, 'none' = no scoring, otherwise a compare key. */
const judgeChoice = defineModel<string>('judge', { required: true });
/** '' = no second judge, otherwise a compare key. */
const secondJudge = defineModel<string>('secondJudge', { required: true });
const preset = defineModel<RubricPreset>('preset', { required: true });
const weights = defineModel<Record<string, number>>('weights', {
    required: true,
});

const weightTotal = computed(() =>
    CRITERIA.reduce((sum, c) => sum + (Number(weights.value[c]) || 0), 0),
);

function setWeight(criterion: string, value: string) {
    const n = Math.max(0, Math.min(100, Math.round(Number(value) || 0)));
    weights.value = { ...weights.value, [criterion]: n };
}
</script>

<template>
    <fieldset class="space-y-1.5" :disabled="disabled">
        <legend class="sr-only">Penilaian jawaban</legend>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <label
                class="flex min-w-0 items-center gap-1.5 text-[10px] text-slate-400"
            >
                Penilai
                <select
                    v-model="judgeChoice"
                    class="max-w-[13rem] min-w-0 rounded-md border border-slate-700/90 bg-[#0e1424] px-1.5 py-0.5 font-mono text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                >
                    <option value="">
                        Otomatis{{
                            effectiveJudge && judgeChoice === ''
                                ? ` (${splitCompareKey(effectiveJudge).model})`
                                : ''
                        }}
                    </option>
                    <option value="none">Tanpa penilaian</option>
                    <optgroup
                        v-for="p in usableProviders"
                        :key="p.id"
                        :label="p.label"
                    >
                        <option
                            v-for="m in p.models"
                            :key="m"
                            :value="compareKey(p.id, m)"
                        >
                            {{ m }}
                        </option>
                    </optgroup>
                </select>
            </label>
            <label
                v-if="effectiveJudge"
                class="flex min-w-0 items-center gap-1.5 text-[10px] text-slate-400"
                title="Penilai kedua dari provider lain mengurangi bias satu model. Skornya dirata-rata."
            >
                Penilai kedua
                <select
                    v-model="secondJudge"
                    class="max-w-[13rem] min-w-0 rounded-md border border-slate-700/90 bg-[#0e1424] px-1.5 py-0.5 font-mono text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                >
                    <option value="">Tidak ada</option>
                    <optgroup
                        v-for="p in usableProviders"
                        :key="p.id"
                        :label="p.label"
                    >
                        <option
                            v-for="m in p.models.filter(
                                (m) => compareKey(p.id, m) !== effectiveJudge,
                            )"
                            :key="m"
                            :value="compareKey(p.id, m)"
                        >
                            {{ m }}
                        </option>
                    </optgroup>
                </select>
            </label>
            <label
                v-if="effectiveJudge"
                class="flex items-center gap-1.5 text-[10px] text-slate-400"
            >
                Rubrik
                <select
                    v-model="preset"
                    class="rounded-md border border-slate-700/90 bg-[#0e1424] px-1.5 py-0.5 text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                >
                    <option
                        v-for="p in RUBRIC_PRESETS"
                        :key="p.id"
                        :value="p.id"
                    >
                        {{ p.label }}
                    </option>
                </select>
            </label>
        </div>

        <div
            v-if="effectiveJudge && preset === 'custom'"
            class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[10px] text-slate-400"
        >
            <label
                v-for="c in CRITERIA"
                :key="c"
                class="flex items-center gap-1"
            >
                {{ CRITERION_LABELS[c] }}
                <input
                    type="number"
                    min="0"
                    max="100"
                    step="5"
                    :value="weights[c]"
                    class="w-12 rounded border border-slate-700/90 bg-[#0e1424] px-1 py-0.5 font-mono text-[10px] text-slate-200 outline-none focus:border-indigo-500"
                    @input="
                        setWeight(c, ($event.target as HTMLInputElement).value)
                    "
                />
            </label>
            <span
                class="font-mono"
                :class="
                    weightTotal === 100 ? 'text-emerald-300' : 'text-amber-300'
                "
                >Total {{ weightTotal }}/100</span
            >
        </div>
    </fieldset>
</template>
