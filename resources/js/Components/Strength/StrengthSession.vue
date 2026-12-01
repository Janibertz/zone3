<script setup>
/**
 * Die Übungen einer Krafteinheit in den Details (Mockup „Kraft neu“,
 * 01.12.2026, von Jan abgenommen).
 *
 * Am Telefon eine Liste mit Bild und Sätzen; ein Tipp öffnet die Übung als
 * Vollbild (Zurück + „2 / 5“). Am Desktop Liste links, Übung rechts — ein
 * Klick wechselt die Übung, ohne das Panel zu schließen. Darunter die
 * trainierten Muskeln. „Training starten“ steht im Fuß der Details
 * (`start()` über ref) und öffnet das geführte Training.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import ExerciseImage from '@/Components/Strength/ExerciseImage.vue';
import ExerciseDetail from '@/Components/Strength/ExerciseDetail.vue';
import GuidedWorkout from '@/Components/Strength/GuidedWorkout.vue';
import { unlockWorkoutSounds } from '@/Composables/useWorkoutSounds.js';

const props = defineProps({
    session: { type: Object, required: true },
});

const emit = defineEmits(['updated']);

const exercises = computed(() => props.session.exercises ?? []);
const canSwap = computed(() => !!props.session.can_train);

const wide = ref(false);
let mq = null;
const onMq = () => { wide.value = !!mq?.matches; };
if (typeof window !== 'undefined' && window.matchMedia) {
    mq = window.matchMedia('(min-width: 1024px)');
    onMq();
    mq.addEventListener?.('change', onMq);
}
onBeforeUnmount(() => mq?.removeEventListener?.('change', onMq));

// Desktop: immer eine gewählt. Telefon: null = Liste.
const selected = ref(wide.value ? 0 : null);
watch(wide, (w) => { if (w && selected.value === null) selected.value = 0; });
watch(() => props.session.id, () => { selected.value = wide.value ? 0 : null; });

const current = computed(() => (selected.value === null ? null : exercises.value[selected.value] ?? null));
const phoneOpen = computed(() => !wide.value && current.value !== null);

function open(i) {
    selected.value = i;
}
function closePhone() {
    selected.value = null;
}

const muscles = computed(() => {
    const p = new Set();
    const s = new Set();
    for (const e of exercises.value) {
        (e.muscles?.primary ?? []).forEach((m) => p.add(m));
    }
    for (const e of exercises.value) {
        (e.muscles?.secondary ?? []).forEach((m) => { if (!p.has(m)) s.add(m); });
    }
    return { primary: [...p], secondary: [...s] };
});

function sub(e) {
    if (e.load) return e.load;
    if (e.note) return e.note;
    if (typeof e.reps === 'string' && /je (Seite|Bein|Arm)/.test(e.reps)) return e.reps.match(/je (Seite|Bein|Arm)/)[0];
    return e.group ?? '';
}
// Nach dem geführten Training: was wirklich gemacht wurde.
const logged = computed(() => {
    const map = {};
    for (const x of props.session.strength_log?.exercises ?? []) {
        map[x.key] = x.sets.map((v) => (v.seconds != null ? `${v.seconds}s` : v.reps)).join(' · ') || '–';
    }
    return map;
});
function amount(e) {
    if (logged.value[e.key]) return logged.value[e.key];
    const reps = typeof e.reps === 'string' ? e.reps.replace(/\s*je (Seite|Bein|Arm)/, '') : e.reps;
    return [e.sets, reps].filter(Boolean).join(' × ');
}

const swapping = ref(null);
const swapError = ref('');
async function swap(key) {
    if (selected.value === null) return;
    swapping.value = key;
    swapError.value = '';
    try {
        const res = await axios.post(route('training-sessions.exercises.swap', props.session.id), { index: selected.value, key });
        emit('updated', res.data.session);
    } catch (e) {
        swapError.value = e?.response?.data?.message || 'Tauschen hat nicht geklappt.';
    } finally {
        swapping.value = null;
    }
}

// ── Geführtes Training ───────────────────────────────────────────────
const guided = ref(false);
function start() {
    // Synchron im Tipp, sonst gibt iOS Web Audio nicht frei.
    unlockWorkoutSounds();
    selected.value = wide.value ? selected.value : null;
    guided.value = true;
}
function finished(session) {
    guided.value = false;
    emit('updated', session);
}
defineExpose({ start });
</script>

<template>
    <div>
        <div :class="wide ? 'grid grid-cols-[minmax(0,1fr)_minmax(0,1.25fr)] gap-6' : ''">
            <!-- Liste -->
            <div>
                <div class="overflow-hidden rounded-[14px] bg-surface-2 lg:bg-canvas">
                    <button v-for="(e, i) in exercises" :key="(e.key ?? e.name) + i" type="button"
                        class="grid w-full grid-cols-[54px_1fr_auto] items-center gap-2.5 border-t-[0.5px] border-line px-3 py-2 text-left transition first:border-t-0 active:bg-surface-3"
                        :class="wide && selected === i ? 'bg-accent-soft' : ''"
                        @click="open(i)">
                        <ExerciseImage :start="e.image_url" :end="null" :alt="''" class="h-[54px] w-[54px] rounded-[10px]" />
                        <span class="min-w-0">
                            <span class="block truncate text-[15px] font-semibold leading-tight text-ink">{{ e.name }}</span>
                            <span v-if="sub(e)" class="block truncate text-[12px] text-ink-3">{{ sub(e) }}</span>
                        </span>
                        <span class="whitespace-nowrap text-[15px] font-bold tabular-nums text-accent-ink">{{ amount(e) }}</span>
                    </button>
                </div>

                <template v-if="muscles.primary.length || muscles.secondary.length">
                    <p class="mb-1.5 ml-1 mt-4 text-[13px] text-ink-3">Trainiert</p>
                    <div class="flex flex-wrap gap-1.5">
                        <span v-for="m in muscles.primary" :key="'p' + m" class="rounded-full bg-accent-soft px-2.5 py-0.5 text-[13px] font-semibold text-accent-ink">{{ m }}</span>
                        <span v-for="m in muscles.secondary" :key="'s' + m" class="rounded-full bg-surface-2 px-2.5 py-0.5 text-[13px] font-semibold text-ink-2">{{ m }}</span>
                    </div>
                </template>
            </div>

            <!-- Desktop: Übung rechts -->
            <div v-if="wide && current">
                <ExerciseDetail :exercise="current" :can-swap="canSwap" :swapping="swapping" wide @swap="swap" />
                <p v-if="swapError" class="mt-2 text-[13px] text-danger">{{ swapError }}</p>
            </div>
        </div>

        <!-- Telefon: Übung als Vollbild -->
        <Teleport to="body">
            <Transition enter-active-class="transition duration-300 ease-out-strong" enter-from-class="translate-x-full"
                leave-active-class="transition duration-200 ease-out-strong" leave-to-class="translate-x-full">
                <div v-if="phoneOpen" class="fixed inset-0 z-[60] flex flex-col bg-canvas text-ink" role="dialog" aria-modal="true" :aria-label="current.name">
                    <div class="flex shrink-0 items-center justify-between px-4 pb-2 pt-[calc(env(safe-area-inset-top)+0.5rem)] text-[17px]">
                        <button type="button" class="flex min-h-[44px] items-center gap-1 text-accent active:opacity-60" @click="closePhone">
                            <svg class="h-5 w-3" viewBox="0 0 12 20" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M10 2 2 10l8 8" stroke-linecap="round" stroke-linejoin="round" /></svg>
                            <span class="max-w-[14rem] truncate">{{ session.title }}</span>
                        </button>
                        <span class="tabular-nums text-ink-3">{{ selected + 1 }} / {{ exercises.length }}</span>
                    </div>
                    <div class="flex-1 overflow-y-auto overscroll-contain px-4 pb-safe-sheet">
                        <ExerciseDetail :exercise="current" :can-swap="canSwap" :swapping="swapping" @swap="swap" />
                        <p v-if="swapError" class="mt-2 text-[13px] text-danger">{{ swapError }}</p>
                        <div class="mt-6 grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-[44px] rounded-xl bg-surface-2 text-[15px] font-semibold text-accent-ink disabled:opacity-40"
                                :disabled="selected === 0" @click="selected--">Vorherige</button>
                            <button type="button" class="min-h-[44px] rounded-xl bg-surface-2 text-[15px] font-semibold text-accent-ink disabled:opacity-40"
                                :disabled="selected >= exercises.length - 1" @click="selected++">Nächste</button>
                        </div>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <GuidedWorkout v-if="guided" :session="session" @close="guided = false" @finished="finished" />
    </div>
</template>
