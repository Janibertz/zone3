<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import AppCard from '@/Components/UI/AppCard.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import ListRow from '@/Components/UI/ListRow.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import OpenGoalFields from '@/Components/Goal/OpenGoalFields.vue';
import TriGoalPicker from '@/Components/Triathlon/TriGoalPicker.vue';
import RaceHero from '@/Components/Events/Bold/RaceHero.vue';
import RaceRow from '@/Components/Events/Bold/RaceRow.vue';
import { useBold } from '@/Composables/useBold';
import { useNewNav } from '@/Composables/useNewNav';
import PlanTabHeader from '@/Components/Plan/PlanTabHeader.vue';
import { useBelowLg } from '@/Composables/useBelowLg';
import { fmtNum, clock } from '@/Composables/useFormat';
import { Head, Link, useForm, router, usePage } from '@inertiajs/vue3';
import { ref, computed, watch, onMounted } from 'vue';

const props = defineProps({
    events: Array,
    status: String,
    active_plan_event_id: { type: Number, default: null },
    active_plan_is_open:  { type: Boolean, default: false },
});

// ── Gliederung wie im Mockup: das nächste Rennen groß, dann „Danach“ und „Gelaufen“ ──
const upcomingEvents = computed(() => props.events
    .filter(e => e.days_until >= 0)
    .sort((x, y) => x.event_date.localeCompare(y.event_date)));
const pastEvents = computed(() => props.events
    .filter(e => e.days_until < 0)
    .sort((x, y) => y.event_date.localeCompare(x.event_date)));

/** Groß steht das Rennen, auf das der Plan hinläuft — ohne Plan das nächste. */
const featured = computed(() =>
    upcomingEvents.value.find(e => e.id === props.active_plan_event_id) ?? upcomingEvents.value[0] ?? null);
const later = computed(() => upcomingEvents.value.filter(e => e.id !== featured.value?.id));

// ── Modal state ──────────────────────────────────────────────────────────────
const showModal   = ref(false);
const editingEvent = ref(null);

const form = useForm({
    name:                '',
    event_date:          '',
    race_distance:       '10km',
    distance_km:         '',
    priority:            'B',
    target_time_hours:   0,
    target_time_minutes: 0,
    target_yards:        '',
    notes:               '',
    // Plan ohne Rennen (10.11.2026)
    goal_type:           'race',
    open_focus:          'base',
    open_test:           true,
    plan_start_date:     null,
});

const isOpenForm = computed(() => form.goal_type === 'open');

// ── Triathlon (Paket T1, geschlossene Beta) ─────────────────────────────────
// Nur wer im Admin freigeschaltet ist, sieht „Triathlon“; ein bestehendes
// Triathlon-Ziel bleibt bearbeitbar. Im Formular ist es ein dritter Zustand
// von `goal_type`, an den Server geht es als `sport = triathlon`.
const page = usePage();
const triOffered = computed(() => !!page.props.auth?.triathlon);
const isTriForm = computed(() => form.goal_type === 'tri');
const triGoal = ref({ race_distance: 'tri_sprint', swim_m: null, bike_km: null, run_km: null, race_date: '' });
const goalKinds = computed(() => [
    { value: 'race', label: 'Ein Rennen' },
    ...(triOffered.value ? [{ value: 'tri', label: 'Triathlon' }] : []),
    { value: 'open', label: 'Ohne Rennen' },
]);
const todayIso = new Date(Date.now() + 864e5).toLocaleDateString('sv-SE');
const openFields = computed({
    get: () => ({ open_focus: form.open_focus, race_distance: form.race_distance, open_test: form.open_test, plan_start_date: form.plan_start_date }),
    set: (v) => { form.open_focus = v.open_focus; form.race_distance = v.race_distance; form.open_test = v.open_test; form.plan_start_date = v.plan_start_date; },
});
watch(() => form.goal_type, (t) => {
    if (editingEvent.value) return;
    form.race_distance = '10km';
    if (t === 'race' || t === 'tri') form.name = '';
    if (t === 'tri') {
        form.priority = 'A';
        triGoal.value = { race_distance: 'tri_sprint', swim_m: null, bike_km: null, run_km: null, race_date: '' };
    }
});

function openCreate(type = 'race') {
    editingEvent.value = null;
    form.reset();
    form.goal_type = type;
    form.race_distance = '10km';
    form.priority = 'B';
    form.target_time_hours = 0;
    form.target_time_minutes = 0;
    form.target_yards = '';
    showModal.value = true;
}

// `?new=1` (vom leeren Plan-Tab) öffnet gleich das Formular.
onMounted(() => {
    const q = new URLSearchParams(window.location.search).get('new');
    if (q === '1') openCreate();
    if (q === 'open') openCreate('open');
});

function openEdit(event) {
    editingEvent.value = event;
    if (event.sport === 'triathlon') {
        triGoal.value = {
            race_distance: event.race_distance,
            swim_m:  event.race_distance === 'tri_volks' ? event.legs?.swim_m ?? null : null,
            bike_km: event.race_distance === 'tri_volks' ? event.legs?.bike_km ?? null : null,
            run_km:  event.race_distance === 'tri_volks' ? event.legs?.run_km ?? null : null,
            race_date: event.event_date,
        };
    }
    form.name                = event.name;
    form.event_date          = event.event_date;
    form.race_distance       = event.race_distance;
    form.distance_km         = event.distance_km ?? '';
    form.priority            = event.priority;
    form.target_time_hours   = event.target_time_hours;
    form.target_time_minutes = event.target_time_minutes;
    form.target_yards        = event.target_yards ?? '';
    form.notes               = event.notes ?? '';
    form.goal_type           = event.goal_type ?? 'race';
    form.open_focus          = event.open_focus ?? 'base';
    form.open_test           = event.open_test ?? true;
    if (event.sport === 'triathlon') form.goal_type = 'tri';
    showModal.value = true;
}

function closeModal() {
    showModal.value = false;
    editingEvent.value = null;
    form.reset();
    form.clearErrors();
}

function triPayload(data) {
    if (data.goal_type !== 'tri') return data;
    return {
        sport: 'triathlon',
        name: data.name,
        event_date: triGoal.value.race_date,
        race_distance: triGoal.value.race_distance,
        swim_m: triGoal.value.swim_m,
        bike_km: triGoal.value.bike_km,
        run_km: triGoal.value.run_km,
        priority: data.priority,
        target_time_hours: data.target_time_hours,
        target_time_minutes: data.target_time_minutes,
        notes: data.notes,
    };
}

function submitForm() {
    form.transform(triPayload);
    if (editingEvent.value) {
        form.patch(route('events.update', editingEvent.value.id), {
            onSuccess: closeModal,
        });
    } else {
        form.post(route('events.store'), {
            onSuccess: closeModal,
        });
    }
}

// ── Plan state helpers ───────────────────────────────────────────────────────
// thisEventHasPlan: this event owns the active plan
// anotherEventHasPlan: a *different* event owns the active plan → block
function anotherEventHasPlan(event) {
    // Ein Plan ohne Rennen sperrt nichts: das Rennen übernimmt ab Montag.
    if (props.active_plan_is_open && event.goal_type !== 'open') return false;
    return props.active_plan_event_id !== null && props.active_plan_event_id !== event.id;
}

/** Das Rennen löst beim Erstellen den laufenden Plan ohne Rennen ab. */
function takesOverOpenPlan(event) {
    return props.active_plan_is_open && event.goal_type !== 'open' && !event.plan_generated_at;
}

const isOpen = (e) => e?.goal_type === 'open';

// ── Delete ───────────────────────────────────────────────────────────────────
const confirmingDelete = ref(null);

function deleteEvent(event) {
    router.delete(route('events.destroy', event.id), {
        onSuccess: () => { confirmingDelete.value = null; detail.value = null; },
    });
}

// ── Helpers ──────────────────────────────────────────────────────────────────
const raceDistances = [
    { value: '5km',            label: '5 km' },
    { value: '10km',           label: '10 km' },
    { value: 'half_marathon',  label: 'Halbmarathon' },
    { value: 'marathon',       label: 'Marathon' },
    { value: 'custom',         label: 'Eigene Distanz' },
    { value: 'backyard_ultra', label: 'Backyard Ultra' },
];

// Standard Backyard loop distance (km) — mirrors Event::BACKYARD_LAP_KM
const BACKYARD_LAP_KM = 6.706;
const isBackyard = computed(() => form.race_distance === 'backyard_ultra');
const backyardTargetKm = computed(() =>
    form.target_yards ? (Number(form.target_yards) * BACKYARD_LAP_KM).toFixed(1).replace('.', ',') : null
);

const PRIORITY_LABEL = { A: 'Hauptrennen', B: 'Wichtiges Rennen', C: 'Trainingsrennen' };

function featuredLabel(e) {
    if (isOpen(e)) return `Ohne Rennen · Block ${e.block_number ?? 1}`;
    return e.id === props.active_plan_event_id ? 'Zielrennen' : PRIORITY_LABEL[e.priority];
}

function longDate(d) {
    return new Date(d + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
}
const monthShort = (d) => new Date(d + 'T00:00:00').toLocaleDateString('de-DE', { month: 'short' }).replace('.', '');
const dayNum = (d) => new Date(d + 'T00:00:00').getDate();

function countdown(days) {
    if (days === 0) return { value: 'Heute', unit: '' };
    if (days === 1) return { value: 'Morgen', unit: '' };
    return { value: fmtNum(days, 0), unit: 'Tage' };
}

function distance(e) {
    // Triathlon: „Sprint“, nicht die Laufstrecke (race_km ist dort der Lauf).
    if (e.sport === 'triathlon') return e.distance_label;
    return e.race_km ? `${fmtNum(e.race_km)} km` : e.distance_label;
}

/** „21,1 km · Ziel 1:30:00" — die Zeile unter dem Namen. */
function foot(e) {
    if (isOpen(e)) {
        const end = new Date(e.event_date + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
        return `Block ${e.block_number ?? 1} · ${e.open_test ? `5-km-Test am ${end}` : `bis ${end}`}`;
    }
    const parts = [distance(e)];
    if (e.target_seconds) parts.push(`Ziel ${clock(e.target_seconds)}`);
    else if (e.target_yards) parts.push(`Ziel ${e.target_yards} Yards`);
    else parts.push('ohne Zielzeit');
    return parts.join(' · ');
}

/** Abstand zum Ziel: +1:05 heißt langsamer. */
function delta(e) {
    if (!e.result_seconds || !e.target_seconds) return null;
    const d = e.result_seconds - e.target_seconds;
    return (d > 0 ? '+' : d < 0 ? '−' : '±') + clock(Math.abs(d));
}

function planHref(e) {
    return e.plan_generated_at
        ? route('events.plan.show', e.id)
        : route('plan-interview.show', { event: e.id });
}

// ── Mutiges Design, Paket 6 (nur Vorschau, nur am Telefon) ─────────────────
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Runde 2: ab `lg` dieselben Bausteine, Aufmacher links, Listen rechts.
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);

// Navigation, Teil 1 (Vorschau): die Rennen sind die dritte Ansicht des
// Plan-Tabs. Oben steht derselbe Kopf wie auf Woche und Monat, das Foto
// reicht nicht mehr unter die Statusleiste, und es gibt kein Zurück.
const preview = useNewNav();
const inPlanTab = computed(() => preview.value && fresh.value);
const planEvent = computed(() => props.events.find(e => e.id === props.active_plan_event_id) ?? null);

const shortDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }).replace('.,', '');

const boldEyebrow = computed(() => {
    const e = featured.value;
    if (!e) return '';
    if (isOpen(e)) return foot(e);
    const lead = e.id === props.active_plan_event_id ? 'Dein Zielrennen' : PRIORITY_LABEL[e.priority];
    return `${lead} · ${shortDate(e.event_date)}`;
});
const boldCount = computed(() => {
    const e = featured.value;
    if (!e) return { value: '', unit: '' };
    const c = countdown(e.days_until);
    if (!c.unit) return c;
    return { value: c.value, unit: isOpen(e) ? (e.open_test ? 'Tage bis zum Test' : 'Tage im Block') : (e.days_until === 1 ? 'Tag' : 'Tage') };
});
const boldStats = computed(() => {
    const e = featured.value;
    if (!e) return [];
    return [
        e.target_seconds ? { label: 'Ziel', value: clock(e.target_seconds) } : null,
        e.predicted_seconds ? { label: 'Prognose', value: clock(e.predicted_seconds) } : null,
        e.target_pace ? { label: 'Zielpace', value: e.target_pace } : null,
    ].filter(Boolean);
});
const boldLine = computed(() => {
    const p = featured.value?.progress;
    if (!p) return '';
    return p.starts_in > 0
        ? `Plan startet in ${p.starts_in} ${p.starts_in === 1 ? 'Tag' : 'Tagen'} · ${p.weeks} Wochen`
        : `Woche ${p.week} von ${p.weeks} · ${p.phase}`;
});
/** „3:39 schneller“ als Sticker, langsamer sachlich, ohne Ziel nur die Zeit. */
function resultRight(e) {
    if (!e.result_seconds) return null;
    if (!e.target_seconds) return { text: clock(e.result_seconds), tone: 'plain' };
    const d = e.result_seconds - e.target_seconds;
    if (d === 0) return { text: 'Ziel getroffen', tone: 'faster' };
    return { text: `${clock(Math.abs(d))} ${d < 0 ? 'schneller' : 'langsamer'}`, tone: d < 0 ? 'faster' : 'slower' };
}
/** In der Vorschau steht die gelaufene Zeit vorn: „3:26:21 · Ziel 3:30:00“. */
function pastFoot(e) {
    if (!e.result_seconds) return foot(e);
    return [clock(e.result_seconds), e.target_seconds ? `Ziel ${clock(e.target_seconds)}` : distance(e)].join(' · ');
}
const daysRight = (e) => ({ text: e.days_until === 0 ? 'Heute' : e.days_until === 1 ? 'Morgen' : `${fmtNum(e.days_until, 0)} Tage`, tone: 'plain' });

// ── Details als Sheet: hier stehen Plan, Bearbeiten und Löschen ─────────────
const detail = ref(null);
const openDetail = (e) => { detail.value = e; };

const hoursOptions = Array.from({ length: 24 }, (_, i) => i);
const minutesOptions = Array.from({ length: 60 }, (_, i) => i);

// Auto-generate name when distance changes in create mode
watch(() => form.race_distance, (val) => {
    if (editingEvent.value) return;
    const found = raceDistances.find(r => r.value === val);
    if (found && found.value !== 'custom') {
        const year = new Date().getFullYear();
        form.name = `${found.label} ${year}`;
    }
}, { immediate: false });
</script>

<template>
    <Head title="Rennen" />

    <AuthenticatedLayout :immersive="bold && !inPlanTab" :wide="desk">
        <PlanTabHeader v-if="inPlanTab" :event="planEvent" active="races" class="bg-canvas" :class="desk ? 'pb-2' : 'pb-3'" />
        <!-- ══ Mutiges Design, Paket 6: nur in der Vorschau; ab `lg` zwei Spalten (Runde 2) ══ -->
        <div v-if="fresh" class="min-h-screen bg-canvas pb-8" :class="desk ? 'grid grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)] items-start gap-6 px-8 pt-8' : ''" :data-testid="desk ? 'bold-races-desk' : null">
            <RaceHero :event="featured" :class="desk ? 'overflow-hidden rounded-[36px]' : ''" :eyebrow="boldEyebrow" :count="boldCount" :stats="boldStats" :line="boldLine"
                :back-href="inPlanTab ? null : route('plan.home')" :in-tab="inPlanTab" @create="openCreate()" @open="openDetail(featured)" />

            <div class="flex flex-col gap-3" :class="desk ? '' : 'px-[18px] pt-[18px]'">
                <div v-if="status === 'event-created' || status === 'event-updated'"
                    class="rounded-[18px] bg-success-soft px-4 py-3 text-[15px] font-bold text-success-ink">
                    Rennen {{ status === 'event-created' ? 'eingetragen' : 'gespeichert' }}.
                </div>

                <div v-if="events.length === 0" class="rounded-[22px] bg-surface p-5">
                    <p class="text-[22px] font-black tracking-[-0.03em] text-ink">Noch kein Ziel</p>
                    <p class="mt-1.5 text-[15px] font-semibold text-ink-2">Trag dein nächstes Rennen ein, daraus entsteht dein Trainingsplan. Ohne Rennen trainierst du in Blöcken zu zwölf Wochen.</p>
                    <div class="mt-4 flex flex-col gap-2">
                        <AppButton block @click="openCreate()">Rennen eintragen</AppButton>
                        <AppButton variant="secondary" block @click="openCreate('open')">Ohne Rennen trainieren</AppButton>
                    </div>
                </div>

                <!-- Am Desktop bliebe die rechte Spalte sonst leer. -->
                <div v-if="desk && events.length && !later.length && !pastEvents.length" class="rounded-[22px] bg-surface p-6" data-testid="bold-races-more">
                    <p class="text-[22px] font-black tracking-[-0.03em] text-ink">Danach</p>
                    <p class="mt-1.5 text-[15px] font-semibold text-ink-2">Noch kein weiteres Rennen eingetragen. Jedes Rennen steht als fester Tag in deinem Plan.</p>
                </div>

                <template v-if="later.length">
                    <h2 class="text-[22px] font-black tracking-[-0.03em] text-ink">Danach</h2>
                    <RaceRow v-for="e in later" :key="e.id" :day="dayNum(e.event_date)" :month="monthShort(e.event_date)"
                        :name="e.name" :foot="foot(e)" :right="daysRight(e)" @click="openDetail(e)" />
                </template>

                <template v-if="pastEvents.length">
                    <h2 class="mt-1 text-[22px] font-black tracking-[-0.03em] text-ink">Gelaufen</h2>
                    <RaceRow v-for="e in pastEvents" :key="e.id" past :day="dayNum(e.event_date)" :month="monthShort(e.event_date)"
                        :name="e.name" :foot="pastFoot(e)" :right="resultRight(e)" @click="openDetail(e)" />
                </template>
            </div>
        </div>

        <div v-else class="min-h-screen bg-canvas">
            <PageHeader width="max-w-3xl" title="Rennen" :eyebrow="upcomingEvents.length ? `${upcomingEvents.length} geplant` : null">
                <template #action>
                    <button type="button" aria-label="Rennen hinzufügen"
                        class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90"
                        @click="openCreate()">
                        <svg class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
                    </button>
                </template>
            </PageHeader>

            <div class="mx-auto max-w-3xl space-y-7 px-4 pb-8 pt-3 lg:px-8">
                <div v-if="status === 'event-created' || status === 'event-updated'"
                    class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">
                    Rennen {{ status === 'event-created' ? 'eingetragen' : 'gespeichert' }}.
                </div>

                <AppCard v-if="events.length === 0">
                    <EmptyState title="Noch kein Ziel"
                        description="Trag dein nächstes Rennen ein, daraus entsteht dein Trainingsplan. Ohne Rennen trainierst du in Blöcken zu zwölf Wochen.">
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <AppButton @click="openCreate()">Rennen eintragen</AppButton>
                            <AppButton variant="secondary" @click="openCreate('open')">Ohne Rennen trainieren</AppButton>
                        </div>
                    </EmptyState>
                </AppCard>

                <!-- ══ Das nächste Rennen ══════════════════════════════════
                     Mit Foto und großem Countdown (seit 09.11.2026, Jan: „mehr
                     Emotion“). Das Ziel ist der eine Ort der App, an dem es um
                     das Gefühl geht und nicht um die Zahl von heute. -->
                <section v-if="featured" class="space-y-3">
                    <div class="relative overflow-hidden rounded-card bg-black text-white">
                        <img src="/images/moments/rennen.jpg" alt="" aria-hidden="true"
                            class="absolute inset-0 h-full w-full object-cover object-[center_30%]" />
                        <div class="absolute inset-0" aria-hidden="true"
                            style="background: linear-gradient(to bottom, rgba(0,0,0,0.35) 0%, rgba(0,0,0,0) 30%, rgba(0,0,0,0.25) 50%, rgba(0,0,0,0.88) 100%);" />

                        <div class="relative flex min-h-[440px] flex-col p-5 lg:min-h-[400px]">
                            <div class="flex items-center justify-between gap-3">
                                <span class="rounded-full bg-black/35 px-3 py-1 text-[13px] font-semibold backdrop-blur-md">{{ featuredLabel(featured) }}</span>
                                <span v-if="featured.plan_is_active" class="rounded-full bg-accent px-3 py-1 text-[13px] font-semibold text-on-accent">Plan aktiv</span>
                            </div>

                            <div class="flex-1" />

                            <p v-if="isOpen(featured)" class="text-[15px] font-semibold text-white/80">{{ foot(featured) }}</p>
                            <p v-else class="text-[15px] font-semibold text-white/80">{{ longDate(featured.event_date) }} · {{ distance(featured) }}</p>
                            <h2 class="mt-1 text-[34px] font-extrabold leading-[1.05] tracking-[-0.035em] [overflow-wrap:anywhere]">{{ featured.name }}<span class="text-accent">.</span></h2>
                            <p class="mt-4 flex items-baseline gap-2.5">
                                <span class="font-rounded text-[88px] font-extrabold leading-[0.9] tracking-[-0.05em]">{{ countdown(featured.days_until).value }}</span>
                                <span class="text-[20px] font-semibold text-white/75">{{ countdown(featured.days_until).unit ? countdown(featured.days_until).unit + (isOpen(featured) ? (featured.open_test ? ' bis zum Test' : ' im Block') : ' noch') : '' }}</span>
                            </p>

                            <div v-if="featured.progress" class="mt-5">
                                <div class="flex justify-between text-[13px] font-medium text-white/75">
                                    <span v-if="featured.progress.starts_in > 0">Plan startet in {{ featured.progress.starts_in }} {{ featured.progress.starts_in === 1 ? 'Tag' : 'Tagen' }} · {{ featured.progress.weeks }} Wochen</span>
                                    <span v-else>Woche {{ featured.progress.week }} von {{ featured.progress.weeks }} · {{ featured.progress.phase }}</span>
                                    <span class="tabular-nums">{{ featured.progress.percent }} %</span>
                                </div>
                                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/20">
                                    <div class="h-full rounded-full bg-accent transition-[width] duration-500 ease-out-strong" :style="{ width: featured.progress.percent + '%' }" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <div v-if="featured.target_seconds || featured.predicted_seconds" class="grid grid-cols-3 gap-3">
                        <div class="min-w-0 rounded-card bg-surface p-3 min-[400px]:p-4">
                            <p class="text-[13px] font-semibold text-warn">Ziel</p>
                            <p class="whitespace-nowrap font-rounded text-[18px] font-bold min-[400px]:text-[22px] tabular-nums text-ink">{{ featured.target_seconds ? clock(featured.target_seconds) : '–' }}</p>
                        </div>
                        <div class="min-w-0 rounded-card bg-surface p-3 min-[400px]:p-4">
                            <p class="text-[13px] font-semibold text-fitness">Prognose</p>
                            <p class="whitespace-nowrap font-rounded text-[18px] font-bold min-[400px]:text-[22px] tabular-nums text-ink">{{ featured.predicted_seconds ? clock(featured.predicted_seconds) : '–' }}</p>
                        </div>
                        <div class="min-w-0 rounded-card bg-surface p-3 min-[400px]:p-4">
                            <p class="text-[13px] font-semibold text-ink-3">Pace</p>
                            <p class="whitespace-nowrap font-rounded text-[18px] font-bold min-[400px]:text-[22px] tabular-nums text-ink">{{ featured.target_pace ?? '–' }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <AppButton variant="secondary" block @click="openDetail(featured)">Details</AppButton>
                        <AppButton v-if="!anotherEventHasPlan(featured)" block :href="planHref(featured)">
                            {{ featured.plan_generated_at ? 'Zum Plan' : 'Plan erstellen' }}
                        </AppButton>
                        <AppButton v-else variant="secondary" block disabled>Plan gesperrt</AppButton>
                    </div>
                </section>

                <!-- ══ Danach ═══════════════════════════════════════════════ -->
                <section v-if="later.length">
                    <h2 class="mx-1 mb-2 text-[22px] font-bold text-ink">Danach</h2>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <button v-for="e in later" :key="e.id" type="button"
                            class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                            @click="openDetail(e)">
                            <span class="w-11 shrink-0 text-center">
                                <span class="block text-[13px] font-semibold text-ink-3">{{ monthShort(e.event_date) }}</span>
                                <span class="block font-rounded text-[22px] font-extrabold leading-tight text-ink">{{ dayNum(e.event_date) }}</span>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ e.name }}</span>
                                <span class="block truncate text-[13px] text-ink-3">{{ foot(e) }}</span>
                            </span>
                            <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </button>
                    </div>
                </section>

                <!-- ══ Gelaufen ═════════════════════════════════════════════ -->
                <section v-if="pastEvents.length">
                    <h2 class="mx-1 mb-2 text-[22px] font-bold text-ink">Gelaufen</h2>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <button v-for="e in pastEvents" :key="e.id" type="button"
                            class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                            @click="openDetail(e)">
                            <span class="w-11 shrink-0 text-center">
                                <span class="block text-[13px] font-semibold text-ink-3">{{ monthShort(e.event_date) }}</span>
                                <span class="block font-rounded text-[22px] font-extrabold leading-tight text-ink">{{ dayNum(e.event_date) }}</span>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ e.name }}</span>
                                <span class="block truncate text-[13px] text-ink-3">{{ foot(e) }}</span>
                            </span>
                            <span v-if="e.result_seconds" class="shrink-0 text-right">
                                <span class="block font-rounded text-[17px] font-bold tabular-nums text-ink">{{ clock(e.result_seconds) }}</span>
                                <span v-if="delta(e)" class="block text-[13px] tabular-nums text-ink-3">{{ delta(e) }}</span>
                            </span>
                            <svg v-else class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </button>
                    </div>
                </section>
            </div>
        </div>

        <!-- ── Details ───────────────────────────────────────────────────── -->
        <AppSheet :show="!!detail" :title="detail?.name ?? ''" max-width="lg" @close="detail = null">
            <template v-if="detail">
                <p v-if="isOpen(detail)" class="text-[15px] text-ink-3">{{ foot(detail) }}. Danach beginnt der nächste Block von selbst.</p>
                <template v-else>
                    <p class="text-[15px] text-ink-3">{{ longDate(detail.event_date) }} · {{ foot(detail) }}</p>
                    <p class="mt-1 text-[15px] text-ink-3">{{ PRIORITY_LABEL[detail.priority] }} ({{ detail.priority }})</p>
                </template>
                <p v-if="takesOverOpenPlan(detail) && detail.days_until >= 0" class="mt-3 text-[15px] text-ink-2">Der Plan für dieses Rennen löst ab dem nächsten Montag deinen Plan ohne Rennen ab. Die laufende Woche bleibt, wie sie ist.</p>
                <p v-if="detail.notes" class="mt-3 whitespace-pre-line text-[15px] text-ink-2">{{ detail.notes }}</p>

                <div class="mt-5 divide-y divide-line overflow-hidden rounded-card bg-surface-2/60">
                    <ListRow v-if="detail.days_until < 0 && detail.plan_generated_at" title="Auswertung" :href="route('events.plan.show', detail.id)" />
                    <ListRow v-else-if="detail.days_until >= 0 && !anotherEventHasPlan(detail)"
                        :title="detail.plan_generated_at ? 'Zum Plan' : 'Plan erstellen'" :href="planHref(detail)" />
                    <ListRow v-else-if="detail.days_until >= 0" title="Plan gesperrt" subtitle="Ein anderes Rennen hat schon den aktiven Plan." />
                    <ListRow v-if="detail.days_until >= 0" title="Bearbeiten" chevron @click="openEdit(detail); detail = null" />
                    <ListRow title="Löschen" danger @click="confirmingDelete = detail" />
                </div>
                <p v-if="detail.plan_generated_at" class="mt-3 text-[13px] text-ink-3">Plan vom {{ detail.plan_generated_at }}</p>
            </template>
        </AppSheet>

        <!-- ── Create/Edit Sheet ─────────────────────────────────────────── -->
        <AppSheet
            :show="showModal"
            :title="isOpenForm ? (editingEvent ? 'Ziel bearbeiten' : 'Ohne Rennen trainieren') : isTriForm ? (editingEvent ? 'Triathlon bearbeiten' : 'Neuer Triathlon') : (editingEvent ? 'Rennen bearbeiten' : 'Neues Rennen')"
            max-width="lg"
            @close="closeModal"
        >
            <form id="event-form" @submit.prevent="submitForm" class="space-y-4 pt-1">
                <SegmentedControl v-if="!editingEvent" v-model="form.goal_type" :options="goalKinds" />

                <template v-if="isOpenForm">
                    <OpenGoalFields v-model="openFields" :with-start="!editingEvent" />
                    <p v-for="(msg, key) in form.errors" :key="key" class="z-error">{{ msg }}</p>
                </template>

                <template v-else-if="isTriForm">
                    <div>
                        <label class="z-label">Name</label>
                        <input v-model="form.name" type="text" required placeholder="z.B. Triathlon Hannover" class="z-input" />
                        <p v-if="form.errors.name" class="z-error">{{ form.errors.name }}</p>
                    </div>
                    <!-- Vorschau am Telefon: mutig auf Papier/Nacht, sonst das feste Dunkel aus T1. -->
                    <div v-if="bold" class="rounded-[26px] bg-canvas p-3.5 max-[359px]:p-2.5" data-bold-tri-goal>
                        <TriGoalPicker v-model="triGoal" bold :min-date="editingEvent ? '' : todayIso" />
                    </div>
                    <div v-else class="rounded-[26px] bg-[#0B0B12] p-3.5 text-white">
                        <TriGoalPicker v-model="triGoal" :min-date="editingEvent ? '' : todayIso" />
                    </div>
                    <p v-for="key in ['event_date', 'race_date', 'race_distance', 'swim_m', 'bike_km', 'run_km']" v-show="form.errors[key]" :key="key" class="z-error">{{ form.errors[key] }}</p>
                    <div>
                        <label class="z-label">Notizen <span class="font-normal text-ink-3">(optional)</span></label>
                        <textarea v-model="form.notes" rows="2" placeholder="z.B. Freiwasser, Neo erlaubt …" class="z-input resize-none" />
                    </div>
                </template>


                <template v-else>
                <!-- Priority -->
                <div>
                    <label class="z-label">Priorität</label>
                    <div class="grid grid-cols-3 gap-2">
                        <button v-for="p in ['A','B','C']" :key="p" type="button"
                            @click="form.priority = p"
                            class="rounded-field border-2 px-3 py-2.5 text-sm font-semibold transition active:scale-[0.98]"
                            :class="form.priority === p
                                ? (p === 'A' ? 'border-danger bg-danger-soft text-danger-ink' : p === 'B' ? 'border-warn bg-warn-soft text-warn-ink' : 'border-line-strong bg-surface-2 text-ink')
                                : 'border-line text-ink-3 hover:border-line-strong'"
                        >
                            <div class="text-lg font-bold">{{ p }}</div>
                            <div class="mt-0.5 text-xs">{{ p === 'A' ? 'Hauptrennen' : p === 'B' ? 'Wichtig' : 'Training' }}</div>
                        </button>
                    </div>
                    <p v-if="form.errors.priority" class="z-error">{{ form.errors.priority }}</p>
                </div>

                <!-- Name -->
                <div>
                    <label class="z-label">Name</label>
                    <input v-model="form.name" type="text" required placeholder="z.B. Halbmarathon Berlin" class="z-input" />
                    <p v-if="form.errors.name" class="z-error">{{ form.errors.name }}</p>
                </div>

                <!-- Distance + Date -->
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="z-label">Distanz</label>
                        <select v-model="form.race_distance" class="z-input">
                            <option v-for="d in raceDistances" :key="d.value" :value="d.value">{{ d.label }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="z-label">Datum</label>
                        <input v-model="form.event_date" type="date" required class="z-input" />
                        <p v-if="form.errors.event_date" class="z-error">{{ form.errors.event_date }}</p>
                    </div>
                </div>

                <!-- Custom distance km -->
                <div v-if="form.race_distance === 'custom'">
                    <label class="z-label">Distanz in km</label>
                    <input v-model="form.distance_km" type="number" step="0.1" min="0.1" placeholder="z.B. 15" class="z-input" />
                </div>

                <!-- Backyard Ultra: goal in hours/yards -->
                <div v-if="isBackyard">
                    <label class="z-label">Ziel: Anzahl Stunden (Yards)</label>
                    <div class="flex items-center gap-2">
                        <input v-model="form.target_yards" type="number" step="1" min="1" max="100" placeholder="z.B. 24" class="z-input w-32" />
                        <span class="text-sm text-ink-3">
                            Std<template v-if="backyardTargetKm"> · ≈ {{ backyardTargetKm }} km</template>
                        </span>
                    </div>
                    <p class="z-hint">1 Yard = 1 Stunde = eine 6,706-km-Runde. Jede Runde startet zur vollen Stunde.</p>
                    <p v-if="form.errors.target_yards" class="z-error">{{ form.errors.target_yards }}</p>
                </div>

                <!-- Target time (not for Backyard) -->
                <div v-if="!isBackyard">
                    <label class="z-label">Zielzeit <span class="font-normal text-ink-3">(optional)</span></label>
                    <div class="flex items-center gap-2">
                        <select v-model.number="form.target_time_hours" class="z-input w-auto px-3">
                            <option v-for="h in hoursOptions" :key="h" :value="h">{{ h }}h</option>
                        </select>
                        <select v-model.number="form.target_time_minutes" class="z-input w-auto px-3">
                            <option v-for="m in minutesOptions" :key="m" :value="m">{{ String(m).padStart(2,'0') }} min</option>
                        </select>
                    </div>
                </div>

                <!-- Notes -->
                <div>
                    <label class="z-label">Notizen <span class="font-normal text-ink-3">(optional)</span></label>
                    <textarea v-model="form.notes" rows="2" placeholder="z.B. Kurs, Hotel, Motivation..." class="z-input resize-none" />
                </div>
                </template>
            </form>

            <template #footer>
                <div class="flex gap-3">
                    <AppButton variant="secondary" block @click="closeModal">Abbrechen</AppButton>
                    <AppButton type="submit" form="event-form" block :loading="form.processing">
                        {{ editingEvent ? 'Speichern' : 'Eintragen' }}
                    </AppButton>
                </div>
            </template>
        </AppSheet>

        <!-- ── Delete confirm ────────────────────────────────────────────── -->
        <ConfirmSheet
            :show="!!confirmingDelete"
            title="Rennen löschen?"
            :message="`${confirmingDelete?.name} und der zugehörige Trainingsplan werden dauerhaft gelöscht.`"
            confirm-label="Ja, löschen"
            @confirm="deleteEvent(confirmingDelete)"
            @close="confirmingDelete = null"
        />

    </AuthenticatedLayout>
</template>
