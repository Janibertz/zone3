<script setup>
/**
 * Eine Übung im Detail (Mockup „Kraft neu“, Screen 2 und Desktop rechts):
 * großes Bild mit Start/Ende, Titel, Chips, Ausführung in Schritten, Tipps,
 * Muskeln und „Leichter · Schwerer“ zum Tauschen.
 */
import { computed } from 'vue';
import ExerciseImage from '@/Components/Strength/ExerciseImage.vue';

const props = defineProps({
    exercise: { type: Object, required: true },
    /** Tauschen erlaubt (geplante Einheit ab heute). */
    canSwap:  { type: Boolean, default: false },
    swapping: { type: String, default: null },
    /** Desktop: zwei Spalten, Muskeln unter dem Bild. */
    wide:     { type: Boolean, default: false },
});

const emit = defineEmits(['swap']);

const SAFE_TAGS = {
    knee_safe: 'knieschonend',
    lower_back_safe: 'rückenschonend',
    shoulder_safe: 'schulterschonend',
    warm_up: 'zum Aufwärmen',
    requires_bench: 'mit Bank',
};

const chips = computed(() => {
    const e = props.exercise;
    const out = [];
    const amount = [e.sets, e.reps].filter(Boolean).join(' × ');
    if (amount) out.push(amount + (e.load ? ` · ${e.load}` : ''));
    if (e.level) out.push(e.level);
    for (const t of e.tags ?? []) {
        if (SAFE_TAGS[t] && out.length < 4) out.push(SAFE_TAGS[t]);
    }
    return out;
});

const alternatives = computed(() => [
    ...(props.exercise.replacements ?? []).map((a) => ({ ...a, label: a.level ? `Ersatz · ${a.level}` : 'Ersatz' })),
    ...(props.exercise.easier ?? []).map((a) => ({ ...a, label: 'leichter' })),
    ...(props.exercise.harder ?? []).map((a) => ({ ...a, label: 'schwerer' })),
]);

const muscles = computed(() => props.exercise.muscles ?? { primary: [], secondary: [] });
const hasMuscles = computed(() => muscles.value.primary.length || muscles.value.secondary.length);
</script>

<template>
    <div :class="wide ? 'grid grid-cols-2 gap-6' : ''">
        <div>
            <ExerciseImage :key="exercise.key" :start="exercise.image_url" :end="exercise.image_end" :alt="exercise.name"
                segment class="aspect-square rounded-card" />
            <template v-if="wide && hasMuscles">
                <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">Trainiert</p>
                <div class="flex flex-wrap gap-1.5">
                    <span v-for="m in muscles.primary" :key="'p' + m" class="rounded-full bg-accent-soft px-2.5 py-0.5 text-[13px] font-semibold text-accent-ink">{{ m }}</span>
                    <span v-for="m in muscles.secondary" :key="'s' + m" class="rounded-full bg-surface-2 px-2.5 py-0.5 text-[13px] font-semibold text-ink-2">{{ m }}</span>
                </div>
            </template>
        </div>

        <div>
            <h3 class="font-extrabold tracking-[-0.03em] text-ink" :class="wide ? 'text-[26px] leading-tight' : 'mt-3 text-[24px] leading-tight'">{{ exercise.name }}</h3>
            <div v-if="chips.length" class="mt-1.5 flex flex-wrap gap-1.5">
                <span v-for="c in chips" :key="c" class="rounded-full bg-surface-2 px-2.5 py-0.5 text-[13px] font-semibold text-ink-2">{{ c }}</span>
            </div>
            <p v-if="exercise.note" class="mt-2 text-[15px] italic text-ink-3">{{ exercise.note }}</p>

            <template v-if="exercise.steps?.length">
                <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">Ausführung</p>
                <ol class="overflow-hidden rounded-[14px]" :class="wide ? 'bg-canvas' : 'bg-surface'">
                    <li v-for="(step, i) in exercise.steps" :key="i"
                        class="grid grid-cols-[22px_1fr] gap-2 border-t-[0.5px] border-line px-3 py-1.5 text-[15px] leading-snug text-ink-2 first:border-t-0">
                        <span class="font-bold tabular-nums text-accent">{{ i + 1 }}</span>
                        <span>{{ step }}</span>
                    </li>
                </ol>
            </template>
            <p v-else-if="exercise.instructions" class="mt-3 text-[15px] leading-snug text-ink-2">{{ exercise.instructions }}</p>

            <template v-if="exercise.tips?.length">
                <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">{{ exercise.tips.length > 1 ? 'Tipps' : 'Tipp' }}</p>
                <ul class="space-y-1.5 text-[15px] leading-snug text-ink-2">
                    <li v-for="(tip, i) in exercise.tips" :key="i" class="flex gap-2">
                        <span class="mt-[9px] h-1 w-1 shrink-0 rounded-full bg-ink-3" aria-hidden="true" />
                        <span>{{ tip }}</span>
                    </li>
                </ul>
            </template>

            <template v-if="!wide && hasMuscles">
                <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">Trainiert</p>
                <div class="flex flex-wrap gap-1.5">
                    <span v-for="m in muscles.primary" :key="'p' + m" class="rounded-full bg-accent-soft px-2.5 py-0.5 text-[13px] font-semibold text-accent-ink">{{ m }}</span>
                    <span v-for="m in muscles.secondary" :key="'s' + m" class="rounded-full bg-surface-2 px-2.5 py-0.5 text-[13px] font-semibold text-ink-2">{{ m }}</span>
                </div>
            </template>

            <template v-if="canSwap && alternatives.length">
                <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">{{ exercise.retired ? 'Ersatz' : 'Leichter · Schwerer' }}</p>
                <p v-if="exercise.retired" class="mb-2 ml-1 text-[13px] leading-snug text-ink-3">Diese Übung ist nicht mehr im Katalog. Tausch sie hier gegen eine andere.</p>
                <div class="grid grid-cols-[repeat(auto-fit,minmax(9.5rem,1fr))] gap-2">
                    <button v-for="a in alternatives" :key="a.key" type="button"
                        class="grid grid-cols-[40px_1fr] items-center gap-2 rounded-xl p-2 text-left text-[13px] leading-tight text-ink transition active:scale-[0.98] disabled:opacity-50"
                        :class="wide ? 'bg-canvas' : 'bg-surface'"
                        :disabled="!!swapping" @click="emit('swap', a.key)">
                        <span class="h-10 w-10 overflow-hidden rounded-lg bg-[#d8f1fd]">
                            <img v-if="a.image_url" :src="a.image_url" alt="" loading="lazy" class="h-full w-full object-cover" />
                        </span>
                        <span class="min-w-0">
                            <span class="line-clamp-2 font-semibold">{{ a.name }}</span>
                            <small class="block text-[11px] text-ink-3">{{ swapping === a.key ? 'wird getauscht…' : a.label }}</small>
                        </span>
                    </button>
                </div>
                <p class="ml-1 mt-1.5 text-[12px] text-ink-3">Tauscht die Übung nur in dieser Einheit.</p>
            </template>
        </div>
    </div>
</template>
