<script setup>
/**
 * Details einer Einheit ohne Plan (Mockup „Zone3 Details auf Heute“, von Jan
 * am 28.11.2026 abgenommen): ein angenommener Tagesvorschlag, ein
 * eingeplantes Builder-Workout oder was der Coach vor dem Planstart
 * einträgt. Solche Einheiten haben keine Planseite, also öffnen Heute,
 * „Als Nächstes“ und der Kalender dieses Sheet.
 *
 * Aufbau wie die Details der Planseite: Typ · Zone, Titel, drei Zahlen,
 * Zweck, Ablauf, Uhr, Aktionen. Erledigte Einheiten öffnen es nicht, die
 * führen zur Aktivität (`completedActivityHref`).
 *
 * Löschen lässt den Tag leer (Jan): ohne Plan gibt es keinen Ruhetag, den
 * `SessionScheduleService::sealVacatedDay()` legen könnte.
 */
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import GarminSendSheet from '@/Components/UI/GarminSendSheet.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import StrengthSession from '@/Components/Strength/StrengthSession.vue';
import WatchButton from '@/Components/Native/WatchButton.vue';
import { isMissed, paceValue, sessionType, stepAmount, swimSummary, withDayPart, zoneSpan, ZONE_BAR } from '@/Composables/useSessionTypes';
import { fmtNum } from '@/Composables/useFormat';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import MeetupSheet from '@/Components/Friends/MeetupSheet.vue';
import ShareSessionSheet from '@/Components/Share/ShareSessionSheet.vue';
import SaveAsWorkoutRow from '@/Components/Workouts/SaveAsWorkoutRow.vue';
import ShareIconButton from '@/Components/Share/ShareIconButton.vue';
import FuelingCard from '@/Components/Nutrition/FuelingCard.vue';

const props = defineProps({
    /** Die ID der Einheit; null = zu. */
    sessionId: { type: Number, default: null },
});
const emit = defineEmits(['close', 'changed']);

const page = usePage();
const STRENGTH = ['strength', 'core', 'mobility'];
const SKIP_REASONS = ['Keine Zeit', 'Krank', 'Verletzt', 'Erschöpft', 'Sonstiges'];

const session = ref(null);
const steps = ref(null);
const stepsNote = ref('');
const loading = ref(false);
const error = ref('');

const todayIso = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

watch(() => props.sessionId, async (id) => {
    session.value = null;
    steps.value = null;
    stepsNote.value = '';
    error.value = '';
    if (!id) return;

    loading.value = true;
    try {
        const { data } = await axios.get(route('training-sessions.show', id));
        if (props.sessionId !== id) return;
        session.value = data.session;
        steps.value = Array.isArray(data.session.steps) && data.session.steps.length ? data.session.steps : null;

        // Ohne gespeicherten Ablauf baut der Katalog ihn beim Öffnen (kein Modell).
        const s = data.session;
        if (!steps.value && ['planned', 'missed'].includes(s.status) && !['rest', 'race_prep', ...STRENGTH].includes(s.type)) {
            try {
                const res = await axios.get(route('training-sessions.steps', id));
                if (props.sessionId !== id) return;
                steps.value = res.data.steps ?? null;
                stepsNote.value = res.data.note ?? '';
                for (const key of ['description', 'distance_km', 'duration_min']) {
                    if (res.data[key] != null) session.value[key] = res.data[key];
                }
            } catch {
                // Kein Ablauf: das Sheet zeigt die Eckdaten.
            }
        }
    } catch (e) {
        error.value = e?.response?.status === 404 ? 'Diese Einheit gibt es nicht mehr.' : 'Die Einheit ließ sich nicht laden.';
    } finally {
        loading.value = false;
    }
}, { immediate: true });

const meta = computed(() => sessionType(session.value?.type));
const isStrength = computed(() => STRENGTH.includes(session.value?.type));
const isOpen = computed(() => session.value?.status === 'planned');
// Freunde, Paket B: aus einem geplanten Lauf einen gemeinsamen Lauf machen.
// Zwei Sheets übereinander gehen nicht, also weicht dieses solange.
const meetupOpen = ref(false);
/** Einheit teilen: jede außer Ruhetagen und Ausgelassenem. */
const shareOpen = ref(false);
const shareable = computed(() => !!session.value && session.value.type !== 'rest' && ['planned', 'completed', 'missed'].includes(session.value.status));
const canMeet = computed(() => !!page.props.auth?.friends && isOpen.value && !isStrength.value
    && !session.value?.sport_label && !['rest', 'race_prep', 'cross_training'].includes(session.value?.type));
// Der Tag ist ohne Training verstrichen: keine Uhr mehr, dafür „Nachholen“.
const missed = computed(() => isMissed(session.value));

const dateLine = computed(() => {
    if (!session.value) return '';
    return new Date(session.value.planned_date + 'T00:00:00')
        .toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
});
const typeLine = computed(() => {
    const s = session.value;
    if (!s) return '';
    const zone = isStrength.value ? null : zoneSpan(s, steps.value);
    return withDayPart(s.sport_label || meta.value.label, s) + (zone ? ` · Zone ${zone}` : '');
});
const statusLine = computed(() => {
    const s = session.value;
    if (!s) return null;
    if (s.status === 'skipped') return { text: s.skip_reason ? `Ausgelassen · ${s.skip_reason}` : 'Ausgelassen', tone: 'bg-surface-2 text-ink-3' };
    if (missed.value) return { text: 'Verpasst', tone: 'bg-surface-2 text-ink-3' };
    if (!isOpen.value) return null;
    const start = s.plan_starts_on
        ? new Date(s.plan_starts_on + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'numeric' })
        : null;
    return { text: start ? `Eingeplant · vor dem Planstart am ${start}` : 'Eingeplant', tone: 'bg-accent-soft text-accent-ink' };
});

/**
 * Eine Zahl wie im Mockup („5:30“): die Zielpace der Einheit, wenn sie eine
 * ist; sonst die des härtesten Abschnitts (wie auf der Planseite).
 */
const pace = computed(() => {
    const own = paceValue(session.value?.pace_target);
    if (own && !own.includes('–')) return own;
    const work = (steps.value ?? [])
        .filter((x) => x.type === 'work' && paceValue(x.pace_target))
        .sort((a, b) => (Number(b.zone) || 0) - (Number(a.zone) || 0))[0];
    return work ? paceValue(work.pace_target) : paceValue(session.value?.pace_target);
});
const showKm = computed(() => session.value?.distance_km && !['Ride', 'VirtualRide'].includes(session.value?.sport_type));
// Schwimmen (Paket 4): Meter und Tempo je 100 m stehen in den Abschnitten.
const swim = computed(() => swimSummary(steps.value));

const STEP_NAME = { warmup: 'Einlaufen', work: 'Belastung', rest: 'Pause', cooldown: 'Auslaufen' };
const SWIM_STEP_NAME = { warmup: 'Einschwimmen', cooldown: 'Ausschwimmen' };
const stepPower = (s) => s.watts
    ?? (s.power_low != null ? `${Math.round(s.power_low * 100)}–${Math.round(s.power_high * 100)} % FTP` : null);
const stepColor = (s) => (s.type === 'rest' ? 'bg-ink-3'
    : s.type === 'work' ? (ZONE_BAR[Number(s.zone)] || meta.value.dot)
    : (ZONE_BAR[Number(s.zone)] || 'bg-success'));

/** Eine Wiederholung mit ihrer Pause ist eine Zeile, wie auf der Planseite. */
const rows = computed(() => {
    const list = steps.value ?? [];
    const out = [];
    for (let i = 0; i < list.length; i++) {
        const s = list[i];
        const reps = Number(s.repetitions) > 1 ? Number(s.repetitions) : 1;
        if (s.type === 'work' && reps > 1) {
            const rest = list[i + 1]?.type === 'rest' ? list[i + 1] : null;
            out.push({ step: s, reps, rest });
            if (rest) i++;
            continue;
        }
        out.push({ step: s, reps: 1, rest: null });
    }
    return out.map(({ step, reps, rest }) => ({
        color: stepColor(step),
        name: [reps > 1 ? `${reps} ×` : null, step.label || (step.swim ? SWIM_STEP_NAME[step.type] : null) || STEP_NAME[step.type]].filter(Boolean).join(' '),
        sub: [step.swim ? (step.detail !== step.label ? step.detail : null) : (step.zone ? `Zone ${step.zone}` : null), rest ? `Pause ${stepAmount(rest)}` : null].filter(Boolean).join(' · ') || null,
        amount: step.open ? 'bis Lap-Taste' : stepAmount(step),
        pace: step.pace_100m ? `${step.pace_100m} /100 m` : (paceValue(step.pace_target) ? `${paceValue(step.pace_target)} /km` : stepPower(step)),
    }));
});

// ── Uhr: dieselbe Regel wie in den Details der Planseite ─────────────────
const garminConnected = computed(() => !!page.props.auth?.garminConnected);
const garminSync = computed(() => !!page.props.auth?.garminSync);
const corosSync = computed(() => !!page.props.auth?.corosSync);
const daysAhead = computed(() => {
    if (!session.value) return null;
    const d = new Date(session.value.planned_date + 'T00:00:00');
    const t = new Date(todayIso() + 'T00:00:00');
    return Math.round((d - t) / 86400000);
});
// GarminWorkoutSync::DAYS_AHEAD (heute + 6), CorosWorkoutSync (heute + morgen)
const onGarminSoon = computed(() => daysAhead.value !== null && daysAhead.value >= 0 && daysAhead.value <= 6);
const onCorosSoon = computed(() => daysAhead.value !== null && daysAhead.value >= 0 && daysAhead.value <= 1);
// Schwimmen geht nur als eigenes Workout (mit Abschnitten) und nur auf Garmin (Paket 4).
const isSwimSession = computed(() => session.value?.sport_type === 'Swim');
const watchable = computed(() => isOpen.value && session.value?.type !== 'rest' && session.value?.type !== 'race_prep' && !session.value?.fixed
    && (!isSwimSession.value || !!swim.value));

const garminModal = ref(false);
const garminSending = ref(false);
const garminSuccess = ref(false);
const garminError = ref('');
function openGarmin() {
    garminModal.value = true;
    garminError.value = '';
    garminSuccess.value = false;
}
async function sendToGarmin() {
    garminSending.value = true;
    garminError.value = '';
    try {
        await axios.post(route('training-sessions.send-to-garmin', session.value.id));
        garminSuccess.value = true;
        setTimeout(() => { garminModal.value = false; garminSuccess.value = false; }, 2500);
    } catch (e) {
        garminError.value = e.response?.data?.error || 'Verbindung fehlgeschlagen';
    } finally {
        garminSending.value = false;
    }
}

// ── Aktionen ─────────────────────────────────────────────────────────────
const actionError = ref('');
const busy = ref(false);

function done() {
    emit('changed');
    emit('close');
}

const moveOpen = ref(false);
const moveDate = ref('');
function openMove() {
    actionError.value = '';
    // Nachholen: der alte Tag ist vorbei, vorgeschlagen wird heute.
    moveDate.value = missed.value ? todayIso() : session.value.planned_date;
    moveOpen.value = true;
}
async function confirmMove() {
    if (!moveDate.value || moveDate.value === session.value.planned_date) {
        moveOpen.value = false;
        return;
    }
    busy.value = true;
    actionError.value = '';
    try {
        await axios.patch(route('training-sessions.move', session.value.id), { date: moveDate.value });
        moveOpen.value = false;
        done();
    } catch (e) {
        actionError.value = e?.response?.data?.error ?? 'Verschieben hat nicht geklappt.';
    } finally {
        busy.value = false;
    }
}

const skipOpen = ref(false);
const skipReason = ref('');
function openSkip() {
    actionError.value = '';
    skipReason.value = '';
    skipOpen.value = true;
}
async function confirmSkip() {
    busy.value = true;
    actionError.value = '';
    try {
        await axios.patch(route('training-sessions.skip', session.value.id), { reason: skipReason.value });
        skipOpen.value = false;
        done();
    } catch {
        actionError.value = 'Auslassen hat nicht geklappt.';
    } finally {
        busy.value = false;
    }
}

const deleteOpen = ref(false);
async function confirmDelete() {
    busy.value = true;
    actionError.value = '';
    try {
        await axios.delete(route('training-sessions.destroy', session.value.id));
        deleteOpen.value = false;
        done();
    } catch (e) {
        deleteOpen.value = false;
        actionError.value = e?.response?.data?.error ?? 'Löschen hat nicht geklappt.';
    } finally {
        busy.value = false;
    }
}

const completing = ref(false);
async function complete() {
    completing.value = true;
    try {
        await axios.patch(route('training-sessions.complete', session.value.id));
        done();
    } catch {
        actionError.value = 'Speichern hat nicht geklappt.';
    } finally {
        completing.value = false;
    }
}

// Kraft: Übungen getauscht oder geführtes Training fertig.
const strengthRef = ref(null);
const strengthSets = computed(() => (session.value?.exercises ?? []).reduce((n, e) => n + (Number(e.sets) || 0), 0));
function onStrengthUpdated(updated) {
    const wasOpen = ['planned', 'missed'].includes(session.value?.status);
    session.value = updated;
    if (wasOpen && updated.status === 'completed') emit('changed');
}
</script>

<template>
    <AppSheet :show="!!sessionId && !meetupOpen && !shareOpen" tall max-width="4xl" @close="emit('close')">
        <template #actions>
            <ShareIconButton v-if="shareable" @click="shareOpen = true" />
        </template>
        <template #header>
            <div v-if="session">
                <p class="text-[13px] text-ink-3">{{ dateLine }}</p>
                <p class="mt-1 flex items-center gap-1.5 text-[15px] font-semibold" :class="meta.text">
                    <span class="h-2 w-2 rounded-full" :class="meta.dot" />
                    {{ typeLine }}
                </p>
                <h2 class="mt-1 text-[28px] font-extrabold leading-[34px] tracking-[-0.03em] text-ink">{{ session.title }}</h2>
                <span v-if="statusLine" class="mt-2 inline-flex rounded-full px-2.5 py-1 text-[13px] font-semibold" :class="statusLine.tone">
                    {{ statusLine.text }}
                </span>
            </div>
        </template>

        <div v-if="loading && !session" class="flex items-center gap-2 py-6 text-[15px] text-ink-3">
            <ZoneSpinner class="h-4 w-4 text-accent" />
            Einheit wird geladen…
        </div>
        <p v-else-if="error" class="py-6 text-[15px] text-danger">{{ error }}</p>

        <div v-else-if="session" class="space-y-6">
            <div v-if="isStrength && session.exercises?.length" class="grid grid-cols-3 gap-3 sm:max-w-lg">
                <div v-if="session.duration_min" class="min-w-0">
                    <p class="text-[13px] text-ink-3">Dauer</p>
                    <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ session.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div class="min-w-0">
                    <p class="text-[13px] text-ink-3">Übungen</p>
                    <p class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ session.exercises.length }}</p>
                </div>
                <div class="min-w-0">
                    <p class="text-[13px] text-ink-3">Sätze</p>
                    <p class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ strengthSets }}</p>
                </div>
            </div>
            <div v-else-if="swim" class="flex flex-wrap gap-x-7 gap-y-2">
                <div>
                    <p class="text-[13px] text-ink-3">Strecke</p>
                    <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ fmtNum(swim.meters, 0) }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">m</span></p>
                </div>
                <div v-if="session.duration_min">
                    <p class="text-[13px] text-ink-3">Dauer</p>
                    <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">~{{ session.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div v-if="swim.pace">
                    <p class="text-[13px] text-ink-3">Tempo</p>
                    <p class="whitespace-nowrap"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ swim.pace }}</span><span class="ml-1 text-[13px] font-semibold text-ink-3">/100 m</span></p>
                </div>
            </div>
            <div v-else-if="session.type !== 'rest'" class="grid grid-cols-[1fr_1fr_1.5fr] gap-3 sm:max-w-lg">
                <div v-if="showKm" class="min-w-0">
                    <p class="text-[13px] text-ink-3">Distanz</p>
                    <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ fmtNum(session.distance_km) }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">km</span></p>
                </div>
                <div v-if="session.duration_min" class="min-w-0">
                    <p class="text-[13px] text-ink-3">Dauer</p>
                    <p class="truncate"><span class="font-rounded text-[30px] font-bold leading-9 tracking-tight tabular-nums text-ink">{{ session.duration_min }}</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                </div>
                <div v-if="pace && !isStrength" class="min-w-0">
                    <p class="text-[13px] text-ink-3">Pace</p>
                    <p class="whitespace-nowrap"><span class="font-rounded font-bold tracking-tight tabular-nums text-ink"
                        :class="pace.length > 5 ? 'text-[20px] leading-9' : 'text-[30px] leading-9'">{{ pace }}</span><span class="ml-1 text-[13px] font-semibold text-ink-3">/km</span></p>
                </div>
            </div>

            <FuelingCard v-if="isOpen && !isStrength && session.type !== 'race_prep' && session.type !== 'rest'" :session-id="session.id" />

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-8">
                <p v-if="session.description" class="text-[17px] leading-[25px] text-ink-2"
                    :class="{ 'lg:col-span-2': isStrength || !rows.length }">
                    {{ session.description }}
                </p>

                <section v-if="isStrength && session.exercises?.length" class="lg:col-span-2">
                    <h3 class="mb-3 text-[22px] font-bold tracking-tight text-ink">Übungen</h3>
                    <StrengthSession ref="strengthRef" :session="session" @updated="onStrengthUpdated" />
                </section>

                <section v-if="!isStrength && (rows.length || stepsNote)" :class="{ 'lg:col-span-2': !session.description }">
                    <h3 class="mb-3 text-[22px] font-bold tracking-tight text-ink">Ablauf</h3>
                    <p v-if="stepsNote" class="text-[15px] text-ink-3">{{ stepsNote }}</p>
                    <template v-else>
                        <StepProfile :steps="steps" :height="34" class="mb-3" />
                        <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                            <div v-for="(r, i) in rows" :key="i" class="flex items-center gap-3 px-4 py-3">
                                <span class="w-1 self-stretch rounded-full" :class="r.color" aria-hidden="true" />
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[17px] font-semibold text-ink">{{ r.name }}</p>
                                    <p v-if="r.sub" class="text-[13px] text-ink-3">{{ r.sub }}</p>
                                </div>
                                <div class="shrink-0 text-right">
                                    <p class="text-[17px] font-semibold tabular-nums text-ink">{{ r.amount }}</p>
                                    <p v-if="r.pace" class="text-[13px] tabular-nums text-ink-3">{{ r.pace }}</p>
                                </div>
                            </div>
                        </div>
                    </template>
                </section>
            </div>

            <div v-if="isOpen">
                <div v-if="isStrength" class="space-y-2">
                    <template v-if="session.exercises?.length">
                        <div v-if="garminSync && onGarminSoon" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                            <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                        </div>
                        <AppButton v-else-if="garminConnected" variant="secondary" block @click="openGarmin">Zu Garmin senden</AppButton>
                    </template>
                    <AppButton v-if="session.can_train" block @click="strengthRef?.start()">Training starten</AppButton>
                    <AppButton block :variant="session.can_train ? 'secondary' : 'primary'" :loading="completing" @click="complete">Als erledigt markieren</AppButton>
                </div>

                <div v-else-if="session.zwo_url" class="space-y-2">
                    <p v-if="page.props.auth.zwiftSync" class="text-center text-[13px] leading-snug text-ink-3">
                        Kommt über intervals.icu von selbst in Zwift, ROUVY oder MyWhoosh, sieben Tage vorher.
                    </p>
                    <AppButton :href="session.zwo_url" external download block :variant="page.props.auth.zwiftSync ? 'secondary' : 'primary'">
                        Für Zwift herunterladen
                    </AppButton>
                </div>

                <div v-else-if="watchable" class="space-y-2">
                    <div v-if="garminSync && onGarminSoon" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                    </div>
                    <div v-else-if="corosSync && onCorosSoon && !isSwimSession" class="flex items-center gap-2.5 rounded-card bg-surface-2 px-4 py-3">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        <p class="text-[15px] text-ink-2">Steht automatisch auf deiner COROS-Uhr.</p>
                    </div>
                    <template v-else>
                        <WatchButton v-if="session.watch_url" :key="session.id" :session-id="session.id"
                            :href="session.watch_url" block v-slot="{ done: sent, note }">
                            {{ sent ? 'Auf der Apple Watch ✓' : (note || 'Auf die Apple Watch') }}
                        </WatchButton>
                        <AppButton v-if="garminConnected" :variant="session.watch_url ? 'secondary' : 'primary'" block @click="openGarmin">
                            Zu Garmin senden
                        </AppButton>
                    </template>
                </div>

            </div>

            <!-- Verpasst: zählt weiter zum Wochenziel, lässt sich nachholen (Jan, 04.12.2026). -->
            <div v-if="missed" class="space-y-3">
                <p class="text-[15px] leading-[22px] text-ink-3">
                    Der Tag ist ohne dieses Training vergangen. Die Einheit zählt weiter zu deinem Wochenziel<template v-if="session.can_move">, und du kannst sie nachholen</template>.
                </p>
                <AppButton v-if="isStrength" block variant="secondary" :loading="completing" @click="complete">Als erledigt markieren</AppButton>
                <div class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                    <button v-if="session.can_move" type="button" class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                        @click="openMove">
                        Nachholen
                        <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                    </button>
                    <button type="button" class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                        @click="openSkip">
                        Bewusst ausgelassen
                        <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                    </button>
                </div>
            </div>

            <p v-if="actionError" class="text-[15px] text-danger">{{ actionError }}</p>

            <div v-if="isOpen && session.can_change" class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                <button type="button" class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                    @click="openMove">
                    Auf einen anderen Tag legen
                    <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                </button>
                <button v-if="canMeet" type="button" class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                    @click="meetupOpen = true">
                    Zusammen laufen
                    <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                </button>
                <button type="button" class="flex min-h-[52px] w-full items-center justify-between px-4 text-left text-[17px] text-ink transition-colors active:bg-surface-3"
                    @click="openSkip">
                    {{ daysAhead === 0 ? 'Kein Training heute' : 'Kein Training' }}
                    <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                </button>
                <SaveAsWorkoutRow v-if="!isStrength && session.type !== 'race_prep' && !session.sport_label" :session-id="session.id" :steps="steps" />
                <button type="button" class="flex min-h-[52px] w-full items-center px-4 text-left text-[17px] text-danger transition-colors active:bg-surface-3"
                    @click="deleteOpen = true">
                    Aus dem Kalender löschen
                </button>
            </div>
        </div>

    </AppSheet>

    <AppSheet dialog :show="moveOpen" :title="missed ? 'Nachholen' : 'Anderer Tag'" :subtitle="session?.title" @close="moveOpen = false">
        <label for="session-move-date" class="z-label">Neuer Tag</label>
        <input id="session-move-date" v-model="moveDate" type="date" :min="todayIso()" class="z-input" />
        <p v-if="actionError" class="mt-2 text-[13px] text-danger">{{ actionError }}</p>
        <template #footer>
            <AppButton block :loading="busy" :disabled="!moveDate" @click="confirmMove">{{ missed ? 'Auf diesen Tag legen' : 'Verschieben' }}</AppButton>
        </template>
    </AppSheet>

    <AppSheet dialog :show="skipOpen" :title="missed ? 'Bewusst ausgelassen' : 'Kein Training'" :subtitle="session?.title" @close="skipOpen = false">
        <p class="z-label">Grund (optional)</p>
        <div class="flex flex-wrap gap-2">
            <button v-for="r in SKIP_REASONS" :key="r" type="button" @click="skipReason = skipReason === r ? '' : r"
                class="rounded-full px-3.5 py-2 text-[13px] font-medium transition-colors active:scale-95"
                :class="skipReason === r ? 'bg-accent text-white' : 'bg-surface-2 text-ink-2'">
                {{ r }}
            </button>
        </div>
        <template #footer>
            <AppButton block :loading="busy" @click="confirmSkip">{{ missed ? 'Als ausgelassen eintragen' : 'Einheit auslassen' }}</AppButton>
        </template>
    </AppSheet>

    <MeetupSheet :show="meetupOpen" :session-id="session?.id ?? null" @close="meetupOpen = false" />
    <ShareSessionSheet :show="shareOpen" :session-id="session?.id ?? null" @close="shareOpen = false" @meetup="shareOpen = false; meetupOpen = true" />

    <ConfirmSheet :show="deleteOpen" :title="`„${session?.title ?? 'Einheit'}“ löschen?`"
        message="Der Tag bleibt danach leer." confirm-label="Löschen" :loading="busy"
        @confirm="confirmDelete" @close="deleteOpen = false" />

    <GarminSendSheet :show="garminModal" :connected="garminConnected" :sending="garminSending"
        :error="garminError" :success="garminSuccess" @send="sendToGarmin" @close="garminModal = false" />
</template>
