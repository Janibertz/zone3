<script setup>
/**
 * „Diese Woche“ und „Die nächsten Wochen“ (Mockup „Zone3 mit mehr Leben“,
 * 10.11.2026). Bis 12.11.2026 nur am Desktop; Jan: „Warum ist die in der App
 * nicht? Was heissen die Balken?“ Jetzt auch am Telefon, und jeder Abschnitt
 * der Wochenbalken erklärt sich: Hover (Maus) bzw. Antippen (Finger) zeigt
 * eine Blase mit Tag, Art, Dauer und Strecke; ein zweites Tippen bzw. ein
 * Klick öffnet die Details. Darunter eine Legende mit den Farben, die
 * tatsächlich vorkommen.
 *
 * In den Balken hat jede Farbe genau eine Bedeutung (Jan, 12.11.2026):
 * Kraft, Rumpf und Mobilität sind grau statt orange (sonst wie Tempo),
 * Alternativtraining (Rad, Schwimmen) ist lila gestreift (sonst wie der
 * lange Lauf).
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { isMissed, isRunSession, plannedRunKm, sessionType, withDayPart } from '@/Composables/useSessionTypes';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { fmtNum } from '@/Composables/useFormat';
import { useFinePointer } from '@/Composables/useFinePointer';

const props = defineProps({
    event:    { type: Object, required: true },
    sessions: { type: Array, default: () => [] },
    /** Summen der laufenden Woche vom Server (`TrainingWeek`), sonst wird aus den Einheiten gezählt. */
    week:     { type: Object, default: null },
    /** Die Trainingspause mit ihren Tagen (`TrainingWeek::pause()`), oder null. */
    pause:    { type: Object, default: null },
    /** Erste Woche, die der Plan noch nicht kennt, oder null: dann keine Zeile „noch offen“. */
    laterFrom: { type: String, default: null },
    /** Text der Karte (`laterCard` der Planseite): eingetragen, Planungstag, weitere Wochen. */
    laterCard: { type: Object, default: null },
    /** Mutiges Design am Desktop (Board „Desktop · Plan“, 24.12.2026): hohe Tageskacheln. */
    bold:     { type: Boolean, default: false },
    phaseLabels: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['open', 'later']);

const laterLabel = computed(() => props.laterFrom
    ? new Date(props.laterFrom + 'T12:00:00').toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace(/^(\p{L}+)\./u, '$1')
    : null);

const fine = useFinePointer();

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const todayIso = iso(new Date());
function mondayOf(dateIso) {
    const d = new Date(dateIso + 'T00:00:00');
    d.setDate(d.getDate() - ((d.getDay() + 6) % 7));
    return iso(d);
}
function addDays(dateIso, n) {
    const d = new Date(dateIso + 'T00:00:00');
    d.setDate(d.getDate() + n);
    return iso(d);
}

const isRun = isRunSession;
const isCross = (s) => s.type === 'cross_training' || (!!s.sport_label && !isRun(s));
const isGym = (s) => ['strength', 'core', 'mobility'].includes(s.type);

/** Farbe einer Einheit in Balken und Kacheln: eine Farbe je Laufart und Sportart („Zone3 mutig“). */
function look(s) {
    const meta = sessionType(s.type, s.sport_type);
    return { cls: meta.dot, style: null, key: meta.accent, dark: meta.accent !== 'neutral' };
}

const LEGEND = [
    { key: 'interval', label: 'Intervall',         cls: 'bg-sport-interval' },
    { key: 'tempo',    label: 'Tempo',             cls: 'bg-sport-tempo' },
    { key: 'easy',     label: 'Locker',            cls: 'bg-sport-easy' },
    { key: 'long',     label: 'Langer Lauf',       cls: 'bg-sport-long' },
    { key: 'race',     label: 'Rennen & Test',     cls: 'bg-sport-race' },
    { key: 'strength', label: 'Kraft & Mobilität', cls: 'bg-sport-strength' },
    { key: 'bike',     label: 'Rad',               cls: 'bg-sport-bike' },
    { key: 'swim',     label: 'Schwimmen',         cls: 'bg-sport-swim' },
];

const sizeOf = (s) => s.duration_min || (s.distance_km ? s.distance_km * 6 : 20);

function typeLabel(s) {
    if (isCross(s)) return s.sport_label || 'Alternativtraining';
    return sessionType(s.type).label;
}

function describe(s) {
    const day = new Date(s.planned_date + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace(/\.,?/, '');
    const parts = [day, withDayPart(typeLabel(s), s)];
    if (s.duration_min) parts.push(`${s.duration_min} min`);
    if (s.distance_km && isRun(s)) parts.push(`${fmtNum(s.distance_km)} km`);
    return parts.join(' · ');
}

// ── Diese Woche ─────────────────────────────────────────────────────────
const thisMonday = mondayOf(todayIso);

const pauseDays = computed(() => new Set(props.pause?.days ?? []));

const weekDays = computed(() => Array.from({ length: 7 }, (_, i) => {
    const date = addDays(thisMonday, i);
    const day = props.sessions.filter((s) => s.planned_date === date && s.status !== 'skipped');
    const main = day.find((s) => s.type !== 'rest' && isRun(s)) ?? day.find((s) => s.type !== 'rest') ?? null;
    const active = main && main.type !== 'rest';
    const lk = active ? look(main) : null;
    const done = main?.status === 'completed';
    const short = new Date(date + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'short' }).replace('.', '');
    let value = null; let unit = null;
    if (main?.distance_km && isRun(main)) { value = fmtNum(main.distance_km); unit = 'km'; }
    else if (main?.duration_min) { value = String(main.duration_min); unit = 'min'; }
    return {
        date, main, active, look: lk, done, value, unit, short,
        // Tag der Trainingspause: „Pause“ statt „Ruhetag“ (Jan, 04.12.2026).
        pause: !active && pauseDays.value.has(date),
        // Der Tag ist ohne Training verstrichen: blass, Tipp öffnet „Nachholen“.
        missed: isMissed(main),
        // Der Laufclub vor dem Planstart: sichtbar, aber ohne Details.
        appointment: main?.status === 'appointment',
        label: date === todayIso ? `${short} · heute` : short,
        head: `${short} ${Number(date.slice(8))}.`,
        kind: active ? typeLabel(main) : null,
        today: date === todayIso,
        extra: day.filter((s) => s !== main && s.type !== 'rest').length,
    };
}));

const hasMissed = computed(() => weekDays.value.some((d) => d.missed));

const weekSummary = computed(() => {
    const list = props.sessions.filter((s) => mondayOf(s.planned_date) === thisMonday && s.type !== 'rest' && s.status !== 'skipped');
    const km = props.week?.monday === thisMonday ? props.week.planned_km : plannedRunKm(list);
    const min = list.reduce((t, s) => t + (s.duration_min || 0), 0);
    const parts = [];
    if (km) parts.push(`${fmtNum(km)} km`);
    if (min) parts.push(`${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')} h`);
    return parts.join(' · ');
});

/** „28.12. · Aufbau“: Montag der Woche und ihre Phase aus `event.phase_track` (ab Planstart). */
function boldLabel(monday, fallback) {
    const d = new Date(monday + 'T00:00:00');
    const date = `${d.getDate()}.${d.getMonth() + 1}.`;
    const began = props.event.plan_began;
    const track = props.event.phase_track ?? [];
    if (!began || !track.length) return `${date} · ${fallback}`;
    let left = Math.round((d - new Date(began + 'T00:00:00')) / 86400000);
    const seg = left < 0 ? null : track.find((t) => (left -= t.days) < 0);
    const name = seg ? props.phaseLabels[seg.key] : null;
    return name ? `${date} · ${name}` : `${date} · ${fallback}`;
}

// ── Die nächsten Wochen ─────────────────────────────────────────────────
const nextWeeks = computed(() => {
    const groups = new Map();
    props.sessions
        .filter((s) => s.planned_date >= addDays(thisMonday, 7) && s.type !== 'rest' && s.status !== 'skipped')
        .forEach((s) => {
            const key = mondayOf(s.planned_date);
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(s);
        });

    const weeks = [...groups.entries()].sort(([a], [b]) => a.localeCompare(b)).slice(0, 6).map(([key, list]) => {
        list = [...list].sort((a, b) => a.planned_date.localeCompare(b.planned_date) || (a.sort_order ?? 0) - (b.sort_order ?? 0));
        const km = plannedRunKm(list);
        const parts = list.map((s) => ({ session: s, look: look(s), size: sizeOf(s), text: describe(s) }));
        const size = parts.reduce((t, p) => t + p.size, 0);
        const offset = Math.round((new Date(key) - new Date(thisMonday)) / (7 * 86400000));
        const week = props.event.progress && !(props.event.progress.starts_in > 0) ? props.event.progress.week + offset : null;
        const date = new Date(key + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'short' });
        const label = week ? `Woche ${week}` : `Ab ${date}`;
        // Am Telefon ist die Spalte schmal: „Ab 16. Nov.“ bräche um.
        const short = week ? `Wo. ${week}` : date;
        return { key, label: props.bold ? boldLabel(key, label) : label, short, km, parts, size };
    });

    // Maßstab ist auch die laufende Woche, sonst füllt eine einzelne Einheit den ganzen Balken.
    const current = props.sessions
        .filter((s) => mondayOf(s.planned_date) === thisMonday && s.type !== 'rest' && s.status !== 'skipped')
        .reduce((t, s) => t + sizeOf(s), 0);
    const max = Math.max(1, current, ...weeks.map((w) => w.size));
    return weeks.map((w) => {
        let run = 0;
        const parts = w.parts.map((p) => {
            const center = ((run + p.size / 2) / max) * 100;
            run += p.size;
            return { ...p, center };
        });
        return { ...w, parts, rest: Math.max(0, max - w.size) };
    });
});

const legend = computed(() => {
    const keys = new Set(nextWeeks.value.flatMap((w) => w.parts.map((p) => p.look.key)));
    return LEGEND.filter((l) => keys.has(l.key));
});

// ── Erklärung je Abschnitt ──────────────────────────────────────────────
const picked = ref(null);   // per Tipp gewählt: { week, i }
const hovered = ref(null);  // unter der Maus
const shown = computed(() => (fine.value ? hovered.value ?? picked.value : picked.value));

const isShown = (wk, i) => shown.value?.week === wk && shown.value?.i === i;
const dimmed = (wk) => shown.value?.week === wk;
const shownPart = (w) => (shown.value?.week === w.key ? w.parts[shown.value.i] ?? null : null);

function tap(wk, i, part) {
    if (fine.value || isShown(wk, i)) {
        picked.value = null;
        emit('open', part.session);
        return;
    }
    picked.value = { week: wk, i };
}

function bubbleStyle(center) {
    if (center < 30) return { left: `${center}%`, transform: 'translateX(-14px)' };
    if (center > 70) return { left: `${center}%`, transform: 'translateX(calc(-100% + 14px))' };
    return { left: `${center}%`, transform: 'translateX(-50%)' };
}

const root = ref(null);
function outside(e) {
    if (picked.value && root.value && !e.target.closest?.('[data-week-bar]')) picked.value = null;
}
onMounted(() => document.addEventListener('click', outside));
onBeforeUnmount(() => document.removeEventListener('click', outside));
</script>

<template>
    <div ref="root" class="flex flex-col" :class="bold ? 'gap-9' : 'gap-6'">
        <!-- Diese Woche -->
        <section aria-label="Diese Woche">
            <div class="mb-3 flex items-baseline justify-between gap-3">
                <h2 class="font-extrabold tracking-[-0.02em] text-ink" :class="bold ? 'text-[26px] font-black tracking-[-0.03em]' : 'text-[22px]'">Diese Woche</h2>
                <span class="text-[15px] tabular-nums text-ink-3">{{ weekSummary }}</span>
            </div>
            <div v-if="bold" data-testid="bold-plan-week-desk" class="grid grid-cols-7 gap-2.5 xl:gap-3.5">
                <div v-for="d in weekDays" :key="d.date" class="flex min-w-0 flex-col gap-2" :data-drop-date="d.date >= todayIso ? d.date : null">
                    <span class="px-1 text-[13px]" :class="d.today ? 'font-black text-ink' : 'font-bold text-ink-3'">{{ d.head }}</span>
                    <component :is="d.active && !d.appointment ? 'button' : 'div'"
                        :type="d.active && !d.appointment ? 'button' : undefined" @click="d.active && !d.appointment && emit('open', d.main)"
                        :aria-label="d.active ? `${d.label}: ${d.main.title}${d.missed ? ' (verpasst)' : ''}` : `${d.label}: ${d.pause ? 'Pause' : 'Ruhetag'}`"
                        :data-day="d.done ? 'done' : d.pause ? 'pause' : !d.active ? 'rest' : d.missed ? 'missed' : d.today ? 'today' : 'open'"
                        class="relative flex min-h-[300px] min-w-0 flex-1 flex-col overflow-hidden rounded-[22px] p-3.5 text-left transition-transform duration-150 ease-out-strong xl:min-h-[326px] xl:p-4"
                        :class="[
                            !d.active ? (d.pause ? 'bg-pause-stripes text-ink' : 'border-2 border-dashed border-line text-ink-3')
                                : (d.done || d.today) && !d.missed && !d.appointment ? [d.look.cls, d.look.dark ? 'text-[#0B0B12]' : 'text-white'] : 'bg-surface text-ink',
                            d.active && !d.appointment ? 'active:scale-[0.98]' : '',
                            d.today && d.active ? 'ring-[3px] ring-ink ring-offset-[3px] ring-offset-canvas' : '',
                            d.missed ? 'opacity-50' : '',
                        ]">
                        <template v-if="d.active">
                            <span v-if="!(d.done || d.today) || d.missed || d.appointment" aria-hidden="true" class="absolute inset-x-0 top-0 h-1.5" :class="d.look.cls" />
                            <span class="flex items-start justify-between gap-2">
                                <span class="min-w-0 text-[11px] font-extrabold uppercase leading-tight tracking-[0.07em]" :class="(d.done || d.today) && !d.missed && !d.appointment ? 'opacity-70' : 'text-ink-3'" lang="de" style="hyphens: auto">{{ d.appointment ? 'Termin' : d.missed ? 'Verpasst' : d.kind }}</span>
                                <span v-if="d.done" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[#0B0B12] text-white" role="img" aria-label="erledigt">
                                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5L20 7" /></svg>
                                </span>
                            </span>
                            <span class="mt-2 line-clamp-4 text-[17px] font-black leading-[1.15] tracking-[-0.02em] xl:text-[19px]" lang="de" style="hyphens: auto">{{ d.main.title }}</span>
                            <span v-if="d.extra" class="mt-1 text-[12px] font-bold opacity-70">+ {{ d.extra }} weitere</span>
                            <span class="mt-auto block w-full pt-3">
                                <StepProfile v-if="d.main.steps?.length" :steps="d.main.steps" :height="44"
                                    :tone="(d.done || d.today) && !d.missed && !d.appointment ? 'ink' : 'zone'" aria-hidden="true" />
                                <span v-if="d.value" class="mt-2.5 block whitespace-nowrap font-rounded text-[26px] font-black leading-none tracking-[-0.04em] tabular-nums xl:text-[30px]">{{ d.value }}<span class="ml-1 text-[13px] font-extrabold tracking-normal">{{ d.unit }}</span></span>
                            </span>
                        </template>
                        <span v-else class="m-auto text-[14px] font-extrabold">{{ d.pause ? 'Pause' : 'Ruhetag' }}</span>
                    </component>
                </div>
            </div>
            <div v-else class="grid grid-cols-7 gap-1.5 lg:gap-3">
                <component :is="d.active && !d.appointment ? 'button' : 'div'" v-for="d in weekDays" :key="d.date"
                    :type="d.active && !d.appointment ? 'button' : undefined" @click="d.active && !d.appointment && emit('open', d.main)"
                    :aria-label="d.active ? `${d.label}: ${d.main.title}${d.missed ? ' (verpasst)' : ''}` : `${d.label}: ${d.pause ? 'Pause' : 'Ruhetag'}`"
                    class="relative flex h-[112px] min-w-0 flex-col justify-between overflow-hidden rounded-[14px] p-2 text-left transition lg:h-[190px] lg:rounded-[18px] lg:p-3.5"
                    :class="[
                        d.done && d.look ? [d.look.cls, d.look.dark ? 'text-black' : 'text-white'] : d.pause ? 'bg-pause-stripes text-ink' : 'bg-surface text-ink',
                        d.active && !d.appointment ? 'active:scale-[0.97]' : '',
                        d.today ? 'ring-2 ring-accent ring-offset-2 ring-offset-canvas' : '',
                        d.missed ? 'opacity-50' : '',
                    ]"
                    :style="d.done && d.look ? d.look.style : null">
                    <span v-if="d.active && !d.done" aria-hidden="true" class="absolute inset-x-0 top-0 h-1" :class="d.look.cls" :style="d.look.style" />
                    <span class="flex items-center justify-between text-[12px] font-bold lg:text-[13px]" :class="d.done ? '' : 'text-ink-3'">
                        <span class="lg:hidden">{{ d.short }}</span>
                        <span class="hidden lg:inline">{{ d.label }}</span>
                        <svg v-if="d.done" class="h-3.5 w-3.5 lg:h-4 lg:w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" role="img" aria-label="erledigt"><path d="M5 12l5 5L20 7" /></svg>
                    </span>
                    <span v-if="d.pause" class="text-[12px] font-bold text-ink-2 lg:text-[16px]">Pause</span>
                    <span v-else-if="!d.active" class="text-[12px] font-bold text-ink-3 lg:text-[16px]">
                        <span class="lg:hidden">Ruhe</span><span class="hidden lg:inline">Ruhetag</span>
                    </span>
                    <span v-else class="min-w-0">
                        <span class="hidden text-[16px] font-extrabold leading-5 lg:line-clamp-3">{{ d.main.title }}</span>
                        <span v-if="d.value" class="block font-rounded text-[16px] font-extrabold leading-tight tabular-nums lg:mt-1 lg:text-[22px]">{{ d.value }}<span class="block text-[11px] font-semibold lg:inline lg:text-[12px]" :class="d.done ? '' : 'text-ink-3'"><span class="hidden lg:inline"> </span>{{ d.unit }}</span></span>
                        <span v-if="!d.value && d.appointment" class="block text-[12px] font-bold leading-tight lg:mt-1 lg:text-[13px] lg:text-ink-3">Termin</span>
                        <span v-if="d.extra" class="mt-0.5 hidden text-[12px] font-semibold lg:block" :class="d.done ? 'opacity-75' : 'text-ink-3'">+ {{ d.extra }} weitere</span>
                    </span>
                    <!-- Der Ablauf als Höhenprofil: Breite = Dauer, Höhe = Zone (Mockup 25.11.2026). -->
                    <span v-if="d.active && d.main.steps?.length" class="block w-full" aria-hidden="true">
                        <StepProfile class="lg:hidden" :steps="d.main.steps" :height="16" :gap="1" :tone="d.done ? 'light' : 'zone'" />
                        <StepProfile class="hidden lg:flex" :steps="d.main.steps" :height="26" :tone="d.done ? 'light' : 'zone'" />
                    </span>
                </component>
            </div>
            <p v-if="!bold" class="mx-1 mt-2.5 text-[13px] text-ink-3">Erledigt ist ganz in der Farbe, geplant hat eine Farbkante oben<template v-if="hasMissed">, verpasst ist blass (antippen zum Nachholen)</template>. Unten der Ablauf: Breite ist die Dauer, Höhe die Zone.</p>
        </section>

        <!-- Die nächsten Wochen -->
        <section v-if="nextWeeks.length" aria-label="Die nächsten Wochen" class="bg-surface px-4 py-5 lg:px-7 lg:py-6" :class="bold ? 'rounded-[32px] lg:px-8 lg:py-7' : 'rounded-card lg:rounded-[24px]'">
            <h2 class="mb-4 text-[22px] font-extrabold tracking-[-0.02em] text-ink">Die nächsten Wochen</h2>
            <div class="flex flex-col gap-2 lg:gap-2.5">
                <div v-for="w in nextWeeks" :key="w.key" class="grid grid-cols-[64px_minmax(0,1fr)_56px] items-center gap-3 lg:gap-4" :class="bold ? 'lg:grid-cols-[170px_minmax(0,1fr)_80px]' : 'lg:grid-cols-[110px_minmax(0,1fr)_80px]'">
                    <span class="whitespace-nowrap text-[13px] font-bold text-ink lg:text-[15px]"><span class="lg:hidden">{{ w.short }}</span><span class="hidden lg:inline">{{ w.label }}</span></span>
                    <div class="relative flex h-8 gap-[3px]" data-week-bar>
                        <button v-for="(p, i) in w.parts" :key="i" type="button"
                            class="flex h-full min-w-[6px] items-center"
                            :style="{ flex: p.size }"
                            :aria-label="p.text"
                            @click.stop="tap(w.key, i, p)"
                            @mouseenter="fine && (hovered = { week: w.key, i })"
                            @mouseleave="fine && (hovered = null)">
                            <span class="block h-3.5 w-full transition-opacity duration-150"
                                :class="[p.look.cls, i === 0 ? 'rounded-l-[7px]' : '', i === w.parts.length - 1 && !w.rest ? 'rounded-r-[7px]' : '',
                                    dimmed(w.key) && !isShown(w.key, i) ? 'opacity-35' : '']"
                                :style="p.look.style" />
                        </button>
                        <span v-if="w.rest" class="flex h-full items-center" :style="{ flex: w.rest }" aria-hidden="true">
                            <span class="block h-3.5 w-full rounded-r-[7px] bg-surface-2" />
                        </span>

                        <Transition enter-active-class="transition duration-150 ease-out-strong" enter-from-class="opacity-0 translate-y-1"
                            leave-active-class="transition duration-100 ease-out-strong" leave-to-class="opacity-0">
                            <div v-if="shownPart(w)" :key="shown.i" role="status"
                                class="pointer-events-none absolute bottom-full z-20 mb-0.5 whitespace-nowrap rounded-[10px] bg-ink px-2.5 py-1.5 text-[13px] font-semibold text-canvas shadow-lg"
                                :style="bubbleStyle(shownPart(w).center)">
                                {{ shownPart(w).text }}
                                <span v-if="!fine" class="block text-[11px] font-medium opacity-70">Nochmal tippen für Details</span>
                            </div>
                        </Transition>
                    </div>
                    <span class="text-right text-[13px] font-bold tabular-nums text-ink lg:text-[15px]">{{ w.km ? fmtNum(w.km) + ' km' : '' }}</span>
                </div>
            </div>

            <div class="mt-4 flex flex-wrap gap-x-4 gap-y-1.5 border-t border-line pt-3.5">
                <span v-for="l in legend" :key="l.key" class="flex items-center gap-1.5 text-[13px] text-ink-2">
                    <span class="h-2.5 w-2.5 rounded-full" :class="l.cls ?? l.key" :style="l.style" aria-hidden="true" />
                    {{ l.label }}
                </span>
            </div>
            <p class="mt-2 text-[13px] text-ink-3">
                Ein Abschnitt ist eine Einheit (Mo bis So), die Breite ihre Dauer. Rechts die Laufkilometer.
                {{ fine ? 'Mit der Maus darauf zeigen' : 'Antippen' }} für Details.
            </p>
            <!-- Wo die Wochen aufhören: die Zeit danach vorab eintragen (Jan, 08.12.2026). -->
            <button v-if="laterFrom && laterCard" type="button" data-later-weeks-overview :data-entered="laterCard.entered ? '' : null" @click="emit('later', laterFrom)"
                class="mt-4 flex w-full items-center gap-3 rounded-field border px-4 py-3 text-left transition-colors hover:bg-surface-2 active:bg-surface-2"
                :class="laterCard.entered ? 'border-solid border-accent/40' : 'border-dashed border-line'">
                <svg v-if="laterCard.entered" class="h-5 w-5 shrink-0 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
                <svg v-else class="h-5 w-5 shrink-0 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" /></svg>
                <span class="min-w-0 flex-1 text-[15px] text-ink-2">
                    <template v-if="laterCard.entered"><b class="font-semibold text-ink">Woche ab {{ laterCard.week }}: deine Zeiten sind eingetragen.</b> {{ laterCard.planOn }}</template>
                    <template v-else><b class="font-semibold text-ink">Ab {{ laterLabel }} noch nicht geplant.</b> Urlaub oder volle Woche? Trag deine Zeit schon jetzt ein.</template>
                    <template v-if="laterCard.others">{{ ' ' + laterCard.others }}</template>
                </span>
                <span class="shrink-0 text-[15px] font-semibold text-accent">{{ laterCard.entered ? 'Ansehen' : 'Eintragen' }}</span>
            </button>
        </section>
    </div>
</template>
