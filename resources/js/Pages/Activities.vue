<script setup>
import { ref, computed, nextTick } from 'vue';
import { router, Link, Head, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { activityType, activityTone, ACTIVITY_FILTERS, GROUPS } from '@/Composables/useActivityTypes';
import { useBold } from '@/Composables/useBold';
import { useNewNav } from '@/Composables/useNewNav';
import ActivitiesTabHeader from '@/Components/Activities/ActivitiesTabHeader.vue';
import { fmtNum, clock, speedOf, distanceOf } from '@/Composables/useFormat';
import PageHeader from '@/Components/UI/PageHeader.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import AppCard from '@/Components/UI/AppCard.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';

/**
 * Aktivitäten als gruppierte Liste, Woche für Woche (Redesign 28.10.2026).
 *
 * Vorher: eine Filterkarte mit Suchfeld und zwei Auswahllisten über einem
 * Raster aus Karten, jede mit Pille, Ort, vier Zahlen und einem roten
 * Herz. Jetzt wie in Health: Sportart als Segment, darunter die Wochen mit
 * ihrer Summe, je Aktivität links Name und Tag, rechts die eine Zahl groß
 * und das Tempo darunter. Puls und Höhenmeter stehen in der Aktivität.
 *
 * Seit 04.12.2026 (Design-Prüfung, Mockup „Aktivitäten“): Vorgabe ist der
 * Reiter „Training“. Gehen und kurze Fahrten (`everyday` an der Zeile, die
 * Regel steht in `Activity::isEveryday()`) stehen je Woche gesammelt in
 * einer grauen Zeile, ein Tipp klappt sie auf. Die Wochensumme trennt nach
 * Sport, und der Name kommt ohne Garmins Ort davor (`display_name`).
 */
const props = defineProps({
    activities: { type: Array, default: () => [] },
    weekTotals: { type: Object, default: () => ({}) },
    pagination: { type: Object, default: () => ({ current_page: 1, last_page: 1, total: 0 }) },
    filters:    { type: Object, default: () => ({}) },
});

const sport = ref(props.filters?.sport ?? 'training');
const search = ref(props.filters?.search ?? '');
const searchOpen = ref(!!search.value);
const searchInput = ref(null);

/** Ein neuer Filter fängt von vorn an — die angehängten Seiten gehören zum alten. */
function reload() {
    router.get(route('activities.index'), {
        sport: sport.value !== 'training' ? sport.value : undefined,
        search: search.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true, reset: ['activities', 'weekTotals'] });
}

function setSport(value) {
    sport.value = value;
    open.value = new Set();
    reload();
}

async function toggleSearch() {
    searchOpen.value = !searchOpen.value;
    if (searchOpen.value) {
        await nextTick();
        searchInput.value?.focus();
    } else if (search.value) {
        search.value = '';
        reload();
    }
}

/**
 * FIT-Datei hochladen (08.11.2026): für alles, was keine Quelle liefert —
 * etwa eine Zwift-Fahrt ohne Strava. Der Server leitet in die Aktivität
 * weiter; ein Fehler steht unter der Überschrift.
 */
const fileInput = ref(null);
const uploading = ref(false);
const uploadError = computed(() => usePage().props.errors?.file ?? null);

function pickFile() {
    fileInput.value?.click();
}

function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;

    uploading.value = true;
    router.post(route('activities.upload'), { file }, {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => { uploading.value = false; },
    });
}

const loadingMore = ref(false);
const hasMore = computed(() => props.pagination.current_page < props.pagination.last_page);

function loadMore() {
    loadingMore.value = true;
    router.reload({
        data: { page: props.pagination.current_page + 1 },
        only: ['activities', 'weekTotals', 'pagination'],
        preserveScroll: true,
        preserveUrl: true,
        onFinish: () => { loadingMore.value = false; },
    });
}

/* ── Wochen ─────────────────────────────────────────────────────────── */

const pad = (n) => String(n).padStart(2, '0');

function mondayKey(date) {
    const d = new Date(date);
    d.setHours(0, 0, 0, 0);
    d.setDate(d.getDate() - ((d.getDay() + 6) % 7));
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

const thisMonday = mondayKey(new Date());
const lastMonday = (() => {
    const d = new Date(thisMonday + 'T00:00:00');
    d.setDate(d.getDate() - 7);
    return mondayKey(d);
})();

function weekTitle(key) {
    if (key === thisMonday) return 'Diese Woche';
    if (key === lastMonday) return 'Letzte Woche';

    const from = new Date(key + 'T00:00:00');
    const to = new Date(from);
    to.setDate(to.getDate() + 6);
    const sameYear = from.getFullYear() === new Date().getFullYear();
    const fmt = (d, withMonth) => d.toLocaleDateString('de-DE', withMonth
        ? { day: 'numeric', month: 'short', ...(sameYear ? {} : { year: 'numeric' }) }
        : { day: 'numeric' });

    return from.getMonth() === to.getMonth()
        ? `${fmt(from, false)}.–${fmt(to, true)}`
        : `${fmt(from, true)} – ${fmt(to, true)}`;
}

/** Strecke einer Gruppe: Schwimmen in Metern, sonst Kilometer. */
const groupDistance = (group, m) => distanceOf({ type: group === 'swim' ? 'Swim' : 'Run', distance: m });

/** Reihenfolge der Sportarten in der Wochensumme. */
const SUM_ORDER = ['run', 'ride', 'swim', 'strength', 'walk', 'other'];

/**
 * Die Summe rechts neben der Woche, in Teilen (umgebrochen wird nur
 * zwischen zwei Teilen, nie vor der Einheit). Unter einer Sportart wie bisher „3
 * Einheiten · 31 km“. Sonst nach Sport getrennt: „Laufen 11,6 km ·
 * Schwimmen 3.000 m“ — Lauf-, Rad- und Gehkilometer in einer Zahl sagten
 * nichts. Ohne Strecke (Kraft) steht die Anzahl.
 */
function weekSum(key) {
    const t = props.weekTotals?.[key];
    if (!t) return [];

    if (GROUPS[sport.value]) {
        const n = `${t.count} ${t.count === 1 ? 'Einheit' : 'Einheiten'}`;
        const d = groupDistance(sport.value, t.sports?.[sport.value]?.m ?? t.km * 1000);

        return d ? [n, `${d.value} ${d.unit}`] : [n];
    }

    return SUM_ORDER
        .filter((group) => t.sports?.[group])
        .map((group) => {
            const d = groupDistance(group, t.sports[group].m);
            return d ? `${GROUPS[group]} ${d.value} ${d.unit}` : `${GROUPS[group]} ${t.sports[group].count}×`;
        });
}

const weeks = computed(() => {
    const out = [];
    for (const a of props.activities) {
        const key = mondayKey(a.start_date);
        let week = out[out.length - 1];
        if (!week || week.key !== key) {
            week = { key, rows: [], everyday: [] };
            out.push(week);
        }
        (a.everyday ? week.everyday : week.rows).push(a);
    }
    return out;
});

/* ── Gehen und kurze Fahrten ────────────────────────────────────────── */

/** Welche Wochen aufgeklappt sind. */
const open = ref(new Set());

/**
 * Die Sammelzeile einer Woche: Anzahl und Strecke kommen vom Server (über
 * die ganze Woche), die Zeilen darunter sind die geladenen.
 */
function everydayOf(week) {
    const t = props.weekTotals?.[week.key]?.everyday;
    if (!t && week.everyday.length === 0) return null;

    const walks = t?.walks ?? week.everyday.filter((a) => activityType(a.type).group !== 'ride').length;
    const rides = t?.rides ?? week.everyday.length - walks;
    const count = t?.count ?? week.everyday.length;
    const d = groupDistance('walk', t?.m ?? week.everyday.reduce((sum, a) => sum + (a.distance || 0), 0));

    const label = walks && rides
        ? 'Gehen und kurze Fahrten'
        : rides ? (rides === 1 ? 'Kurze Fahrt' : 'Kurze Fahrten') : 'Gehen';

    const n = `${count} ${count === 1 ? 'Aktivität' : 'Aktivitäten'}`;

    return { label, detail: d ? `${n} · ${d.value} ${d.unit}` : n };
}

/**
 * Aufklappen. Läuft die Woche über das Ende der geladenen Seite, fehlen
 * Zeilen — dann holt der Tipp die nächste Seite gleich mit.
 */
function toggle(week) {
    const next = new Set(open.value);
    if (next.has(week.key)) {
        next.delete(week.key);
    } else {
        next.add(week.key);
        const count = props.weekTotals?.[week.key]?.everyday?.count ?? 0;
        if (week.everyday.length < count && hasMore.value && !loadingMore.value) loadMore();
    }
    open.value = next;
}

/* ── Zeile ──────────────────────────────────────────────────────────── */

function when(a) {
    const d = new Date(a.start_date);

    return {
        day: d.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'short' }),
        // Unter 360 px passt der ausgeschriebene Wochentag nicht neben die Zahlen.
        short: d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }),
        time: d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }),
    };
}

/** Rechts groß: die Strecke, ohne Strecke die Zeit. */
function primary(a) {
    const d = distanceOf(a);
    return d ? `${d.value} ${d.unit}` : clock(a.moving_time);
}

/** Darunter: das Tempo, sonst die Zeit. */
function secondary(a) {
    if (!distanceOf(a)) return null;
    const s = speedOf(a);
    return s ? `${s.value} ${s.unit}` : clock(a.moving_time);
}

/** Icon-Grund je Sportart — Laufen in Akzent, Rad wie die Radeinheiten im Plan. */
const ICON_BG = {
    run: 'bg-accent', ride: 'bg-info', swim: 'bg-success', walk: 'bg-warn', strength: 'bg-warn', other: 'bg-ink-3',
};
// Mutiges Design (nur in der Vorschau): die Farbe der Sportart mit dunklem
// Zeichen, wie überall sonst; ohne Vorschau der alte Stand.
const newLook = useBold();
const iconBg = (a) => {
    if (!newLook.value) return `${ICON_BG[activityType(a.type).group] ?? 'bg-ink-3'} text-white`;
    const tone = activityTone(a.type);
    return `${tone.dot} ${tone.on}`;
};

const subtitle = computed(() => {
    const n = props.pagination.total ?? 0;
    return `${fmtNum(n, 0)} ${n === 1 ? 'Einheit' : 'Einheiten'}`;
});

// Navigation, Teil 1 (Vorschau): „Liste | Statistik“ unter dem Titel.
const preview = useNewNav();

const filtered = computed(() => sport.value !== 'training' || !!search.value);
</script>

<template>
    <Head title="Aktivitäten" />

    <AuthenticatedLayout :wide="preview">
        <div class="min-h-screen bg-canvas">
            <!-- Navigation, Teil 1 (Vorschau): derselbe Kopf wie die Statistik. -->
            <ActivitiesTabHeader v-if="preview" active="list" :eyebrow="subtitle">
                <template #action>
                    <div class="-mr-2 flex items-center">
                        <input ref="fileInput" type="file" accept=".fit" class="hidden" @change="upload" />
                        <button v-if="!searchOpen" type="button" aria-label="FIT-Datei hochladen" :disabled="uploading"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90 disabled:opacity-40"
                            @click="pickFile">
                            <svg v-if="!uploading" class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V4m0 0-4 4m4-4 4 4" /><path d="M5 15v3a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-3" /></svg>
                            <ZoneSpinner v-else class="h-5 w-5" />
                        </button>
                        <button type="button" :aria-label="searchOpen ? 'Suche schließen' : 'Suchen'"
                            class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90"
                            @click="toggleSearch">
                            <svg v-if="!searchOpen" class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></svg>
                            <span v-else class="text-[17px]">Fertig</span>
                        </button>
                    </div>
                </template>
            </ActivitiesTabHeader>
            <PageHeader v-else width="max-w-3xl" title="Aktivitäten" :eyebrow="subtitle">
                <template #action>
                    <div class="flex items-center">
                        <input ref="fileInput" type="file" accept=".fit" class="hidden" @change="upload" />
                        <button v-if="!searchOpen" type="button" aria-label="FIT-Datei hochladen" :disabled="uploading"
                            class="inline-flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90 disabled:opacity-40"
                            @click="pickFile">
                            <svg v-if="!uploading" class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V4m0 0-4 4m4-4 4 4" /><path d="M5 15v3a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-3" /></svg>
                            <ZoneSpinner v-else class="h-5 w-5" />
                        </button>
                        <button type="button" :aria-label="searchOpen ? 'Suche schließen' : 'Suchen'"
                            class="flex h-11 w-11 items-center justify-center rounded-full text-accent transition-transform active:scale-90"
                            @click="toggleSearch">
                            <svg v-if="!searchOpen" class="h-[22px] w-[22px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></svg>
                            <span v-else class="text-[17px]">Fertig</span>
                        </button>
                    </div>
                </template>
            </PageHeader>

            <!-- Mit Vorschau am Desktop links unter dem Kopf, der wie in der Statistik über die volle Breite steht. -->
            <div class="mx-auto max-w-3xl space-y-6 px-4 pb-8 pt-3 lg:px-8" :class="preview ? 'lg:mx-0' : ''">
                <p v-if="uploadError" role="alert" class="rounded-field bg-danger-soft px-3 py-2 text-[15px] text-danger-ink">{{ uploadError }}</p>
                <div v-if="searchOpen" class="relative">
                    <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="m20 20-4-4" /></svg>
                    <label for="activity-search" class="sr-only">Aktivität suchen</label>
                    <input id="activity-search" ref="searchInput" v-model="search" type="search" enterkeyhint="search"
                        placeholder="Suchen"
                        class="h-10 w-full rounded-[10px] border-0 bg-surface-2 pl-9 pr-3 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                        @keyup.enter="reload" />
                </div>

                <SegmentedControl :model-value="sport" :options="ACTIVITY_FILTERS" @update:model-value="setSport" />

                <AppCard v-if="activities.length === 0">
                    <EmptyState
                        title="Keine Aktivitäten"
                        :description="filtered
                            ? 'Mit diesem Filter gibt es nichts.'
                            : $page.props.auth.garminLinked
                                ? 'Dein nächster Lauf erscheint hier, sobald die Uhr synchronisiert.'
                                : 'Verbinde deine Uhr, dann erscheinen deine Einheiten hier.'"
                    >
                        <AppButton v-if="filtered" variant="secondary" @click="search = ''; searchOpen = false; setSport('all')">Alle zeigen</AppButton>
                        <AppButton v-else-if="!$page.props.auth.garminLinked" :href="route('profile.edit', { section: 'connections' })">Uhr verbinden</AppButton>
                    </EmptyState>
                </AppCard>

                <section v-for="week in weeks" :key="week.key">
                    <div class="mx-1 mb-2 flex items-baseline justify-between gap-3">
                        <h2 class="shrink-0 text-[17px] font-bold text-ink">{{ weekTitle(week.key) }}</h2>
                        <span class="text-right text-[13px] tabular-nums text-ink-3">
                            <template v-for="(part, i) in weekSum(week.key)" :key="part"><span class="whitespace-nowrap">{{ part }}{{ i < weekSum(week.key).length - 1 ? ' ·' : '' }}</span>{{ ' ' }}</template>
                        </span>
                    </div>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <Link v-for="a in week.rows" :key="a.id" :href="route('activities.show', a.id)"
                            class="flex min-w-0 items-center gap-3 px-4 py-3 transition-colors duration-150 active:bg-surface-2">
                            <span data-testid="activity-icon" class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px]" :class="iconBg(a)">
                                <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true" v-html="activityType(a.type).icon" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ a.display_name }}</span>
                                <span class="block text-[13px] text-ink-3"><span class="whitespace-nowrap max-[359px]:hidden">{{ when(a).day }} ·</span><span class="whitespace-nowrap min-[360px]:hidden">{{ when(a).short }} ·</span>{{ ' ' }}<span class="whitespace-nowrap">{{ when(a).time }}</span></span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="block font-rounded text-[17px] font-bold tabular-nums text-ink">{{ primary(a) }}</span>
                                <span v-if="secondary(a)" class="block text-[13px] tabular-nums text-ink-3">{{ secondary(a) }}</span>
                            </span>
                        </Link>

                        <!-- Gehen und kurze Fahrten: eine graue Zeile, ein Tipp klappt auf. -->
                        <template v-if="everydayOf(week)">
                            <button type="button" :aria-expanded="open.has(week.key)" :aria-controls="`everyday-${week.key}`"
                                class="flex w-full min-w-0 items-center gap-3 px-4 py-3 text-left transition-colors duration-150 active:bg-surface-2"
                                @click="toggle(week)">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-surface-2 text-ink-3">
                                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" aria-hidden="true" v-html="activityType('Walk').icon" />
                                </span>
                                <span class="min-w-0 flex-1 text-ink-3">
                                    <span class="block truncate text-[15px]">{{ everydayOf(week).label }}</span>
                                    <span class="block truncate text-[13px] tabular-nums">{{ everydayOf(week).detail }}</span>
                                </span>
                                <svg class="h-4 w-4 shrink-0 text-ink-3 transition-transform duration-200 ease-in-out-strong" :class="open.has(week.key) ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6" /></svg>
                            </button>
                            <div v-if="open.has(week.key)" :id="`everyday-${week.key}`" class="divide-y divide-line">
                                <Link v-for="a in week.everyday" :key="a.id" :href="route('activities.show', a.id)"
                                    class="flex min-w-0 items-center gap-3 py-2.5 pl-[58px] pr-4 transition-colors duration-150 active:bg-surface-2">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-[15px] text-ink-2">{{ a.display_name }}</span>
                                        <span class="block text-[13px] text-ink-3"><span class="whitespace-nowrap max-[359px]:hidden">{{ when(a).day }} ·</span><span class="whitespace-nowrap min-[360px]:hidden">{{ when(a).short }} ·</span>{{ ' ' }}<span class="whitespace-nowrap">{{ when(a).time }}</span></span>
                                    </span>
                                    <span class="shrink-0 text-right">
                                        <span class="block font-rounded text-[15px] font-semibold tabular-nums text-ink-2">{{ primary(a) }}</span>
                                        <span v-if="secondary(a)" class="block text-[13px] tabular-nums text-ink-3">{{ secondary(a) }}</span>
                                    </span>
                                </Link>
                            </div>
                        </template>
                    </div>
                </section>

                <div v-if="hasMore" class="flex justify-center">
                    <AppButton variant="plain" :loading="loadingMore" @click="loadMore">Ältere laden</AppButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
