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
import { useOffline } from '@/Composables/useOffline';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import GarminSendSheet from '@/Components/UI/GarminSendSheet.vue';
import SessionHero from '@/Components/Session/SessionHero.vue';
import SessionSteps from '@/Components/Session/SessionSteps.vue';
import ActionTiles from '@/Components/Session/ActionTiles.vue';
import StrengthSession from '@/Components/Strength/StrengthSession.vue';
import WatchButton from '@/Components/Native/WatchButton.vue';
import { isMissed, swimSummary } from '@/Composables/useSessionTypes';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import MeetupSheet from '@/Components/Friends/MeetupSheet.vue';
import ShareSessionSheet from '@/Components/Share/ShareSessionSheet.vue';
import SaveAsWorkoutRow from '@/Components/Workouts/SaveAsWorkoutRow.vue';
import ShareIconButton from '@/Components/Share/ShareIconButton.vue';
import FuelingCard from '@/Components/Nutrition/FuelingCard.vue';
import WhyToday from '@/Components/Session/WhyToday.vue';
import { useMoveSession } from '@/Composables/useRunClash';

const props = defineProps({
    /** Die ID der Einheit; null = zu. */
    sessionId: { type: Number, default: null },
});
const emit = defineEmits(['close', 'changed']);

const page = usePage();
const moveSession = useMoveSession();
const STRENGTH = ['strength', 'core', 'mobility'];
const SKIP_REASONS = ['Keine Zeit', 'Krank', 'Verletzt', 'Erschöpft', 'Sonstiges'];
// Ein Rennen lässt der Server nur wegen Krankheit oder Verletzung aus (31.12.2026).
const RACE_SKIP_REASONS = ['Krank', 'Verletzt'];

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

// Schwimmen (Paket 4): Meter und Tempo je 100 m stehen in den Abschnitten.
const swim = computed(() => swimSummary(steps.value));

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
// Rad und Koppel gehen nur auf die Garmin-Uhr, und nur im Triathlonplan (T2).
const isBikeSession = computed(() => ['Ride', 'VirtualRide', 'EBikeRide', 'Brick'].includes(session.value?.sport_type));
const watchable = computed(() => isOpen.value && session.value?.type !== 'rest' && session.value?.type !== 'race_prep' && !session.value?.fixed
    && (!isSwimSession.value || !!swim.value) && (!isBikeSession.value || !!session.value?.garmin_bike));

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
        if (!(await moveSession(session.value, moveDate.value))) return;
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
const skipIsRace = computed(() => session.value?.type === 'race_prep');
const skipReasons = computed(() => skipIsRace.value ? RACE_SKIP_REASONS : SKIP_REASONS);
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
    } catch (e) {
        actionError.value = e?.response?.data?.error ?? 'Auslassen hat nicht geklappt.';
        skipOpen.value = false;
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

/** Mockup: die drei häufigsten Aktionen als Kacheln. */
const tiles = computed(() => [
    { key: 'move', label: 'Anderer Tag', icon: 'calendar' },
    canMeet.value ? { key: 'meet', label: 'Zusammen laufen', icon: 'people' } : null,
    shareable.value ? { key: 'share', label: 'Teilen', icon: 'share' } : null,
].filter(Boolean));
function pickTile(key) {
    if (key === 'move') openMove();
    else if (key === 'meet') meetupOpen.value = true;
    else if (key === 'share') shareOpen.value = true;
}

const completing = ref(false);
const offline = useOffline();
// Ohne Netz abhaken (28.12.2026): Kraft lässt sich später als eigene Einheit behalten.
function completeJob(s) {
    const strength = ['strength', 'core', 'mobility'].includes(s.type) && (s.exercises?.length ?? 0) > 0;
    return {
        kind: 'complete', method: 'patch', url: route('training-sessions.complete', s.id),
        label: strength ? 'Kraft abgehakt' : 'Einheit abgehakt', sub: s.title, dedupe: `complete:${s.id}`,
        keep: strength ? {
            type: s.type, title: s.title, date: String(s.planned_date ?? '').slice(0, 10),
            exercises: s.exercises.map((e) => ({ key: e.key, name: e.name, sets: [] })),
        } : null,
    };
}
async function complete() {
    completing.value = true;
    try {
        const res = await offline.submit(completeJob(session.value));
        if (res.queued) offline.say('Abgehakt', 'Wird übertragen, sobald du Netz hast.');
        done();
    } catch {
        actionError.value = 'Speichern hat nicht geklappt.';
    } finally {
        completing.value = false;
    }
}

// Kraft: Übungen getauscht oder geführtes Training fertig.
const strengthRef = ref(null);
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
            <p v-if="session" class="text-[15px] text-ink-3">{{ dateLine }}</p>
        </template>

        <div v-if="loading && !session" class="flex items-center gap-2 py-6 text-[15px] text-ink-3">
            <ZoneSpinner class="h-4 w-4 text-accent" />
            Einheit wird geladen…
        </div>
        <p v-else-if="error" class="py-6 text-[15px] text-danger">{{ error }}</p>

        <!-- Mockup „Zone3 Einheit-Details neu“ (Jan, 20.12.2026), wie auf der Planseite. -->
        <div v-else-if="session" class="max-w-2xl">
            <SessionHero :session="session" :steps="steps" :badge="statusLine?.text ?? null" />

            <p v-if="session.description" class="mx-1 mt-[18px] break-words text-[17px] leading-[1.45] text-ink-2">
                {{ session.description }}
            </p>

            <section v-if="isStrength && session.exercises?.length">
                <h3 class="mx-1 mb-2.5 mt-[26px] text-[22px] font-black tracking-[-0.03em] text-ink">Übungen</h3>
                <StrengthSession ref="strengthRef" :session="session" @updated="onStrengthUpdated" />
            </section>

            <section v-if="!isStrength && (steps?.length || stepsNote)">
                <h3 class="mx-1 mb-2.5 mt-[26px] text-[22px] font-black tracking-[-0.03em] text-ink">Ablauf</h3>
                <p v-if="stepsNote" class="mx-1 text-[15px] text-ink-3">{{ stepsNote }}</p>
                <SessionSteps v-else :steps="steps" />
            </section>

            <!-- Verpflegung unter dem Ablauf, zu beim Öffnen (Jan, 20.12.2026). -->
            <FuelingCard v-if="isOpen && !isStrength && session.type !== 'race_prep' && session.type !== 'rest'" class="mt-3" :session-id="session.id" />

            <!-- Warum heute? (Schritt 6, nur mit Vorschau; ohne Vorschau steht nichts da.) -->
            <WhyToday v-if="isOpen && session.status === 'planned' && session.type !== 'race_prep'" class="mt-3" :session-id="session.id" />

            <div v-if="isOpen" class="mt-3">
                <div v-if="isStrength" class="space-y-2">
                    <template v-if="session.exercises?.length">
                        <div v-if="garminSync && onGarminSoon" class="flex items-center gap-2.5 rounded-[20px] bg-surface-2 px-4 py-3.5">
                            <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                        </div>
                        <AppButton v-else-if="garminConnected" variant="secondary" block @click="openGarmin">Zu Garmin senden</AppButton>
                    </template>
                    <AppButton v-if="session.can_train" block @click="strengthRef?.start()">Training starten</AppButton>
                    <AppButton block :variant="session.can_train ? 'secondary' : 'primary'" :loading="completing" @click="complete">Als erledigt markieren</AppButton>
                </div>

                <div v-else-if="session.zwo_url" class="space-y-2">
                    <div v-if="garminSync && onGarminSoon && session.garmin_bike" class="flex items-center gap-2.5 rounded-[20px] bg-surface-2 px-4 py-3.5">
                            <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                        </div>
                    <AppButton v-if="page.props.auth.ride && session.status === 'planned'" :href="route('ride.show', session.id)" block data-ride-start>
                        Jetzt fahren
                    </AppButton>
                    <p v-if="page.props.auth.zwiftSync" class="text-center text-[13px] leading-snug text-ink-3">
                        Kommt über intervals.icu von selbst in Zwift, ROUVY oder MyWhoosh, sieben Tage vorher.
                    </p>
                    <AppButton :href="session.zwo_url" external download block :variant="page.props.auth.zwiftSync || (page.props.auth.ride && session.status === 'planned') ? 'secondary' : 'primary'">
                        Für Zwift herunterladen
                    </AppButton>
                </div>

                <div v-else-if="watchable" class="space-y-2">
                    <div v-if="garminSync && onGarminSoon" class="flex items-center gap-2.5 rounded-[20px] bg-surface-2 px-4 py-3.5">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        <p class="text-[15px] text-ink-2">Steht automatisch auf deiner Garmin-Uhr.</p>
                    </div>
                    <div v-else-if="corosSync && onCorosSoon && !isSwimSession && !isBikeSession" class="flex items-center gap-2.5 rounded-[20px] bg-surface-2 px-4 py-3.5">
                        <svg class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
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
            <div v-if="missed" class="mt-6 space-y-3">
                <p class="mx-1 text-[15px] leading-[22px] text-ink-3">
                    Der Tag ist ohne dieses Training vergangen. Die Einheit zählt weiter zu deinem Wochenziel<template v-if="session.can_move">, und du kannst sie nachholen</template>.
                </p>
                <AppButton v-if="isStrength" block variant="secondary" :loading="completing" @click="complete">Als erledigt markieren</AppButton>
                <div class="divide-y divide-line overflow-hidden rounded-[20px] bg-surface-2">
                    <button v-if="session.can_move" type="button" class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[16px] text-ink transition-colors active:bg-surface-3"
                        @click="openMove">
                        Nachholen
                        <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                    </button>
                    <button type="button" class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[16px] text-ink transition-colors active:bg-surface-3"
                        @click="openSkip">
                        Bewusst ausgelassen
                        <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                    </button>
                </div>
            </div>

            <p v-if="actionError" class="mx-1 mt-3 text-[15px] text-danger">{{ actionError }}</p>

            <!-- Die drei häufigsten Aktionen als Kacheln, der Rest als Liste (Mockup). -->
            <template v-if="isOpen && session.can_change">
                <ActionTiles class="mt-[22px]" :tiles="tiles" @pick="pickTile" />
                <div class="mt-2 divide-y divide-line overflow-hidden rounded-[20px] bg-surface-2">
                    <SaveAsWorkoutRow v-if="!isStrength && session.type !== 'race_prep' && !session.sport_label" :session-id="session.id" :steps="steps" />
                    <button type="button" class="flex min-h-[52px] w-full items-center justify-between gap-3 px-4 text-left text-[16px] text-ink transition-colors active:bg-surface-3"
                        @click="openSkip">
                        {{ daysAhead === 0 ? 'Kein Training heute' : 'Kein Training' }}
                        <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
                    </button>
                    <button type="button" class="flex min-h-[52px] w-full items-center px-4 text-left text-[16px] text-danger transition-colors active:bg-surface-3"
                        @click="deleteOpen = true">
                        Aus dem Kalender löschen
                    </button>
                </div>
            </template>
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
        <p class="z-label">{{ skipIsRace ? 'Grund' : 'Grund (optional)' }}</p>
        <div class="flex flex-wrap gap-2">
            <button v-for="r in skipReasons" :key="r" type="button" @click="skipReason = skipReason === r ? '' : r"
                class="rounded-full px-3.5 py-2 text-[13px] font-medium transition-colors active:scale-95"
                :class="skipReason === r ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'">
                {{ r }}
            </button>
        </div>
        <p v-if="skipIsRace" class="mt-3 text-[13px] text-ink-3">Ein Rennen lässt du nur aus, wenn du krank oder verletzt bist.</p>
        <template #footer>
            <AppButton block :loading="busy" :disabled="skipIsRace && !skipReasons.includes(skipReason)" @click="confirmSkip">{{ missed ? 'Als ausgelassen eintragen' : 'Einheit auslassen' }}</AppButton>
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
