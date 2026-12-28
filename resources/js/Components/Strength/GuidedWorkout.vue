<script setup>
/**
 * Geführtes Krafttraining (Mockup „Kraft neu“, Screen 3; Jan, 01.12.2026).
 *
 * Satz für Satz: Wiederholungen lassen sich vor dem Abhaken anpassen,
 * Halteübungen zählen herunter (einseitige mit Seitenwechsel), danach die
 * Pause mit Ring, +15 s und Überspringen. Töne beim Pausenbeginn, in den
 * letzten drei Sekunden und beim Weitergehen (`useWorkoutSounds`).
 *
 * Die Zeit kommt aus Zeitstempeln, nicht aus gezählten Ticks — ein
 * gesperrter Bildschirm hält JavaScript an, die Pause läuft trotzdem richtig
 * weiter. Wake Lock hält den Bildschirm an, wo es geht.
 *
 * Am Ende wird die Einheit mit Protokoll erledigt; eine Aktivität der Uhr
 * vom selben Tag hängt sich danach von selbst an.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import axios from 'axios';
import { useOffline } from '@/Composables/useOffline';
import ExerciseImage from '@/Components/Strength/ExerciseImage.vue';
import { useWorkoutSounds } from '@/Composables/useWorkoutSounds.js';

const props = defineProps({
    session: { type: Object, required: true },
});
const emit = defineEmits(['close', 'finished']);
const offline = useOffline();

const sounds = useWorkoutSounds();

/** Pause wie auf der Garmin-Uhr (GarminStrengthBuilder): ein eigenes Workout bringt sie je Übung mit. */
const REST = { strength: 60, core: 30, mobility: 15 }[props.session.type] ?? 60;
function restOf(e) {
    const n = Number(e.rest);
    return Number.isFinite(n) && e.rest !== null && e.rest !== undefined ? Math.max(0, Math.min(600, Math.round(n))) : REST;
}

/** „8 je Bein“ → 8 je Seite, „45 s“ → 45 s halten, „8–10“ → 10, „1 min“ → 60 s. */
function parseReps(raw, hold) {
    const text = String(raw ?? '').toLowerCase();
    const sides = /je (seite|bein|arm)/.test(text);
    const range = text.match(/(\d+)\s*[–-]\s*(\d+)/);
    const n = range ? Number(range[2]) : Number((text.match(/\d+/) ?? [0])[0]);
    if (/\d\s*min/.test(text)) return { seconds: n * 60, sides };
    if (/\d\s*(s|sek)\b/.test(text) || (hold && !/wdh/.test(text))) return { seconds: n || 30, sides };
    return { reps: n || 10, sides };
}

// reactive: ± und abgehakte Sätze müssen sofort neu zeichnen (Jan, 01.12.2026:
// „Wenn ich auf Plus drücke, passiert nichts“).
const plan = reactive(props.session.exercises.map((e) => {
    const target = parseReps(e.reps, e.hold);
    const sets = Math.max(1, Math.min(10, Number(e.sets) || 3));
    return {
        key: e.key, name: e.name, image: e.image_url, imageEnd: e.image_end, load: e.load, rest: restOf(e),
        timed: target.seconds != null, sides: target.sides,
        target: target.seconds ?? target.reps,
        sets: Array.from({ length: sets }, () => ({ value: target.seconds ?? target.reps, done: false })),
    };
}));

const state = reactive({
    ex: 0,          // Übung
    set: 0,         // Satz
    phase: 'work',  // work | hold | rest | summary
    side: 1,        // bei einseitigen Halteübungen
    until: 0,       // Ende des laufenden Zählers (ms)
    total: 0,       // Länge des laufenden Zählers (s)
    confirm: false, // Beenden?
});
const startedAt = new Date();
const now = ref(Date.now());

const exercise = computed(() => plan[state.ex]);
const currentSet = computed(() => exercise.value.sets[state.set]);
const remaining = computed(() => Math.max(0, Math.ceil((state.until - now.value) / 1000)));
const ringOffset = computed(() => {
    if (!state.total) return 0;
    return 276 * (1 - Math.min(1, remaining.value / state.total));
});
const nextLabel = computed(() => {
    if (state.set < exercise.value.sets.length) return `dann Satz ${state.set + 1}`;
    const next = plan[state.ex + 1];
    return next ? `dann ${next.name}` : '';
});
const setsDone = computed(() => plan.reduce((n, e) => n + e.sets.filter((s) => s.done).length, 0));
const exercisesDone = computed(() => plan.filter((e) => e.sets.some((s) => s.done)).length);
const minutes = computed(() => Math.max(1, Math.round((now.value - startedAt.getTime()) / 60000)));

function clock(sec) {
    return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;
}
function unit(e) {
    return e.timed ? 's' : '';
}

// ── Zähler ─────────────────────────────────────────────────────────
let timer = null;
let lastTick = null;
function startCounter(seconds, phase) {
    state.phase = phase;
    state.total = seconds;
    state.until = Date.now() + seconds * 1000;
    lastTick = null;
}
function onTick() {
    now.value = Date.now();
    if (state.phase !== 'rest' && state.phase !== 'hold') return;
    const left = remaining.value;
    if (left > 0 && left <= 3 && lastTick !== left) {
        lastTick = left;
        sounds.play('tick');
    }
    if (left === 0) counterDone();
}
function counterDone() {
    if (state.phase === 'rest') {
        sounds.play('go');
        state.phase = 'work';
        state.total = 0;
        return;
    }
    if (state.phase === 'hold') {
        if (exercise.value.sides && state.side === 1) {
            state.side = 2;
            sounds.play('go');
            startCounter(currentSet.value.value, 'hold');
            return;
        }
        completeSet();
    }
}

// ── Sätze ──────────────────────────────────────────────────────────
function adjust(delta) {
    const s = currentSet.value;
    const step = exercise.value.timed ? 5 : 1;
    s.value = Math.max(exercise.value.timed ? 5 : 0, Math.min(exercise.value.timed ? 600 : 200, s.value + delta * step));
}
function pick(i) {
    if (state.phase !== 'work' || (!exercise.value.sets[i].done && i !== state.set)) return;
    state.set = i;
}
function startHold() {
    state.side = 1;
    sounds.play('go');
    startCounter(currentSet.value.value, 'hold');
}
/** Pause nach einem Satz; ohne Pause (0 s) geht es gleich weiter. */
function rest(seconds) {
    if (seconds <= 0) {
        state.phase = 'work';
        state.total = 0;
        sounds.play('go');
        return;
    }
    sounds.play('rest');
    startCounter(seconds, 'rest');
}
function completeSet() {
    const restAfter = exercise.value.rest;
    currentSet.value.done = true;
    const nextOpen = exercise.value.sets.findIndex((s) => !s.done);
    state.side = 1;
    if (nextOpen >= 0) {
        state.set = nextOpen;
        rest(restAfter);
        return;
    }
    // Übung fertig
    const nextEx = plan.findIndex((e, i) => i > state.ex && e.sets.some((s) => !s.done));
    if (nextEx < 0) {
        state.phase = 'summary';
        sounds.play('done');
        return;
    }
    state.ex = nextEx;
    state.set = exercise.value.sets.findIndex((s) => !s.done);
    rest(restAfter);
}
function addRest() {
    state.until += 15000;
    state.total += 15;
}
function skipRest() {
    state.until = Date.now();
    state.total = 0;
    state.phase = 'work';
    sounds.play('go');
}
function skipExercise() {
    const nextEx = plan.findIndex((e, i) => i > state.ex && e.sets.some((s) => !s.done));
    if (nextEx < 0) {
        state.phase = 'summary';
        return;
    }
    state.ex = nextEx;
    state.set = exercise.value.sets.findIndex((s) => !s.done);
    state.phase = 'work';
    state.total = 0;
}

// ── Speichern ──────────────────────────────────────────────────────
const saving = ref(false);
const error = ref('');
async function save() {
    saving.value = true;
    error.value = '';
    try {
        const exercises = plan.map((e) => ({
            key: e.key,
            name: e.name,
            sets: e.sets.filter((s) => s.done).map((s) => (e.timed ? { seconds: s.value } : { reps: s.value })),
        }));
        const minutes = Math.max(1, Math.round((Date.now() - startedAt.getTime()) / 60000));
        // Ohne Netz bleibt das Protokoll auf dem Gerät und geht später raus (28.12.2026).
        const res = await offline.submit({
            kind: 'strength', method: 'post', url: route('training-sessions.strength-log', props.session.id),
            data: { started_at: startedAt.toISOString(), exercises },
            label: 'Kraft abgehakt', sub: `${props.session.title} · ${minutes} min`, dedupe: `strength:${props.session.id}`,
            keep: {
                type: props.session.type, title: props.session.title, minutes, exercises,
                date: String(props.session.planned_date ?? '').slice(0, 10) || new Date().toISOString().slice(0, 10),
            },
        });
        emit('finished', res.queued ? { ...props.session, status: 'completed', queued: true } : res.data.session);
    } catch (e) {
        error.value = e?.response?.data?.message || 'Speichern hat nicht geklappt. Bitte noch einmal.';
    } finally {
        saving.value = false;
    }
}
function quit() {
    if (setsDone.value === 0) {
        emit('close');
        return;
    }
    state.confirm = true;
}

// ── Bildschirm an, Scrollen aus ────────────────────────────────────
let wakeLock = null;
async function keepAwake() {
    try {
        if (document.visibilityState === 'visible' && navigator.wakeLock) wakeLock = await navigator.wakeLock.request('screen');
    } catch { /* nicht erlaubt */ }
}
function onVisible() {
    now.value = Date.now();
    if (document.visibilityState === 'visible') keepAwake();
}
onMounted(() => {
    sounds.unlock();
    keepAwake();
    document.addEventListener('visibilitychange', onVisible);
    timer = setInterval(onTick, 250);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
    wakeLock?.release?.().catch(() => {});
});
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-[70] flex flex-col bg-canvas text-ink" role="dialog" aria-modal="true" aria-label="Geführtes Training">
            <div class="mx-auto flex w-full max-w-md flex-1 flex-col overflow-y-auto overscroll-contain px-4 pb-safe-sheet pt-[calc(env(safe-area-inset-top)+0.5rem)]">
                <!-- Kopf -->
                <div class="flex shrink-0 items-center justify-between py-1.5 text-[17px]">
                    <button type="button" class="min-h-[44px] text-accent active:opacity-60" @click="quit">Beenden</button>
                    <b v-if="state.phase !== 'summary'" class="text-[16px] font-semibold">Übung {{ state.ex + 1 }} von {{ plan.length }}</b>
                    <button type="button" class="flex min-h-[44px] min-w-[44px] items-center justify-end text-accent active:opacity-60"
                        :aria-label="sounds.enabled.value ? 'Töne aus' : 'Töne an'" @click="sounds.toggle()">
                        <svg v-if="sounds.enabled.value" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.114 5.636a9 9 0 0 1 0 12.728M16.463 8.288a5.25 5.25 0 0 1 0 7.424M6.75 8.25l4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" /></svg>
                        <svg v-else class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 9.75 19.5 12m0 0 2.25 2.25M19.5 12l2.25-2.25M19.5 12l-2.25 2.25m-10.5-6 4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" /></svg>
                    </button>
                </div>

                <template v-if="state.phase !== 'summary'">
                    <!-- Fortschritt je Übung -->
                    <div class="mb-2.5 mt-0.5 flex gap-1">
                        <i v-for="(e, i) in plan" :key="i" class="h-1 flex-1 rounded"
                            :class="e.sets.every((s) => s.done) ? 'bg-success' : i === state.ex ? 'bg-accent' : 'bg-surface-2'" />
                    </div>

                    <ExerciseImage :key="exercise.key" :start="exercise.image" :end="exercise.imageEnd" :alt="exercise.name" fade
                        class="shrink-0 rounded-card transition-[aspect-ratio] duration-300 ease-out-strong"
                        :class="state.phase === 'rest' || state.phase === 'hold' ? 'aspect-[2/1]' : 'aspect-[16/11]'" />
                    <h2 class="mt-2.5 text-[22px] font-extrabold leading-tight tracking-[-0.03em]">{{ exercise.name }}</h2>
                    <p v-if="exercise.load || exercise.sides" class="text-[13px] text-ink-3">
                        {{ [exercise.load, exercise.sides ? 'je Seite' : null].filter(Boolean).join(' · ') }}
                    </p>

                    <!-- Sätze -->
                    <div class="my-2.5 grid gap-1.5" :style="{ gridTemplateColumns: `repeat(${Math.min(exercise.sets.length, 4)}, minmax(0, 1fr))` }">
                        <button v-for="(s, i) in exercise.sets" :key="i" type="button"
                            class="rounded-xl p-2 text-center text-[13px] transition"
                            :class="s.done ? 'bg-success-soft text-success' : i === state.set ? 'bg-surface text-ink-3 outline outline-2 outline-accent' : 'bg-surface text-ink-3'"
                            @click="pick(i)">
                            <b class="block text-[18px] tabular-nums" :class="s.done ? 'text-success' : 'text-ink'">{{ s.value }}{{ unit(exercise) }}</b>
                            Satz {{ i + 1 }}<template v-if="s.done"> ✓</template>
                        </button>
                    </div>

                    <!-- Pause oder Halten: Ring -->
                    <template v-if="state.phase === 'rest' || state.phase === 'hold'">
                        <div class="relative mx-auto my-1.5 h-[170px] w-[170px]">
                            <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90">
                                <circle cx="50" cy="50" r="44" fill="none" class="stroke-surface-2" stroke-width="8" />
                                <circle cx="50" cy="50" r="44" fill="none" :class="state.phase === 'hold' ? 'stroke-success' : 'stroke-accent'" stroke-width="8"
                                    stroke-linecap="round" stroke-dasharray="276" :stroke-dashoffset="ringOffset" />
                            </svg>
                            <div class="absolute inset-0 grid place-content-center text-center">
                                <span class="text-[13px] text-ink-3">{{ state.phase === 'rest' ? 'Pause' : (exercise.sides ? `Seite ${state.side}` : 'Halten') }}</span>
                                <b class="font-rounded text-[44px] font-extrabold leading-none tracking-[-0.03em] tabular-nums">{{ clock(remaining) }}</b>
                                <span class="text-[13px] text-ink-3">{{ state.phase === 'rest' ? nextLabel : `von ${currentSet.value} s` }}</span>
                            </div>
                        </div>
                        <div v-if="state.phase === 'rest'" class="grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-[44px] rounded-xl bg-surface-2 text-[15px] font-semibold text-accent-ink active:bg-surface-3" @click="addRest">+15 s</button>
                            <button type="button" class="min-h-[44px] rounded-xl bg-surface-2 text-[15px] font-semibold text-accent-ink active:bg-surface-3" @click="skipRest">Überspringen</button>
                        </div>
                        <button v-else type="button" class="mt-2 min-h-[50px] w-full rounded-[14px] bg-surface-2 text-[16px] font-semibold text-accent-ink active:bg-surface-3" @click="completeSet">
                            Satz {{ state.set + 1 }} beenden
                        </button>
                    </template>

                    <!-- Arbeiten -->
                    <template v-else>
                        <div class="my-2 flex items-center justify-center gap-6">
                            <button type="button" class="h-12 w-12 rounded-full bg-surface-2 text-[26px] font-semibold text-accent-ink active:bg-surface-3" aria-label="weniger" @click="adjust(-1)">−</button>
                            <div class="min-w-[6rem] text-center">
                                <b class="font-rounded text-[44px] font-extrabold leading-none tracking-[-0.03em] tabular-nums">{{ currentSet.value }}</b>
                                <span class="block text-[13px] text-ink-3">{{ exercise.timed ? 'Sekunden' : 'Wiederholungen' }}</span>
                            </div>
                            <button type="button" class="h-12 w-12 rounded-full bg-surface-2 text-[26px] font-semibold text-accent-ink active:bg-surface-3" aria-label="mehr" @click="adjust(1)">+</button>
                        </div>
                        <button v-if="exercise.timed" type="button" class="mt-2 min-h-[50px] w-full rounded-[14px] bg-accent text-[16px] font-semibold text-on-accent active:opacity-80" @click="startHold">
                            Satz {{ state.set + 1 }} starten
                        </button>
                        <button v-else type="button" class="mt-2 min-h-[50px] w-full rounded-[14px] bg-accent text-[16px] font-semibold text-on-accent active:opacity-80" @click="completeSet">
                            Satz {{ state.set + 1 }} erledigt
                        </button>
                        <button type="button" class="mt-1 min-h-[44px] w-full text-[15px] text-ink-3 active:opacity-60" @click="skipExercise">Übung überspringen</button>
                    </template>
                </template>

                <!-- Zusammenfassung -->
                <template v-else>
                    <div class="mt-6 text-center">
                        <div class="mx-auto grid h-16 w-16 place-content-center rounded-full bg-success-soft text-success">
                            <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        </div>
                        <h2 class="mt-3 text-[28px] font-extrabold tracking-[-0.03em]">Geschafft</h2>
                        <p class="text-[15px] text-ink-3">{{ session.title }}</p>
                    </div>
                    <div class="mt-5 grid grid-cols-3 gap-1.5 text-center">
                        <div><b class="block font-rounded text-[26px] font-bold tabular-nums">{{ minutes }}<small class="ml-0.5 text-[14px] font-semibold text-ink-3">min</small></b><span class="text-[12px] text-ink-3">Dauer</span></div>
                        <div><b class="block font-rounded text-[26px] font-bold tabular-nums">{{ exercisesDone }}</b><span class="text-[12px] text-ink-3">Übungen</span></div>
                        <div><b class="block font-rounded text-[26px] font-bold tabular-nums">{{ setsDone }}</b><span class="text-[12px] text-ink-3">Sätze</span></div>
                    </div>
                    <div class="mt-5 overflow-hidden rounded-[14px] bg-surface">
                        <div v-for="e in plan" :key="e.key" class="flex items-center justify-between border-t-[0.5px] border-line px-3 py-2.5 text-[15px] first:border-t-0">
                            <span class="min-w-0 truncate font-semibold">{{ e.name }}</span>
                            <span class="ml-3 shrink-0 tabular-nums text-ink-3">
                                {{ e.sets.filter((s) => s.done).map((s) => s.value + unit(e)).join(' · ') || 'ausgelassen' }}
                            </span>
                        </div>
                    </div>
                    <p class="mt-3 text-center text-[13px] text-ink-3">Hast du mit der Uhr aufgezeichnet, kommen Puls und Dauer später dazu.</p>
                    <p v-if="error" class="mt-2 text-center text-[13px] text-danger">{{ error }}</p>
                    <button type="button" class="mt-4 min-h-[50px] w-full rounded-[14px] bg-accent text-[16px] font-semibold text-on-accent active:opacity-80 disabled:opacity-60"
                        :disabled="saving" @click="save">{{ saving ? 'Wird gespeichert…' : 'Als erledigt speichern' }}</button>
                </template>
            </div>

            <!-- Beenden? -->
            <div v-if="state.confirm" class="fixed inset-0 z-[71] flex items-end justify-center bg-black/50 p-4 sm:items-center" @click.self="state.confirm = false">
                <div class="w-full max-w-sm rounded-sheet bg-surface p-4 pb-safe-sheet text-center">
                    <p class="text-[17px] font-semibold">Training beenden?</p>
                    <p class="mt-1 text-[15px] text-ink-3">{{ setsDone }} {{ setsDone === 1 ? 'Satz' : 'Sätze' }} geschafft.</p>
                    <button type="button" class="mt-4 min-h-[50px] w-full rounded-[14px] bg-accent text-[16px] font-semibold text-on-accent" @click="state.confirm = false; state.phase = 'summary'">Speichern, was ich geschafft habe</button>
                    <button type="button" class="mt-2 min-h-[50px] w-full rounded-[14px] bg-surface-2 text-[16px] font-semibold text-danger" @click="emit('close')">Verwerfen</button>
                    <button type="button" class="mt-2 min-h-[44px] w-full text-[15px] text-accent" @click="state.confirm = false">Weitertrainieren</button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
