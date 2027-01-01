<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import DaySliderRow from '@/Components/Training/DaySliderRow.vue';
import { longDayOf, useSliderWeek } from '@/Composables/useDaySliders';

/**
 * Die Verfügbarkeit einer bestimmten Woche eintragen (seit 08.12.2026).
 *
 * Zwei Stellen benutzen das Blatt: die Sonntagsfrage auf Heute („Deine
 * Woche“, eine feste Woche, `days` vom Server mitgegeben) und „Spätere
 * Wochen“ auf der Planseite (blätterbar, lädt jede Woche selbst). Gespeichert
 * wird in beiden Fällen dasselbe: Tagesausnahmen am aktiven Plan
 * (`WeekAvailability`). Steht die Woche schon im Plan, rechnet der Server
 * sie sofort neu (`replanning`); sonst schreibt sie der Sonntagslauf davor
 * (`planned_on`). Das Blatt sagt danach, welches von beiden gilt.
 */
const props = defineProps({
    show:       { type: Boolean, default: false },
    /** Montag (Y-m-d). Ohne: die nächste Woche. */
    week:       { type: String,  default: null },
    /** Vorbefüllte Tage (Sonntagsfrage), sonst lädt das Blatt sie. */
    days:       { type: Array,   default: null },
    /** Blättern zwischen den Wochen (Planseite). */
    navigable:  { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'saved']);

const DURATIONS = [30, 45, 60, 90, 120, 180];

// Regler je Tag (seit 01.01.2027, nur in der Vorschau); der alte Stand mit
// Schalter und Chips steht im anderen Zweig.
const sliders = useSliderWeek();
/** Neue Zeilen (eigene Stufen weg) nach Laden, Öffnen und Sichern. */
const generation = ref(0);
const longDate = computed(() => longDayOf(rows.value.map(d => ({ key: d.date, minutes: d.duration_min, available: d.available }))));
const dayName  = (d) => d.label;
const dayShort = (d) => String(d.label ?? '').slice(0, 2);
/** Ein Termin an einem freien Tag fällt diese Woche aus. */
const fixedNote = (d) => (d.fixed_kind && !d.available ? `${d.fixed || 'Dein Termin'} fällt diese Woche aus` : '');
function setMinutes(day, min) {
    day.duration_min = min;
    day.available = min > 0;
    saved.value = false;
}

const weekStart = ref(props.week);
const label     = ref('');
const first     = ref(null);
const last      = ref(null);
const adjusted  = ref([]);
const rows      = ref([]);
const loading   = ref(false);
const saving    = ref(false);
const error     = ref('');
const saved     = ref(false);
/** Was nach dem Speichern mit dem Plan passiert, als ein Satz. */
const savedNote = ref('');

async function load(week) {
    loading.value = true;
    error.value   = '';
    saved.value   = false;
    try {
        const { data } = await axios.get(route('week-availability.show'), { params: week ? { week } : {} });
        weekStart.value = data.week_start;
        label.value     = data.label;
        first.value     = data.first;
        last.value      = data.last;
        adjusted.value  = data.adjusted ?? [];
        rows.value      = data.days.map(d => ({ ...d }));
        generation.value++;
    } catch (e) {
        error.value = e?.response?.data?.error ?? 'Die Woche ließ sich nicht laden.';
    } finally {
        loading.value = false;
    }
}

watch(() => props.show, (open) => {
    if (!open) return;
    saved.value = false;
    error.value = '';
    if (props.days) {
        weekStart.value = props.week;
        rows.value      = props.days.map(d => ({ ...d }));
        generation.value++;
    } else {
        load(props.week);
    }
}, { immediate: true });

function shift(by) {
    const d = new Date(weekStart.value + 'T12:00:00');
    d.setDate(d.getDate() + by * 7);
    const next = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    load(next);
}

const canBack    = computed(() => first.value && weekStart.value > first.value);
const canForward = computed(() => last.value && weekStart.value < last.value);

/** Weicht die Woche (so wie sie gerade im Blatt steht) vom Raster ab? */
const differs = computed(() => rows.value.some(d =>
    d.grid && (d.available !== d.grid.available || (d.available && d.duration_min !== d.grid.duration_min))));

function durationsFor(day) {
    return DURATIONS.includes(day.duration_min) || !day.duration_min
        ? DURATIONS
        : [...DURATIONS, day.duration_min].sort((a, b) => a - b);
}

function toggle(day) {
    day.available = !day.available;
    if (!day.available) day.duration_min = 0;
    else if (!day.duration_min) day.duration_min = day.grid?.duration_min || 60;
    saved.value = false;
}

function pick(day, dur) {
    day.duration_min = dur;
    saved.value = false;
}

function resetToGrid() {
    rows.value.forEach(d => {
        if (!d.grid) return;
        d.available    = d.grid.available;
        d.duration_min = d.grid.duration_min;
    });
    saved.value = false;
}

async function save() {
    saving.value = true;
    error.value  = '';
    try {
        const { data } = await axios.post(route('week-availability.store'), {
            week: weekStart.value,
            days: rows.value.map(d => ({ date: d.date, available: d.available, duration_min: d.duration_min })),
        });
        adjusted.value = data.adjusted ?? adjusted.value;
        generation.value++;
        rows.value.forEach(d => {
            d.changed = d.grid ? (d.available !== d.grid.available || (d.available && d.duration_min !== d.grid.duration_min)) : true;
        });
        savedNote.value = data.replanning
            ? 'Gespeichert. Dein Plan wird für diese Woche angepasst, das dauert ein bis zwei Minuten.'
            : data.planned_on
                ? `Gespeichert. Zone3 plant diese Woche am ${sundayLabel(data.planned_on)} mit deinen Zeiten.`
                : 'Gespeichert.';
        emit('saved', { week: weekStart.value, adjusted: adjusted.value, replanning: !!data.replanning });
        if (props.navigable) saved.value = true;
        else emit('close');
    } catch (e) {
        error.value = e?.response?.data?.error ?? 'Speichern fehlgeschlagen.';
    } finally {
        saving.value = false;
    }
}

/** „Sonntag, 27.12.“, am Sonntag selbst „heute Abend“. */
function sundayLabel(date) {
    const d = new Date(date + 'T12:00:00');
    const now = new Date();
    if (d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate()) {
        return 'heutigen Sonntagabend';
    }
    return `Sonntag, ${pad2(d.getDate())}.${pad2(d.getMonth() + 1)}.,`;
}
const pad2 = (n) => String(n).padStart(2, '0');

const isAdjusted = computed(() => adjusted.value.includes(weekStart.value));
</script>

<template>
    <AppSheet dialog :show="show" title="Deine Woche"
        :subtitle="navigable ? 'Verfügbarkeit vorab eintragen' : 'Nur für diese eine Woche'"
        @close="emit('close')">

        <!-- Woche wählen (Planseite) -->
        <div v-if="navigable" class="mb-4 flex items-center gap-2">
            <button type="button" aria-label="Woche davor"
                class="flex h-10 w-10 items-center justify-center rounded-full bg-surface-2 text-ink-2 disabled:opacity-30 active:opacity-60"
                :disabled="!canBack || loading" @click="shift(-1)">
                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2"><path d="M12.5 15l-5-5 5-5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <div class="min-w-0 flex-1 text-center">
                <p class="font-rounded text-[17px] font-semibold text-ink">{{ label || ' ' }}</p>
                <p class="text-[12px]" :class="isAdjusted ? 'text-accent-ink' : 'text-ink-3'">
                    {{ isAdjusted ? 'Angepasst' : 'Wie im Wochenraster' }}
                </p>
            </div>
            <button type="button" aria-label="Woche danach"
                class="flex h-10 w-10 items-center justify-center rounded-full bg-surface-2 text-ink-2 disabled:opacity-30 active:opacity-60"
                :disabled="!canForward || loading" @click="shift(1)">
                <svg class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2"><path d="M7.5 5l5 5-5 5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
        </div>

        <p class="z-hint mb-4">
            <template v-if="navigable">
                Urlaub, Feiertage, eine volle Woche: trag sie hier schon vorher ein. Dein Plan
                richtet sich danach, sobald er die Woche schreibt. Für die laufende Woche sag es dem Coach.<template v-if="sliders"> Links heißt frei.</template>
            </template>
            <template v-else>
                <template v-if="sliders">Links heißt frei. </template>Änderungen gelten einmalig und überschreiben dein Wochenraster im Profil nicht.
            </template>
        </p>

        <div v-if="loading && !rows.length" class="flex justify-center py-10">
            <ZoneSpinner class="h-6 w-6 text-ink-3" />
        </div>

        <div v-else-if="sliders" class="px-1" :class="loading ? 'opacity-50' : ''" data-week-sliders>
            <DaySliderRow v-for="d in rows" :key="`${d.date}-${generation}`" :day-key="d.date"
                :name="dayName(d)" :short="dayShort(d)"
                :minutes="d.duration_min" :available="d.available"
                :long="longDate === d.date" :fixed="!!d.fixed_kind" :note="fixedNote(d)"
                @update:minutes="setMinutes(d, $event)" />
        </div>

        <div v-else class="space-y-2" :class="loading ? 'opacity-50' : ''">
            <div v-for="day in rows" :key="day.date" class="rounded-card bg-surface-2 p-3.5">
                <div class="flex items-center gap-3">
                    <button type="button"
                        class="flex h-6 w-11 shrink-0 items-center rounded-full px-0.5 transition-colors"
                        :class="day.available ? 'bg-accent' : 'bg-surface-3'"
                        :aria-pressed="day.available"
                        :aria-label="day.label"
                        @click="toggle(day)">
                        <span class="h-5 w-5 rounded-full bg-white transition-transform"
                            :class="day.available ? 'translate-x-5' : ''" />
                    </button>

                    <div class="min-w-0 flex-1">
                        <p class="text-[15px] font-medium text-ink">{{ day.label }}</p>
                        <p v-if="day.fixed" class="text-[12px] text-accent-ink">{{ day.fixed }}</p>
                    </div>

                    <span v-if="!day.available" class="text-[13px] text-ink-3">keine Zeit</span>
                </div>

                <div v-if="day.available" class="mt-2.5 flex flex-wrap gap-1.5 pl-14">
                    <button v-for="dur in durationsFor(day)" :key="dur" type="button"
                        class="rounded-full px-2.5 py-1 text-[12px] font-medium transition-colors"
                        :class="day.duration_min === dur ? 'bg-accent text-on-accent' : 'bg-surface text-ink-3 hover:text-ink-2'"
                        @click="pick(day, dur)">
                        {{ dur }} min
                    </button>
                </div>
            </div>
        </div>

        <button v-if="differs && rows.length" type="button"
            class="mt-3 text-[15px] font-medium text-accent-ink active:opacity-60"
            @click="resetToGrid">
            Zurück auf mein Wochenraster
        </button>

        <p v-if="error" class="z-error">{{ error }}</p>

        <template #footer>
            <p v-if="saved" class="mb-2 text-center text-[13px] text-ink-3" data-week-saved>{{ savedNote }} Blätter weiter oder schließ das Blatt.</p>
            <AppButton block :loading="saving" :disabled="loading || !rows.length" @click="save">
                {{ navigable ? 'Woche speichern' : 'Woche übernehmen' }}
            </AppButton>
        </template>
    </AppSheet>
</template>
