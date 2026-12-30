<script setup>
import { ref, computed } from 'vue';
import { useFitFile } from '@/ride/fitFile';
import { Link, Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { useOffline } from '@/Composables/useOffline';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import SectionHeader from '@/Components/UI/SectionHeader.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import MuscleMap from '@/Components/Strength/MuscleMap.vue';
import StrengthSetsEditor from '@/Components/Strength/StrengthSetsEditor.vue';
import RouteMap from '@/Components/Map/RouteMap.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import ActivityChart from '@/Components/Activity/ActivityChart.vue';
import ShareRunSheet from '@/Components/Share/ShareRunSheet.vue';
import ShareSessionSheet from '@/Components/Share/ShareSessionSheet.vue';
import { activityType, activityTone } from '@/Composables/useActivityTypes';
import { sessionType, sportName } from '@/Composables/useSessionTypes';
import { fmtNum, clock, speedOf, distanceOf, paceFromSpeed } from '@/Composables/useFormat';
import { safeBack } from '@/Composables/useActivityLink';
import BrickCard from '@/Components/Triathlon/BrickCard.vue';
import { activityPhoto, sharePhoto } from '@/Composables/useMomentPhotos';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';
import ActivityHero from '@/Components/Activity/Bold/ActivityHero.vue';
import ScoreCard from '@/Components/Activity/Bold/ScoreCard.vue';
import LapBars from '@/Components/Activity/Bold/LapBars.vue';
import ZoneBand from '@/Components/Activity/Bold/ZoneBand.vue';
import ScoreDetails from '@/Components/Activity/Bold/ScoreDetails.vue';
import ActivityHeroDesk from '@/Components/Activity/Bold/ActivityHeroDesk.vue';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';

/**
 * Eine Aktivität im Story-Look (Redesign 28.10.2026).
 *
 * Vorher sieben bis elf gleich große Kacheln, eine davon mit rotem Puls,
 * dazu eine Rundentabelle und eine Zonenkarte mit fünf Zeilen. Jetzt:
 * die Karte randlos oben, drei große Zahlen, die übrigen Werte klein in
 * einer Karte, das Coach-Review, die Runden als Balken in Zonenfarbe und
 * die Zeit je Zone als ein Band.
 */

const fitFile = useFitFile();

const props = defineProps({
    activity:      Object,
    paceZones:     Object,
    linkedSession: Object,
    // { estimate, current } — die Fahrt lag über der eingetragenen FTP.
    ftpHint:       Object,
    // Sätze eines Krafttrainings aus der Uhr-Datei (StrengthSets::present).
    strength:      Object,
    muscleLabels:  Object,
    strengthEquipment: { type: Array, default: () => [] },
    exerciseGroups:    { type: Object, default: () => ({}) },
    // Soll und Ist je Block mit Umsetzungswert (WorkoutExecution).
    execution:     Object,
    // Triathlon: Rad + Lauf einer Koppel (BrickSummary).
    brick:         { type: Object, default: null },
    // Verlaufskurve aus den Messpunkten der Uhr (ActivityChart) und dieselbe
    // Einheit beim letzten Mal.
    chart:         Object,
    powerWindows:  { type: Array, default: () => [] },
    comparison:    Object,
    // Offene Einheiten rund um den Tag, mit denen sich die Aktivität von Hand
    // verbinden lässt (nur solange sie keiner geplanten Einheit gehört).
    linkable:      { type: Array, default: () => [] },
});

// ── Kraftsätze von Hand korrigieren (Jan, 09.12.2026) ─────────────
const editingSets = ref(false);

// ── Mit einer Einheit verbinden ──────────────────────────────────
// Der Rückfall, falls der Import danebenliegt (Jan, 28.11.2026).
const linkTarget = ref(null);
const linking    = ref(false);
const linkLine = (s) => {
    const parts = [new Date(`${s.date}T12:00:00`).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' })];
    if (s.day_part) parts.push(s.day_part);
    if (s.distance_km) parts.push(`${fmtNum(s.distance_km, s.distance_km % 1 ? 1 : 0)} km`);
    if (s.duration_min) parts.push(`${s.duration_min} min`);
    return parts;
};
const linkMessage = computed(() => {
    if (!linkTarget.value) return '';
    const moved = linkTarget.value.same_day ? '' : ' Sie rückt auf den Tag dieser Aktivität.';
    return `„${linkTarget.value.title}“ gilt dann als erledigt, mit den Werten dieser Aktivität.${moved}`;
});
function linkSession() {
    linking.value = true;
    router.post(route('activities.link', props.activity.id), { session_id: linkTarget.value.id }, {
        preserveScroll: true,
        onFinish: () => { linking.value = false; linkTarget.value = null; },
    });
}

// ── Soll und Ist ─────────────────────────────────────────────────
const showHow = ref(false);
const ZONE_BAR_BG = { 1: 'bg-ink-3', 2: 'bg-success', 3: 'bg-brand', 4: 'bg-warn', 5: 'bg-danger' };
const BLOCK_STATUS = { ok: 'im Bereich', quick: 'etwas schneller', fast: 'zu schnell', slow: 'zu langsam', short: 'zu kurz' };
// Eine Fahrt aus Zone3 Ride misst in Watt, nicht in Pace.
const RIDE_BLOCK_STATUS = { ok: 'im Bereich', quick: 'etwas höher', fast: 'zu hoch', slow: 'zu niedrig', short: 'zu kurz' };
const scoreTone = (n) => (n >= 80 ? 'text-success-ink' : n >= 60 ? 'text-warn-ink' : 'text-danger-ink');

// ── Kraft ────────────────────────────────────────────────────────
const openExercise = ref(null);
const toggleExercise = (i) => { openExercise.value = openExercise.value === i ? null : i; };

const STATUS = {
    done:    { icon: '✓', cls: 'bg-success-soft text-success-ink', text: 'geschafft' },
    partial: { icon: '½', cls: 'bg-warn-soft text-warn-ink',       text: 'teilweise' },
    missing: { icon: '–', cls: 'bg-surface-2 text-ink-3',           text: 'fehlt' },
};

const setLine = (s) => {
    const parts = [];
    if (s.reps) parts.push(`${s.reps} Wdh.`);
    else if (s.duration_s) parts.push(`${s.duration_s} s`);
    if (s.weight_kg) parts.push(`${fmtNum(s.weight_kg, s.weight_kg % 1 ? 1 : 0)} kg`);
    return parts.join(' · ') || '–';
};

const exerciseSummary = (ex) => {
    const reps = ex.detail.map((d) => d.reps).filter(Boolean);
    const kg = Math.max(0, ...ex.detail.map((d) => d.weight_kg || 0));
    let text = `${ex.sets} ${ex.sets === 1 ? 'Satz' : 'Sätze'}`;
    if (reps.length) text += ` · ${reps.reduce((a, b) => a + b, 0)} Wdh.`;
    else {
        const secs = ex.detail.map((d) => d.duration_s).filter(Boolean);
        if (secs.length) text += ` · ${clock(secs.reduce((a, b) => a + b, 0))}`;
    }
    if (kg) text += ` · ${fmtNum(kg, kg % 1 ? 1 : 0)} kg`;
    return text;
};

// Zurück führt dorthin, woher man kam (Dashboard, Plan, Kalender) — nicht
// immer in die Liste. `back` setzt `activityHref()`.
const backHref = (typeof window !== 'undefined'
    && safeBack(new URLSearchParams(window.location.search).get('back')))
    || route('activities.index');

// ── Löschen ───────────────────────────────────────────────────────────────────
// Unwiderruflich, deshalb mit Rückfrage. Die Rückfrage sagt auch, was mit der
// verknüpften Trainingseinheit passiert — sonst bliebe unklar, ob der Plan
// eine Lücke bekommt.
const confirmDelete = ref(false);
const deleting      = ref(false);
const deleteError   = ref('');

const deleteMessage = computed(() => {
    const base = 'Die Aktivität wird endgültig gelöscht und beim nächsten Abgleich nicht erneut geladen.';

    if (!props.linkedSession) return base;

    return props.linkedSession.was_unplanned
        ? `${base} Der dazugehörige Eintrag im Trainingsplan verschwindet mit ihr.`
        : `${base} Die geplante Einheit bleibt im Plan und steht danach wieder als offen.`;
});

async function destroyActivity() {
    deleting.value    = true;
    deleteError.value = '';

    try {
        await axios.delete(route('activities.destroy', props.activity.id));
        router.visit(route('activities.index'));
    } catch (e) {
        deleteError.value = e.response?.data?.message ?? 'Löschen fehlgeschlagen. Bitte versuche es erneut.';
        deleting.value    = false;
    }
}

// ── Runden ────────────────────────────────────────────────────────────────────

// Bei Kraft sind die Runden die Sätze — ohne Strecke, ohne Pace. Die stehen unter „Übungen“.
const hasLaps = computed(() => !props.strength && Array.isArray(props.activity.laps) && props.activity.laps.length > 1);
const isRun = computed(() => activityType(props.activity.type).group === 'run');
const isCycling = computed(() => activityType(props.activity.type).group === 'ride');

// Parse "m:ss" pace string to total seconds.
// "∞" → Infinity (Zone 1 has no upper slowness limit)
// "0:00" → 0 (Zone 5 has no lower speed limit)
function paceToSeconds(paceStr) {
    if (!paceStr) return null;
    if (paceStr === '∞') return Infinity;
    const parts = paceStr.split(':');
    if (parts.length !== 2) return null;
    return parseInt(parts[0]) * 60 + parseInt(parts[1]);
}

const ZONES = ['z1', 'z2', 'z3', 'z4', 'z5'];
/** Dieselben Farben wie die Einheiten: Z2 locker, Z4 Tempo, Z5 Intervall. */
const ZONE_BG = { z1: 'bg-ink-3', z2: 'bg-success', z3: 'bg-brand', z4: 'bg-warn', z5: 'bg-danger' };

/** Zone zu einer Geschwindigkeit (m/s) — nur bei Läufen mit Zonen. */
function zoneOf(speed) {
    if (!isRun.value || !props.paceZones || !speed) return null;
    const sec = 1000 / speed;
    for (const key of ZONES) {
        const z = props.paceZones[key];
        if (!z) continue;
        if (sec >= (paceToSeconds(z.min_pace) ?? 0) && sec <= (paceToSeconds(z.max_pace) ?? Infinity)) return key;
    }
    return null;
}

/**
 * Eine Fahrt mit gemessener Leistung auf der Rolle (Zone3 Ride, Zwift, ROUVY)
 * zeigt Watt statt km/h: die Geschwindigkeit ist dort nur gerechnet (Jan,
 * 24.12.2026: „es wird keine Wattanzahl angezeigt“).
 */
const byPower = computed(() => isCycling.value && props.activity.type === 'VirtualRide' && !!props.activity.average_watts);
const lapsByPower = computed(() => byPower.value && hasLaps.value && props.activity.laps.every((l) => l.average_watts != null));
const lapUnit = computed(() => (lapsByPower.value ? ' W' : isCycling.value ? ' km/h' : ' /km'));

/** Je Runde: Balkenbreite nach Tempo bzw. Leistung (40–100 %), Farbe nach Zone. */
const lapRows = computed(() => {
    if (!hasLaps.value) return [];
    if (lapsByPower.value) {
        const watts = props.activity.laps.map((l) => l.average_watts || 0);
        const low = Math.min(...watts);
        const span = Math.max(...watts) - low;

        return props.activity.laps.map((lap, i) => ({
            n: lap.index ?? i + 1,
            width: span ? Math.round(40 + ((lap.average_watts || 0) - low) / span * 60) : 70,
            bar: lap.ride?.zone ? (ZONE_BG[`z${lap.ride.zone}`] ?? 'bg-accent') : 'bg-accent',
            value: String(Math.round(lap.average_watts || 0)),
            distance: fmtNum((lap.distance || 0) / 1000, 2),
            time: clock(lap.moving_time || lap.elapsed_time || 0),
            hr: lap.average_heartrate ? Math.round(lap.average_heartrate) : null,
        }));
    }
    const speeds = props.activity.laps.map((l) => l.average_speed || 0).filter((v) => v > 0);
    const min = Math.min(...speeds);
    const range = Math.max(...speeds) - min;

    return props.activity.laps.map((lap, i) => {
        const speed = lap.average_speed || 0;
        const zone = zoneOf(speed);
        return {
            n: lap.index ?? i + 1,
            width: speed && range ? Math.round(40 + (speed - min) / range * 60) : 70,
            bar: zone ? ZONE_BG[zone] : 'bg-accent',
            value: isCycling.value ? fmtNum(speed * 3.6) : (paceFromSpeed(speed) ?? '–'),
            distance: fmtNum((lap.distance || 0) / 1000, 2),
            time: clock(lap.moving_time || lap.elapsed_time || 0),
            hr: lap.average_heartrate ? Math.round(lap.average_heartrate) : null,
        };
    });
});

/** Zeit je Zone in Prozent, aus den Runden; ohne Runden der ganze Lauf in einer. */
const zoneShare = computed(() => {
    if (!isRun.value || !props.paceZones) return null;
    const secs = Object.fromEntries(ZONES.map((z) => [z, 0]));
    const laps = hasLaps.value ? props.activity.laps : [{ average_speed: props.activity.average_speed, moving_time: props.activity.moving_time }];
    laps.forEach((l) => {
        const z = zoneOf(l.average_speed);
        if (z) secs[z] += l.moving_time || l.elapsed_time || 0;
    });
    const total = Object.values(secs).reduce((a, b) => a + b, 0);
    if (!total) return null;

    return ZONES.map((z) => ({ key: z, label: z.toUpperCase(), pct: Math.round(secs[z] / total * 100), minutes: Math.round(secs[z] / 60), bg: ZONE_BG[z] }));
});

// ── Lap ↔ chart ↔ map interaction ─────────────────────────────────────────────
// Hovering (desktop) or tapping (mobile) a lap highlights it across the bar
// chart, the table row, and the route segment on the map.
// Hover (nur Maus) zeigt eine Runde an, Antippen wählt sie fest und holt sie
// auf der Karte ins Bild. Getrennt, weil ein Tipp auf dem Telefon erst ein
// mouseenter und dann den Klick auslöst — beides auf einem Wert hob sich auf.
const hoverLap  = ref(null);
const pickedLap = ref(null);
const activeLap = computed(() => pickedLap.value ?? hoverLap.value);
function setActiveLap(i)    { hoverLap.value = i; }
function clearActiveLap()   { hoverLap.value = null; }
function toggleActiveLap(i) { pickedLap.value = pickedLap.value === i ? null : i; }
function clearPickedLap()   { pickedLap.value = null; }

// ── Session rating ────────────────────────────────────────────────────────────
const ratingValue  = ref(props.linkedSession?.rating          ?? 0);
const effortValue  = ref(props.linkedSession?.effort_perceived ?? 0);
const feelingNotes = ref(props.linkedSession?.feeling_notes    ?? '');
const ratingSaving = ref(false);
const ratingSaved  = ref(false);
const ratingError  = ref('');

async function saveRating() {
    if (!props.linkedSession) return;
    ratingSaving.value = true;
    ratingError.value  = '';
    try {
        await useOffline().submit({
            kind: 'rate', method: 'patch', url: route('training-sessions.rate', props.linkedSession.id),
            label: '„Wie lief’s?“', sub: props.linkedSession.title ?? null, dedupe: `rate:${props.linkedSession.id}`,
            data: {
                rating:           ratingValue.value  || null,
                effort_perceived: effortValue.value  || null,
                feeling_notes:    feelingNotes.value || null,
            },
        });
        ratingSaved.value = true;
        setTimeout(() => { ratingSaved.value = false; }, 2500);
    } catch {
        ratingError.value = 'Speichern fehlgeschlagen.';
    } finally {
        ratingSaving.value = false;
    }
}

// ── Kopf und Kennzahlen ───────────────────────────────────────────────────────

const planned = computed(() => props.linkedSession && !props.linkedSession.was_unplanned);

/** Oben farbig: der Typ der geplanten Einheit, sonst die Sportart. */
const label = computed(() => {
    if (planned.value) {
        const t = sessionType(props.linkedSession.type);
        // Koppel und Triathlon heißen so, nicht „Alternativtraining“.
        const name = ['Brick', 'Triathlon'].includes(props.linkedSession.sport_type)
            ? sportName(props.linkedSession.sport_type) : t.label;
        return { text: `${name} · geplant und erledigt`, color: t.text, dot: t.dot };
    }
    return { text: activityType(props.activity.type).label, color: 'text-accent', dot: 'bg-accent' };
});

const dateLine = computed(() => {
    const d = new Date(props.activity.start_date);
    const parts = [
        d.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' }),
        d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }),
    ];
    if (props.activity.device_name && props.activity.device_name !== 'unknown') parts.push(props.activity.device_name);
    else if (props.activity.location_city) parts.push(props.activity.location_city);
    return parts.join(' · ');
});

const bigMetrics = computed(() => {
    const a = props.activity;
    const out = [];
    if (props.strength) {
        out.push({ k: 'Zeit', v: clock(a.moving_time), u: null });
        out.push({ k: 'Sätze', v: props.strength.totals.sets, u: null });
        out.push({ k: 'Wdh.', v: props.strength.totals.reps, u: null });
        return out;
    }
    const d = distanceOf(a);
    if (d) out.push({ k: 'Distanz', v: d.value, u: d.unit });
    out.push({ k: 'Zeit', v: clock(a.moving_time), u: null });
    if (byPower.value) {
        out.push({ k: 'Leistung Ø', v: Math.round(a.average_watts), u: 'W' });
        return out;
    }
    const s = speedOf(a);
    if (s) out.push({ k: s.label, v: s.value, u: s.unit });
    return out;
});

const miniMetrics = computed(() => {
    const a = props.activity;
    const out = [];
    if (a.average_heartrate) out.push({ k: 'Puls Ø', v: Math.round(a.average_heartrate), u: 'bpm' });
    if (a.max_heartrate)     out.push({ k: 'Puls max', v: Math.round(a.max_heartrate), u: 'bpm' });
    if (a.total_elevation_gain > 0) out.push({ k: 'Höhe', v: fmtNum(a.total_elevation_gain, 0), u: 'm' });
    if (isCycling.value && a.average_watts && !byPower.value) out.push({ k: 'Leistung', v: Math.round(a.average_watts), u: 'W' });
    if (byPower.value && speedOf(a)) out.push({ k: speedOf(a).label, v: speedOf(a).value, u: speedOf(a).unit });
    if (a.ride_test_ftp) out.push({ k: 'FTP aus dem Test', v: a.ride_test_ftp, u: 'W' });
    if (isCycling.value && a.weighted_average_watts) out.push({ k: 'NP', v: Math.round(a.weighted_average_watts), u: 'W' });
    if (isRun.value && a.max_speed) out.push({ k: 'Schnellste', v: paceFromSpeed(a.max_speed), u: '/km' });
    if (a.elapsed_time && a.elapsed_time - a.moving_time >= 60) out.push({ k: 'Gesamtzeit', v: clock(a.elapsed_time), u: null });
    if (props.linkedSession?.effort_perceived) out.push({ k: 'Gefühl', v: props.linkedSession.effort_perceived, u: '/10' });
    return out;
});

const reviewedAt = computed(() => {
    const at = props.linkedSession?.reviewed_at;
    if (!at) return null;
    const d = new Date(at);
    return `${d.toLocaleDateString('de-DE', { day: 'numeric', month: 'long' })}, ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}`;
});

// ── Teilen ────────────────────────────────────────────────────────────────────
// Die Zahlen fürs Story-Bild (useRunStory): oben die Strecke, sonst die Zeit.
const shareOpen = ref(false);
// „An Freunde oder in der Crew posten“: die geplante Einheit dahinter, nur mit freigeschalteten Freunden.
const crewShareOpen = ref(false);
const crewPost = computed(() => !!usePage().props.auth?.friends && planned.value);

const SHARE_NOUNS = { run: 'Lauf', ride: 'Fahrt', swim: 'Schwimmen', strength: 'Training' };

const shareData = computed(() => {
    const a = props.activity;
    const d = new Date(a.start_date);
    const dateShort = d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace(/\./g, '');
    // Sportart zuerst (Jan, 24.12.2026): eine geplante Radeinheit hieß im Bild
    // „Alternativtraining“ und stand vor dem Läuferfeld.
    const sport = activityType(a.type);
    const run = sport.group === 'run';
    const typeLabel = planned.value && run ? sessionType(props.linkedSession.type).label : sport.label;
    const picture = sharePhoto(sport.group);

    const metrics = bigMetrics.value;
    const first = metrics[0];
    const big = first && first.k === 'Distanz' ? { value: String(first.v), unit: first.u } : { value: clock(a.moving_time), unit: null };
    const rest = big.unit ? metrics.slice(1) : metrics.filter(m => m.k !== 'Zeit');
    const stats = rest.map(m => ({ value: String(m.v), unit: m.u, label: m.k }));
    if (a.average_heartrate && stats.length < 3) stats.push({ value: String(Math.round(a.average_heartrate)), unit: null, label: 'Puls' });

    const extra = [];
    if (a.average_heartrate && !stats.some(s => s.label === 'Puls')) extra.push({ value: String(Math.round(a.average_heartrate)), label: 'Puls' });
    if (a.total_elevation_gain > 0) extra.push({ value: fmtNum(a.total_elevation_gain, 0), label: 'Höhenmeter' });

    return {
        eyebrow:   `${typeLabel} · ${dateShort}`,
        title:     planned.value ? (props.linkedSession.title || typeLabel) : a.name,
        noun:      SHARE_NOUNS[sport.group] ?? 'Aktivität',
        color:     planned.value ? sessionType(props.linkedSession.type, props.linkedSession.sport_type).hex : (run ? '#FF7A1A' : activityTone(a.type).hex ?? '#FF7A1A'),
        place:     a.location_city || null,
        dateShort,
        big,
        stats:     stats.slice(0, 3),
        extra,
        zones:     zoneShare.value?.map(z => ({ pct: z.pct })) ?? null,
        coords:    routeCoords.value,
        photo:     picture ? picture.src : null,
        noPhoto:   picture === false,
    };
});

// ── Google Encoded Polyline decoder ──────────────────────────────────────────

function decodePolyline(encoded) {
    const coords = [];
    let index = 0, lat = 0, lng = 0;
    while (index < encoded.length) {
        let shift = 0, result = 0, b;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lat += (result & 1) ? ~(result >> 1) : (result >> 1);
        shift = 0; result = 0;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lng += (result & 1) ? ~(result >> 1) : (result >> 1);
        coords.push([lat / 1e5, lng / 1e5]);
    }
    return coords;
}

// ── Streckenkarte ─────────────────────────────────────────────────────────────

/** Zonenfarbe als Name aus app.css — dieselben wie die Rundenbalken. */
const ZONE_TONE = { z1: 'ink-3', z2: 'success', z3: 'brand', z4: 'warn', z5: 'danger' };

const routeCoords = computed(() => (props.activity.polyline ? decodePolyline(props.activity.polyline) : []));
const hasMap = computed(() => routeCoords.value.length > 1);
/** Unten liegen Titel und Kennzahlen auf der Karte; die Route bleibt darüber frei. */
const MAP_PADDING = { top: 64, bottom: 200, left: 32, right: 32 };
/** Ohne Strecke steht oben das Foto der Sportart (Schwimmen, Jan 12.11.2026), wenn es eins gibt. */
const sportPhoto = computed(() => activityPhoto(props.activity.type));
const headerPhoto = computed(() => !hasMap.value && !!sportPhoto.value);
const onVisual = computed(() => hasMap.value || headerPhoto.value);


// Great-circle distance between two [lat,lng] points in metres.
function haversine(a, b) {
    const R = 6371000;
    const dLat = (b[0] - a[0]) * Math.PI / 180;
    const dLng = (b[1] - a[1]) * Math.PI / 180;
    const lat1 = a[0] * Math.PI / 180, lat2 = b[0] * Math.PI / 180;
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLng / 2) ** 2;
    return 2 * R * Math.asin(Math.sqrt(h));
}

/**
 * Je Runde ein Abschnitt der Route in ihrer Zonenfarbe. Zugeordnet über den
 * Anteil an der Strecke (ungefähr — die gespeicherte Linie kann vereinfacht
 * sein, darum Anteil statt absoluter Meter). Ohne Runden eine Linie in Akzent.
 */
const routeSegments = computed(() => {
    const coords = routeCoords.value;
    if (!hasLaps.value || coords.length < 2) return [];

    const cum = [0];
    for (let k = 1; k < coords.length; k++) cum[k] = cum[k - 1] + haversine(coords[k - 1], coords[k]);
    const total = cum[cum.length - 1];
    const dists = props.activity.laps.map((l) => l.distance || 0);
    const lapTotal = dists.reduce((a, d) => a + d, 0);
    if (total <= 0 || lapTotal <= 0) return [];

    let acc = 0;
    let from = 0;
    return props.activity.laps.map((lap, i) => {
        acc += dists[i];
        const endD = acc / lapTotal * total;
        let to = from;
        while (to < coords.length - 1 && cum[to + 1] <= endD) to++;
        if (i === props.activity.laps.length - 1) to = coords.length - 1;
        const seg = { from, to, tone: ZONE_TONE[zoneOf(lap.average_speed)] ?? 'accent' };
        from = to;
        return seg;
    });
});

// ── Mutiges Design am Telefon (Board „Aktivität“, nur in der Vorschau) ─────────
// Der alte Stand steht im anderen Zweig und ab `lg` unverändert. Die Karte
// kann nicht zweimal im DOM stehen, darum schaltet hier `useBelowLg()` und
// nicht `lg:hidden`.
const newLook = useBold();
const belowLg = useBelowLg();
const bold = computed(() => newLook.value && belowLg.value);
// Ab `lg` (Desktop, iPad quer) das Board „Aktivität · Desktop“: Kopf als
// Farbfläche, darunter zwei Spalten. `fresh` = eine der beiden mutigen Fassungen.
const desk = computed(() => newLook.value && !belowLg.value);
const fresh = computed(() => bold.value || desk.value);
const scoreOpen = ref(false);

/** Woher die Daten kommen, als Wort für den Kopf der Rundenkarte. */
const sourceName = computed(() => {
    const a = props.activity;
    if (a.garmin_activity_id) return 'Garmin';
    if (a.coros_label_id) return 'COROS';
    if (a.from_polar) return 'Polar';
    if (a.from_suunto) return 'Suunto';
    if (a.from_whoop) return 'WHOOP';
    if (a.from_rouvy) return 'ROUVY';
    if (a.intervals_activity_id) return 'intervals.icu';
    if (a.strava_id) return 'Strava';
    return null;
});

const boldHero = computed(() => {
    const s = props.linkedSession;
    const tone = planned.value ? sessionType(s.type, s.sport_type) : activityTone(props.activity.type);
    const name = planned.value
        ? (sportName(s.sport_type) ?? tone.label)
        : activityType(props.activity.type).label;
    const day = new Date(props.activity.start_date)
        .toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'short' }).replace('.,', '');

    return {
        color: tone.hex,
        ink: tone.hex === '#2A2A35' ? '#FFFFFF' : '#0B0B12',
        eyebrow: `${name} · ${day}`,
        badge: planned.value ? 'Erledigt' : null,
        title: (planned.value && s.title) || props.activity.name,
        numbers: bigMetrics.value.map((m) => ({ value: String(m.v), unit: m.u || m.k })),
    };
});

/** „Ziel 4:17–4:25 · Puls Ø 164“: das Ziel des härtesten Blocks. */
const scoreLine = computed(() => {
    if (!props.execution) return '';
    const hardest = [...props.execution.blocks].filter((b) => b.target).sort((a, b) => (b.zone || 0) - (a.zone || 0))[0];
    const hr = props.activity.average_heartrate ? `Puls Ø ${Math.round(props.activity.average_heartrate)}` : null;
    return [hardest ? `Ziel ${hardest.target}` : null, hr].filter(Boolean).join(' · ');
});

/** „4:21“ oder „245 W“ als Zahl, bei der größer = schneller ist. */
function effort(text) {
    const m = String(text ?? '').match(/(\d+):(\d{2})/);
    if (m) return 1000 / (Number(m[1]) * 60 + Number(m[2]));
    const n = parseFloat(String(text ?? '').replace(',', '.'));
    return Number.isFinite(n) ? n : 0;
}

/** Die Abschnitte des Plans als Balken, mit dem gelaufenen Wert rechts. */
const blockRows = computed(() => {
    if (!props.execution) return [];
    const status = props.execution.method === 'ride' ? RIDE_BLOCK_STATUS : BLOCK_STATUS;
    const values = props.execution.blocks.map((b) => effort(b.actual)).filter((v) => v > 0);
    const min = Math.min(...values);
    const range = Math.max(...values) - min;

    return props.execution.blocks.map((b) => {
        const v = effort(b.actual);
        const actual = String(b.actual ?? '').replace(/\s*\/km$/, '');
        return {
            key: b.n,
            label: `Block ${b.n}`,
            width: v && range ? Math.round(40 + (v - min) / range * 60) : 70,
            bar: ZONE_BAR_BG[b.zone] || 'bg-success',
            value: actual || '–',
            detail: `${b.label ? b.label + ' · ' : ''}Soll ${[b.planned_amount, b.target].filter(Boolean).join(' · ') || '—'} · Ist ${[b.actual_amount, b.actual].filter(Boolean).join(' · ')}`
                + (b.hr ? ` · ${b.hr} bpm` : '') + ` · ${status[b.status] ?? ''} (${b.score})`,
            aria: `${b.label || 'Block'}: ${b.actual ?? ''}, ${status[b.status] ?? ''}`,
        };
    });
});
const pickedBlock = ref(null);
// Nur wenn jede Runde der Uhr genau ein Abschnitt ist, zeigt die Karte den Block.
function pickBlock(i) {
    pickedBlock.value = pickedBlock.value === i ? null : i;
    pickedLap.value = null;
}

// Hat die Uhr je Abschnitt des Plans genau eine Runde gesetzt, tragen die
// Runden die Namen des Ablaufs (Einlaufen, Block 1 …, Auslaufen) und es
// gibt eine Karte statt zwei.
const LAP_NAMES = { warmup: 'Einlaufen', cooldown: 'Auslaufen', rest: 'Pause' };
const namedLaps = computed(() => {
    const windows = props.execution?.windows ?? [];
    if (props.execution?.method !== 'laps' || !hasLaps.value || windows.length !== lapRows.value.length) return null;

    let block = 0;
    return lapRows.value.map((r, i) => {
        const kind = windows[i].kind;
        const label = LAP_NAMES[kind] ?? `Block ${++block}`;
        const b = kind === 'work' ? props.execution.blocks[block - 1] : null;
        return {
            key: r.n,
            label,
            width: r.width,
            bar: r.bar,
            value: r.value,
            detail: `${r.distance} km · ${r.time}` + (r.hr ? ` · ${r.hr} bpm` : '')
                + (b?.target ? ` · Ziel ${b.target} · ${BLOCK_STATUS[b.status] ?? ''} (${b.score})` : ''),
            aria: `${label}: ${r.distance} km in ${r.time}, ${r.value}`,
        };
    });
});

const numberedLaps = computed(() => lapRows.value.map((r) => ({
    key: r.n,
    label: String(r.n),
    width: r.width,
    bar: r.bar,
    value: r.value,
    detail: `Runde ${r.n} · ${r.distance} km · ${r.time}` + (r.hr ? ` · ${r.hr} bpm` : ''),
    aria: `Runde ${r.n}: ${r.distance} km in ${r.time}, ${r.value}`,
})));
function pickLap(i) {
    pickedBlock.value = null;
    toggleActiveLap(i);
}
const BOLD_MAP_PADDING = { top: 28, bottom: 28, left: 28, right: 28 };
const DESK_MAP_PADDING = { top: 56, bottom: 72, left: 56, right: 56 };
</script>

<template>
    <Head :title="activity.name" />

    <AuthenticatedLayout :immersive="bold" :wide="desk">
        <div class="min-h-screen bg-canvas pb-8" :class="bold ? 'activity-bold' : ''">
            <div class="mx-auto lg:px-8 lg:pt-6" :class="desk ? 'max-w-none' : 'max-w-3xl'">
                <!-- ── Karte randlos oben ─────────────────────────── -->
                <!-- `isolate`: Karte und Knöpfe bleiben unter jedem Sheet (die
                     Knöpfe lagen mit z-[500] über Löschen, Teilen und Sätzen). -->
                <ActivityHero v-if="bold" v-bind="boldHero" :back-href="backHref" :hide-actions="shareOpen" @share="shareOpen = true" />
                <div v-else-if="!desk" class="relative isolate">
                    <RouteMap v-if="hasMap" :coords="routeCoords" :segments="routeSegments" :active="activeLap" :focus="pickedLap"
                        mode="calm" :distance="activity.distance || 0" :padding="MAP_PADDING"
                        class="z-0 h-[460px] w-full overflow-hidden bg-surface-2 lg:h-[520px] lg:rounded-card" />
                    <img v-else-if="headerPhoto" :src="sportPhoto.src" alt="" :style="{ objectPosition: sportPhoto.pos }"
                        class="h-[400px] w-full bg-surface-2 object-cover lg:h-[460px] lg:rounded-card" />
                    <div v-else class="h-16" />

                    <!-- Die Kopfdaten liegen auf der Karte (wie eine Story-Karte) und sparen den Block darunter.
                         Sie fangen die Berührung selbst ab und scrollen die Seite: mit
                         pointer-events-none ging der Wisch an die Karte und verschob sie
                         (Jan, 10.11.2026: „Ich scrolle dann immer auf der Karte“). -->
                    <div v-if="onVisual" class="touch-pan-y absolute inset-x-0 bottom-0 bg-gradient-to-t from-canvas via-canvas/90 to-transparent px-4 pb-4 pt-20 lg:rounded-b-card lg:px-6 lg:pb-5">
                        <p class="flex items-center gap-1.5 text-[15px] font-semibold" :class="label.color">
                            <span class="h-2 w-2 shrink-0 rounded-full" :class="label.dot" />{{ label.text }}
                        </p>
                        <h1 class="mt-1 break-words text-[26px] font-extrabold leading-[31px] tracking-[-0.03em] text-ink">{{ activity.name }}</h1>
                        <p class="mt-0.5 text-[13px] text-ink-3">{{ dateLine }}</p>
                        <div class="mt-3 grid grid-cols-3 gap-3">
                            <div v-for="m in bigMetrics" :key="m.k" class="min-w-0">
                                <p class="text-[13px] text-ink-3">{{ m.k }}</p>
                                <p class="whitespace-nowrap font-rounded text-[28px] font-extrabold leading-8 tracking-[-0.035em] tabular-nums text-ink">{{ m.v }}<span v-if="m.u" class="ml-0.5 text-[15px] font-semibold tracking-normal text-ink-3">{{ m.u }}</span></p>
                            </div>
                        </div>
                    </div>

                    <!-- Angetippte Runde: ihre Werte oben auf der Karte, Tipp schließt. -->
                    <button v-if="hasMap && pickedLap !== null && lapRows[pickedLap]" type="button" @click="clearPickedLap"
                        class="absolute left-4 top-16 z-10 flex h-9 items-center gap-2 rounded-full bg-surface/80 px-3.5 text-[13px] font-semibold tabular-nums text-ink backdrop-blur-xl active:scale-95">
                        <span class="h-2.5 w-2.5 rounded-full" :class="lapRows[pickedLap].bar" />
                        Runde {{ lapRows[pickedLap].n }} · {{ lapRows[pickedLap].distance }} km · {{ lapRows[pickedLap].value }}{{ lapUnit }}<template v-if="lapRows[pickedLap].hr"> · {{ lapRows[pickedLap].hr }} bpm</template>
                        <span class="text-ink-3">✕</span>
                    </button>
                    <button v-if="!shareOpen" type="button" aria-label="Teilen" @click="shareOpen = true"
                        class="absolute right-4 top-4 z-10 flex h-10 items-center gap-1.5 rounded-full bg-surface/80 px-3.5 text-[15px] font-semibold text-ink backdrop-blur-xl transition-transform active:scale-95">
                        <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3M8 7l4-4 4 4M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7" /></svg>
                        Teilen
                    </button>
                    <Link v-if="!shareOpen" :href="backHref" aria-label="Zurück"
                        class="absolute left-4 top-4 z-10 flex h-10 w-10 items-center justify-center rounded-full bg-surface/80 text-ink backdrop-blur-xl transition-transform active:scale-90">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
                    </Link>
                </div>

                <div class="space-y-7 px-4 lg:px-0" :class="bold ? 'pt-2' : desk ? 'pt-0' : 'pt-5'">
                    <!-- ── Mutig am Telefon (Vorschau): Soll/Ist, Strecke, Runden, Zonen ── -->
                    <div v-if="bold && (execution || hasMap || hasLaps || zoneShare)" class="space-y-3">
                        <ScoreCard v-if="execution" :score="execution.score" :sentence="execution.sentence" :line="scoreLine">
                            <ScoreDetails :execution="execution" />
                        </ScoreCard>

                        <!-- Die Strecke als Karte: sie nimmt keine Berührung an (sonst
                             scrollt man auf ihr fest), eine angetippte Runde holt sie ins Bild. -->
                        <div v-if="hasMap" data-testid="bold-map" class="relative isolate overflow-hidden rounded-[26px] bg-surface-2">
                            <RouteMap :coords="routeCoords" :segments="routeSegments" :active="activeLap" :focus="pickedLap"
                                mode="calm" :distance="activity.distance || 0" :padding="BOLD_MAP_PADDING"
                                class="pointer-events-none z-0 h-[240px] w-full" />
                            <button v-if="pickedLap !== null && lapRows[pickedLap]" type="button" @click="clearPickedLap(); pickedBlock = null"
                                class="absolute left-3 top-3 z-10 flex h-9 max-w-[calc(100%-24px)] items-center gap-2 rounded-full bg-surface px-3.5 text-[13px] font-bold tabular-nums text-ink active:scale-95">
                                <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="lapRows[pickedLap].bar" />
                                <span class="truncate">Runde {{ lapRows[pickedLap].n }} · {{ lapRows[pickedLap].distance }} km · {{ lapRows[pickedLap].value }}{{ lapUnit }}</span>
                                <span class="text-ink-3">✕</span>
                            </button>
                        </div>

                        <LapBars v-if="namedLaps" named title="Runden" :note="sourceName ? `Daten von ${sourceName}` : null"
                            :rows="namedLaps" :active="pickedLap" @pick="pickLap" />
                        <LapBars v-else-if="execution" named title="Blöcke"
                            :note="sourceName ? `Daten von ${sourceName}` : null" :rows="blockRows" :active="pickedBlock" @pick="pickBlock" />
                        <LapBars v-if="hasLaps && !namedLaps" title="Runden"
                            :note="execution ? (lapsByPower ? 'Watt' : isCycling ? 'km/h' : 'Pace') : (sourceName ? `Daten von ${sourceName}` : null)"
                            :rows="numberedLaps" :active="pickedBlock === null ? pickedLap : null" @pick="pickLap" />

                        <ZoneBand v-if="zoneShare" :zones="zoneShare" />
                    </div>

                    <!-- ── Mutig am Desktop und iPad (Vorschau, Board „Aktivität · Desktop“) ── -->
                    <div v-if="desk" data-testid="bold-activity-desk" class="space-y-5">
                        <ActivityHeroDesk v-bind="boldHero" :back-href="backHref" :score="execution ? execution.score : null"
                            :score-open="scoreOpen" @share="shareOpen = true" @score="scoreOpen = !scoreOpen" />

                        <section v-if="execution && scoreOpen" id="bold-score-more" class="rounded-[28px] bg-surface p-6">
                            <p class="text-[12px] font-extrabold uppercase tracking-[0.08em] text-sport-easy-ink">Soll und Ist</p>
                            <p class="mt-1 text-[22px] font-black leading-tight tracking-[-0.03em] text-ink">{{ execution.sentence }}</p>
                            <p v-if="scoreLine" class="mt-1 text-[14px] font-semibold tabular-nums text-ink-3">{{ scoreLine }}</p>
                            <ScoreDetails :execution="execution" class="mt-5 max-w-3xl" />
                        </section>

                        <div class="grid items-start gap-5" :class="hasMap || headerPhoto || chart ? 'grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]' : 'grid-cols-1'">
                            <div v-if="hasMap || headerPhoto || chart" class="min-w-0 space-y-5">
                                <div v-if="hasMap" data-testid="bold-map-desk" class="relative isolate overflow-hidden rounded-[32px] bg-surface-2">
                                    <RouteMap :coords="routeCoords" :segments="routeSegments" :active="activeLap" :focus="pickedLap"
                                        mode="calm" :distance="activity.distance || 0" :padding="DESK_MAP_PADDING"
                                        class="z-0 h-[440px] w-full xl:h-[500px] 2xl:h-[580px]" />
                                    <button v-if="pickedLap !== null && lapRows[pickedLap]" type="button" @click="clearPickedLap(); pickedBlock = null"
                                        class="absolute left-4 top-4 z-10 flex h-10 max-w-[calc(100%-32px)] items-center gap-2 rounded-full bg-surface px-4 text-[14px] font-bold tabular-nums text-ink active:scale-95">
                                        <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="lapRows[pickedLap].bar" />
                                        <span class="truncate">Runde {{ lapRows[pickedLap].n }} · {{ lapRows[pickedLap].distance }} km · {{ lapRows[pickedLap].value }}{{ isCycling ? ' km/h' : ' /km' }}</span>
                                        <span class="text-ink-3">✕</span>
                                    </button>
                                    <p v-if="sourceName" class="pointer-events-none absolute bottom-4 left-4 z-10 rounded-full bg-surface px-4 py-2.5 text-[13px] font-extrabold leading-none text-ink">Daten von {{ sourceName }}</p>
                                </div>
                                <img v-else-if="headerPhoto" :src="sportPhoto.src" alt="" :style="{ objectPosition: sportPhoto.pos }"
                                    class="h-[360px] w-full rounded-[32px] bg-surface-2 object-cover xl:h-[420px]" />

                                <section v-if="chart" class="activity-bold">
                                    <div class="mb-2 flex items-baseline justify-between gap-3 px-1">
                                        <h2 class="text-[20px] font-black tracking-[-0.03em] text-ink">Verlauf</h2>
                                        <span v-if="comparison" class="text-[13px] text-ink-3">gestrichelt: {{ comparison.date }}</span>
                                    </div>
                                    <ActivityChart :chart="chart" :windows="execution?.windows" :comparison="comparison" />
                                </section>
                            </div>

                            <div class="min-w-0 space-y-5">
                                <LapBars v-if="namedLaps" named title="Runden" note="nach deinem Ablauf"
                                    :rows="namedLaps" :active="pickedLap" @pick="pickLap" />
                                <LapBars v-else-if="execution" named title="Blöcke" :rows="blockRows" :active="pickedBlock" @pick="pickBlock" />
                                <LapBars v-if="hasLaps && !namedLaps" title="Runden" :note="isCycling ? 'km/h' : 'Pace'"
                                    :rows="numberedLaps" :active="pickedBlock === null ? pickedLap : null" @pick="pickLap" />

                                <ZoneBand v-if="zoneShare" :zones="zoneShare" />

                                <div v-if="miniMetrics.length" data-testid="bold-metrics-desk" class="grid grid-cols-[repeat(auto-fit,minmax(104px,1fr))] gap-x-4 gap-y-5 rounded-[28px] bg-surface p-6">
                                    <div v-for="m in miniMetrics" :key="m.k" class="min-w-0">
                                        <p class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">{{ m.k }}</p>
                                        <p class="mt-1.5 whitespace-nowrap font-rounded text-[30px] font-black leading-none tracking-[-0.04em] tabular-nums text-ink">{{ m.v }}<span v-if="m.u" class="ml-1 text-[12px] font-bold tracking-normal text-ink-3">{{ m.u }}</span></p>
                                    </div>
                                </div>

                                <section v-if="linkedSession?.coach_review" aria-label="Coach" data-testid="bold-review-desk" class="flex items-end gap-3">
                                    <CoachAvatar :coach="$page.props.coach" class="h-[52px] w-[52px] shrink-0 text-[16px]" />
                                    <div class="min-w-0 flex-1 rounded-[22px] rounded-bl-[6px] bg-sport-easy px-5 py-4 text-[#0B0B12]">
                                        <p class="whitespace-pre-line text-[16px] font-bold leading-[1.35]">{{ linkedSession.coach_review }}</p>
                                        <p v-if="reviewedAt" class="mt-2 text-[12px] font-bold opacity-70">{{ reviewedAt }}</p>
                                    </div>
                                </section>
                            </div>
                        </div>
                    </div>

                    <!-- ── Kopf ───────────────────────────────────── -->
                    <header v-if="!fresh && !onVisual">
                        <p class="flex items-center gap-1.5 text-[15px] font-semibold" :class="label.color">
                            <span class="h-2 w-2 shrink-0 rounded-full" :class="label.dot" />{{ label.text }}
                        </p>
                        <h1 class="mt-1.5 break-words text-[28px] font-extrabold leading-[34px] tracking-[-0.03em] text-ink">{{ activity.name }}</h1>
                        <p class="mt-1 text-[15px] text-ink-3">{{ dateLine }}</p>
                    </header>

                    <div v-if="!fresh && !onVisual" class="grid grid-cols-3 gap-3">
                        <div v-for="m in bigMetrics" :key="m.k" class="min-w-0">
                            <p class="text-[13px] text-ink-3">{{ m.k }}</p>
                            <p class="whitespace-nowrap font-rounded text-[30px] font-extrabold leading-9 tracking-[-0.035em] tabular-nums text-ink">{{ m.v }}<span v-if="m.u" class="ml-0.5 text-[15px] font-semibold tracking-normal text-ink-3">{{ m.u }}</span></p>
                        </div>
                    </div>

                    <div v-if="miniMetrics.length && !desk" class="grid grid-cols-3 gap-y-4 rounded-card bg-surface p-4">
                        <div v-for="m in miniMetrics" :key="m.k" class="min-w-0">
                            <p class="text-[13px] text-ink-3">{{ m.k }}</p>
                            <p class="whitespace-nowrap font-rounded text-[20px] font-bold tracking-[-0.02em] tabular-nums text-ink">{{ m.v }}<span v-if="m.u" class="ml-0.5 text-[13px] font-semibold tracking-normal text-ink-3">{{ m.u }}</span></p>
                        </div>
                    </div>

                    <!--
                        Zone3 schätzt keine FTP, aber eine Fahrt kann belegen, dass
                        die eingetragene zu niedrig ist. Übernehmen geht im Profil,
                        wo der Wert steht.
                    -->
                    <div v-if="ftpHint" class="rounded-card bg-warn-soft p-4 text-[15px] text-warn-ink">
                        <p class="font-semibold">Diese Fahrt lag über deiner FTP</p>
                        <p class="mt-1 text-[13px] text-ink-2">
                            Sie spricht für mindestens <span class="font-semibold tabular-nums">{{ ftpHint.estimate }} W</span><template v-if="ftpHint.current">, eingetragen sind {{ ftpHint.current }} W</template>.
                            Mit einer zu niedrigen FTP fallen die Radintervalle zu leicht aus.
                        </p>
                        <Link :href="route('more.bike', { feld: 'ftp' })" class="mt-2 inline-block text-[13px] font-semibold text-accent active:opacity-60">
                            FTP anpassen
                        </Link>
                    </div>

                    <BrickCard v-if="brick" :brick="brick" :current="activity.id" />

                    <!-- ── Coach ──────────────────────────────────── -->
                    <section v-if="linkedSession?.coach_review && !desk">
                        <SectionHeader title="Coach" />
                        <div class="rounded-card bg-surface p-4">
                            <p class="whitespace-pre-line text-[17px] leading-[25px] text-ink">{{ linkedSession.coach_review }}</p>
                            <p v-if="reviewedAt" class="mt-2.5 text-[13px] text-ink-3">Zone3 Coach · {{ reviewedAt }}</p>
                        </div>
                    </section>

                    <!-- ── Soll und Ist (Mockup 25.11.2026) ─────────── -->
                    <section v-if="execution && !fresh">
                        <SectionHeader title="Soll und Ist">
                            <template #action>
                                <button type="button" class="text-[15px] text-accent active:opacity-60" :aria-expanded="showHow" @click="showHow = !showHow">Wie gerechnet?</button>
                            </template>
                        </SectionHeader>
                        <div class="rounded-card bg-surface p-4">
                            <div class="flex items-baseline gap-3">
                                <p class="font-rounded text-[44px] font-extrabold leading-none tabular-nums tracking-[-0.03em] text-ink">{{ execution.score }}</p>
                                <div class="min-w-0">
                                    <p class="text-[13px] font-semibold" :class="scoreTone(execution.score)">Umsetzung · von 100</p>
                                    <p class="text-[15px] leading-snug text-ink-2">{{ execution.sentence }}</p>
                                </div>
                            </div>

                            <div class="mt-4 space-y-2">
                                <div class="grid grid-cols-[64px_minmax(0,1fr)] items-end gap-3">
                                    <span class="text-[13px] text-ink-3">geplant</span>
                                    <StepProfile :parts="execution.planned" :total="execution.total" :height="26" class="opacity-40" label="Ablauf geplant" />
                                </div>
                                <div class="grid grid-cols-[64px_minmax(0,1fr)] items-end gap-3">
                                    <span class="text-[13px] font-semibold text-ink">{{ execution.method === 'ride' ? 'gefahren' : 'gelaufen' }}</span>
                                    <StepProfile :parts="execution.actual" :total="execution.total" :height="26" :label="execution.method === 'ride' ? 'Ablauf gefahren' : 'Ablauf gelaufen'" />
                                </div>
                            </div>

                            <p v-if="showHow && execution.method === 'ride'" class="mt-4 rounded-[12px] bg-surface-2 p-3 text-[13px] leading-snug text-ink-2">
                                Zone3 Ride vergleicht je Abschnitt deine mittlere Leistung mit dem Ziel. Im Bereich (mindestens 3 % um das Ziel) ist ein Block 100.
                                Darunter kostet jedes Prozent 5 Punkte, darüber sind die ersten 5 % frei, danach kostet jedes Prozent 2,5 Punkte.
                                Was kürzer war als geplant, zählt anteilig. Die Blöcke zählen nach ihrer Dauer, Ein- und Ausfahren ein Fünftel,
                                und nur, wenn sie deutlich zu hart waren.
                            </p>
                            <p v-else-if="showHow" class="mt-4 rounded-[12px] bg-surface-2 p-3 text-[13px] leading-snug text-ink-2">
                                Jede Runde der Uhr gehört zu einem Abschnitt des Plans. Im Pace-Bereich ist ein Block 100, jede Sekunde daneben kostet 8 Punkte,
                                und was kürzer war als geplant, zählt anteilig. Die Blöcke zählen nach ihrer Dauer, Ein- und Auslaufen ein Fünftel —
                                und nur, wenn sie mehr als 10 s zu schnell waren.
                                <template v-if="execution.method === 'stream'">
                                    Deine Uhr hatte keine Runde je Abschnitt (etwa Autolap je Kilometer). Darum sind die Abschnitte
                                    der Reihe nach auf die Messpunkte gelegt, nach ihrer Strecke oder Zeit.
                                </template>
                            </p>
                            <p v-else-if="execution.method === 'stream'" class="mt-3 text-[13px] text-ink-3">Abschnitte nach Plan auf die Messpunkte gelegt.</p>
                        </div>

                        <ul class="mt-2 divide-y divide-line rounded-card bg-surface">
                            <li v-for="b in execution.blocks" :key="b.n" class="px-4 py-3">
                                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-3">
                                    <p class="truncate text-[17px] text-ink">
                                        <span class="tabular-nums text-ink-3">{{ b.n }}</span>
                                        {{ b.label || 'Block' }}
                                        <span v-if="b.status !== 'ok'" class="text-[13px] text-ink-3">· {{ (execution.method === 'ride' ? RIDE_BLOCK_STATUS : BLOCK_STATUS)[b.status] }}</span>
                                    </p>
                                    <p class="text-[17px] font-bold tabular-nums" :class="scoreTone(b.score)">{{ b.score }}</p>
                                </div>
                                <span class="mt-1.5 block h-[6px] overflow-hidden rounded-full bg-surface-2">
                                    <span class="block h-full rounded-full" :class="ZONE_BAR_BG[b.zone] || 'bg-success'" :style="{ width: Math.max(4, b.score) + '%' }" />
                                </span>
                                <p class="mt-1.5 text-[13px] tabular-nums text-ink-3">
                                    Soll {{ [b.planned_amount, b.target].filter(Boolean).join(' · ') || '—' }}
                                    · Ist {{ [b.actual_amount, b.actual].filter(Boolean).join(' · ') }}<template v-if="b.hr"> · {{ b.hr }} bpm</template>
                                </p>
                            </li>
                        </ul>
                        <p v-if="execution.easy" class="mt-2 px-4 text-[13px] text-ink-3">{{ execution.easy }}</p>
                    </section>

                    <!-- ── Verlauf (Etappe 4) ─────────────────────── -->
                    <section v-if="chart && !desk">
                        <SectionHeader title="Verlauf">
                            <template v-if="comparison" #action>
                                <span class="text-[13px] text-ink-3">gestrichelt: {{ comparison.date }}</span>
                            </template>
                        </SectionHeader>
                        <ActivityChart :chart="chart" :windows="execution?.windows" :power-windows="powerWindows" :comparison="comparison" />
                    </section>

                    <!-- ── Kraft: geplant gegen gemacht ──────────── -->
                    <section v-if="strength?.comparison">
                        <SectionHeader title="Plan">
                            <template #action><span class="text-[13px] tabular-nums text-ink-3">{{ strength.comparison.done_count }} von {{ strength.comparison.planned_count }} wie geplant</span></template>
                        </SectionHeader>
                        <ul class="divide-y divide-line rounded-card bg-surface">
                            <li v-for="row in strength.comparison.rows" :key="row.key || row.label" class="flex items-center gap-3 px-4 py-3">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-[15px] font-bold" :class="STATUS[row.status].cls" :aria-label="STATUS[row.status].text">{{ STATUS[row.status].icon }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[17px] text-ink">{{ row.label }}</p>
                                    <p class="text-[13px] tabular-nums text-ink-3">Geplant {{ row.planned }}<template v-if="row.done"> · gemacht {{ row.done }}</template></p>
                                </div>
                            </li>
                            <li v-for="ex in strength.comparison.extra" :key="'x' + ex.label" class="flex items-center gap-3 px-4 py-3">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[15px] font-bold text-accent-ink" aria-label="zusätzlich">+</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[17px] text-ink">{{ ex.label }}</p>
                                    <p class="text-[13px] tabular-nums text-ink-3">Zusätzlich · {{ ex.done }}</p>
                                </div>
                            </li>
                        </ul>
                        <p v-if="strength.comparison.unknown_sets" class="mt-2 px-4 text-[13px] text-ink-3">
                            {{ strength.comparison.unknown_sets }} {{ strength.comparison.unknown_sets === 1 ? 'Satz' : 'Sätze' }} ohne Übung auf der Uhr — nicht zugeordnet.
                        </p>
                    </section>

                    <!-- ── Kraft: Übungen ─────────────────────────── -->
                    <section v-if="strength">
                        <SectionHeader title="Übungen">
                            <template #action>
                                <AppButton v-if="strength.sets?.length" variant="plain" @click="editingSets = true">Bearbeiten</AppButton>
                            </template>
                        </SectionHeader>
                        <ul class="divide-y divide-line rounded-card bg-surface">
                            <li v-for="(ex, i) in strength.exercises" :key="i">
                                <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left active:bg-surface-2"
                                    :aria-expanded="openExercise === i" @click="toggleExercise(i)">
                                    <span class="flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-[10px]" :class="ex.image_url ? 'bg-white' : 'bg-surface-2'">
                                        <img v-if="ex.image_url" :src="ex.image_url" :alt="''" loading="lazy" class="h-full w-full object-contain" />
                                        <svg v-else class="h-5 w-5 text-ink-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M6.5 6.5v11M17.5 6.5v11M3 9.5v5M21 9.5v5M6.5 12h11" /></svg>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-[17px]" :class="ex.known ? 'text-ink' : 'text-ink-3'">{{ ex.label }}</span>
                                        <span class="block text-[13px] tabular-nums text-ink-3">{{ exerciseSummary(ex) }}</span>
                                    </span>
                                    <svg class="h-4 w-4 shrink-0 text-ink-3 transition-transform duration-200 ease-in-out-strong" :class="openExercise === i ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                                </button>
                                <ol v-if="openExercise === i" class="space-y-1 px-4 pb-3 pl-[72px] text-[15px] tabular-nums text-ink-2">
                                    <li v-for="(set, j) in ex.detail" :key="j">Satz {{ j + 1 }} · {{ setLine(set) }}</li>
                                </ol>
                            </li>
                        </ul>
                    </section>

                    <p v-if="strength?.edited" class="-mt-1 px-4 text-[13px] text-ink-3">Von dir bearbeitet. Die Uhr überschreibt die Sätze nicht mehr.</p>
                    <StrengthSetsEditor v-if="strength?.sets?.length" :show="editingSets" :activity-id="activity.id" :sets="strength.sets"
                        :equipment="strengthEquipment || []" :groups="exerciseGroups || {}" @close="editingSets = false" />

                    <!-- ── Kraft: Muskeln ─────────────────────────── -->
                    <section v-if="strength && Object.keys(strength.muscles || {}).length">
                        <SectionHeader title="Muskeln" />
                        <div class="rounded-card bg-surface p-4">
                            <MuscleMap :load="strength.muscles" :labels="muscleLabels || {}" />
                        </div>
                    </section>

                    <!-- ── Runden ─────────────────────────────────── -->
                    <section v-if="hasLaps && !fresh">
                        <SectionHeader title="Runden">
                            <template #action><span class="text-[13px] text-ink-3">{{ zoneShare ? 'nach Zone' : (lapsByPower ? 'Watt' : isCycling ? 'km/h' : 'Pace') }}</span></template>
                        </SectionHeader>
                        <div class="space-y-1 rounded-card bg-surface p-3">
                            <button v-for="(r, i) in lapRows" :key="i" type="button"
                                class="grid w-full grid-cols-[28px_1fr_56px] items-center gap-2.5 rounded-[8px] px-1 py-[3px] text-left transition-colors"
                                :class="activeLap === i ? 'bg-surface-2' : ''"
                                :aria-label="`Runde ${r.n}: ${r.distance} km in ${r.time}, ${r.value}`"
                                :aria-pressed="pickedLap === i"
                                @mouseenter="setActiveLap(i)" @mouseleave="clearActiveLap" @click="toggleActiveLap(i)">
                                <span class="text-[13px] tabular-nums text-ink-3">{{ r.n }}</span>
                                <span class="block h-[18px]">
                                    <span class="block h-full rounded-[5px] transition-opacity" :class="[r.bar, activeLap !== null && activeLap !== i ? 'opacity-30' : '']" :style="{ width: r.width + '%' }" />
                                </span>
                                <span class="text-right text-[15px] font-bold tabular-nums text-ink">{{ r.value }}</span>
                            </button>
                            <p v-if="activeLap !== null && lapRows[activeLap]" class="px-1 pt-2 text-[13px] tabular-nums text-ink-3">
                                Runde {{ lapRows[activeLap].n }} · {{ lapRows[activeLap].distance }} km · {{ lapRows[activeLap].time }}<template v-if="lapRows[activeLap].hr"> · {{ lapRows[activeLap].hr }} bpm</template>
                            </p>
                        </div>
                    </section>

                    <!-- ── Zonen ──────────────────────────────────── -->
                    <section v-if="zoneShare && !fresh">
                        <SectionHeader title="Zonen" />
                        <div class="rounded-card bg-surface p-4">
                            <div class="flex h-3.5 gap-[2px] overflow-hidden rounded-full" aria-hidden="true">
                                <i v-for="z in zoneShare.filter(z => z.pct > 0)" :key="z.key" class="block" :class="z.bg" :style="{ flex: z.pct }" />
                            </div>
                            <div class="mt-2.5 grid grid-cols-5 text-center text-[13px] text-ink-3">
                                <span v-for="z in zoneShare" :key="z.key">{{ z.label }}<br><b class="font-semibold tabular-nums text-ink">{{ z.pct }} %</b></span>
                            </div>
                        </div>
                    </section>

                    <!-- ── Beschreibung ───────────────────────────── -->
                    <section v-if="activity.description">
                        <SectionHeader title="Notiz" />
                        <p class="whitespace-pre-wrap rounded-card bg-surface p-4 text-[17px] leading-[25px] text-ink-2">{{ activity.description }}</p>
                    </section>

                    <!-- ── Bewerten ───────────────────────────────── -->
                    <section v-if="linkedSession">
                        <SectionHeader title="Wie war's?">
                            <template #action>
                                <Transition enter-active-class="transition duration-200" enter-from-class="opacity-0" leave-to-class="opacity-0">
                                    <span v-if="ratingSaved" class="text-[13px] font-semibold text-success">Gespeichert</span>
                                </Transition>
                            </template>
                        </SectionHeader>
                        <div class="rounded-card bg-surface p-4">
                            <div class="flex items-center gap-1">
                                <button v-for="star in 5" :key="star" type="button"
                                    :aria-label="`${star} von 5`" :aria-pressed="star <= ratingValue"
                                    class="flex h-11 w-11 items-center justify-center rounded-full transition-transform active:scale-90"
                                    :class="star <= ratingValue ? 'text-warn' : 'text-surface-3'"
                                    @click="ratingValue = ratingValue === star ? 0 : star">
                                    <svg class="h-7 w-7" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 2.6 2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.5 6.1 20.6l1.2-6.5L2.5 9.5l6.6-.9Z" /></svg>
                                </button>
                                <span class="ml-2 text-[15px] text-ink-3">{{ ['', 'Sehr schwer', 'Schwer', 'Okay', 'Gut', 'Top'][ratingValue] }}</span>
                            </div>

                            <p class="mb-2 mt-4 text-[13px] text-ink-3">Gefühlte Belastung (1–10)</p>
                            <div class="grid grid-cols-10 gap-1">
                                <button v-for="rpe in 10" :key="rpe" type="button"
                                    class="h-10 rounded-[10px] text-[15px] font-semibold tabular-nums transition active:scale-95"
                                    :class="rpe === effortValue ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                                    @click="effortValue = effortValue === rpe ? 0 : rpe">{{ rpe }}</button>
                            </div>

                            <label for="feeling-notes" class="sr-only">Notiz</label>
                            <textarea id="feeling-notes" v-model="feelingNotes" rows="2"
                                placeholder="Was lief gut, was nicht? (optional)"
                                class="z-input mt-4 resize-none" />

                            <p v-if="ratingError" class="z-error">{{ ratingError }}</p>

                            <AppButton block class="mt-3" :loading="ratingSaving"
                                :disabled="!ratingValue && !effortValue && !feelingNotes" @click="saveRating">
                                Sichern
                            </AppButton>
                        </div>
                    </section>

                    <!-- ── Mit einer Einheit verbinden ────────────── -->
                    <section v-if="linkable.length">
                        <SectionHeader title="Mit Einheit verbinden" />
                        <p class="mb-2 px-1 text-[13px] text-ink-3">Gehört dieser Lauf zu einer geplanten Einheit? Tippe sie an.</p>
                        <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                            <button v-for="s in linkable" :key="s.id" type="button"
                                class="flex min-h-[44px] w-full items-center gap-3 px-4 py-3 text-left transition-colors active:bg-surface-2"
                                @click="linkTarget = s">
                                <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="sessionType(s.type).dot" aria-hidden="true" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">{{ s.title }}</span>
                                    <span class="block text-[13px] text-ink-3"><template v-for="(part, i) in linkLine(s)" :key="i"><span class="whitespace-nowrap">{{ part }}{{ i < linkLine(s).length - 1 ? ' ·' : '' }}</span>{{ ' ' }}</template></span>
                                </span>
                                <span class="shrink-0 text-[15px] text-accent">Verbinden</span>
                            </button>
                        </div>
                    </section>

                    <!-- ── Herkunft und Löschen ───────────────────── -->
                    <section class="space-y-3">
                        <div v-if="activity.strava_id || activity.garmin_activity_id || activity.coros_label_id || activity.from_polar || activity.from_whoop || activity.from_suunto || activity.intervals_activity_id || activity.from_rouvy" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                            <a v-if="activity.strava_id" :href="`https://www.strava.com/activities/${activity.strava_id}`" target="_blank" rel="noopener noreferrer"
                                class="flex min-h-[44px] items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-[#FC4C02] text-white">
                                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M15.387 17.944l-2.089-4.116h-3.065L15.387 24l5.15-10.172h-3.066m-7.008-5.599l2.836 5.598h4.172L10.463 0l-7 13.828h4.169"/></svg>
                                </span>
                                <span class="flex-1 text-[17px] text-ink">Auf Strava ansehen</span>
                                <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                            </a>
                            <!-- Garmin verlangt die Herkunftsangabe. -->
                            <a v-if="activity.garmin_activity_id" :href="`https://connect.garmin.com/modern/activity/${activity.garmin_activity_id}`" target="_blank" rel="noopener noreferrer"
                                class="flex min-h-[44px] items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                                <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-ink text-canvas">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><circle cx="12" cy="12" r="7" /><path stroke-linecap="round" d="M12 9v3l2 1.5" /></svg>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">In Garmin Connect ansehen</span>
                                    <span v-if="activity.device_name && activity.device_name !== 'unknown'" class="block text-[13px] text-ink-3">Aufgezeichnet mit {{ activity.device_name }}</span>
                                </span>
                                <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                            </a>
                            <!-- COROS verlangt die Herkunftsangabe samt Uhr. Einen Link in die COROS-App gibt es nicht. -->
                            <div v-if="activity.coros_label_id" class="flex min-h-[44px] items-center gap-3 px-4 py-3">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center gap-2 text-[17px] text-ink">Daten von <PartnerLogo brand="coros" :height="15" /></span>
                                    <span v-if="activity.device_name" class="block text-[13px] text-ink-3">Aufgezeichnet mit {{ activity.device_name }}</span>
                                </span>
                            </div>
                            <!-- Polar verlangt die Herkunftsangabe, auch für Abgeleitetes (Vertrag §3.1.5). -->
                            <div v-if="activity.from_polar" class="flex min-h-[44px] items-center gap-3 px-4 py-3">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center gap-2 text-[17px] text-ink">Daten von <PartnerLogo brand="polar" :height="13" /></span>
                                    <span v-if="activity.device_name" class="block text-[13px] text-ink-3">Aufgezeichnet mit {{ activity.device_name }}</span>
                                </span>
                            </div>
                            <a v-if="activity.intervals_activity_id" :href="`https://intervals.icu/activities/${activity.intervals_activity_id}`" target="_blank" rel="noopener noreferrer"
                                class="flex min-h-[44px] items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                                <PartnerLogo brand="intervals" :height="30" alt="" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] text-ink">Auf intervals.icu ansehen</span>
                                    <span v-if="activity.device_name" class="block text-[13px] text-ink-3">Aufgezeichnet mit {{ activity.device_name }}</span>
                                </span>
                            </a>
                            <div v-if="activity.from_whoop" class="flex min-h-[44px] items-center gap-3 px-4 py-3">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center gap-2 text-[17px] text-ink">Daten von <PartnerLogo brand="whoop" :height="26" /></span>
                                </span>
                            </div>
                            <div v-if="activity.from_suunto" class="flex min-h-[44px] items-center gap-3 px-4 py-3">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center gap-2 text-[17px] text-ink">Daten von <PartnerLogo brand="suunto" :height="14" /></span>
                                    <span v-if="activity.device_name" class="block text-[13px] text-ink-3">Aufgezeichnet mit {{ activity.device_name }}</span>
                                </span>
                            </div>
                            <div v-if="activity.from_rouvy" class="flex min-h-[44px] items-center gap-3 px-4 py-3">
                                <span class="min-w-0 flex-1">
                                    <span class="flex min-h-[24px] items-center gap-2 text-[17px] text-ink">Daten von <PartnerLogo brand="rouvy" :height="11" /></span>
                                </span>
                            </div>
                        </div>

                        <div v-if="activity.ride_fit_url" class="overflow-hidden rounded-card bg-surface">
                            <a :href="activity.ride_fit_url" download data-ride-fit @click="fitFile.open($event, activity.ride_fit_url)"
                                class="flex min-h-[44px] w-full items-center gap-3 px-4 py-3 transition-colors active:bg-surface-2">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] font-semibold text-accent">{{ fitFile.state.busy ? 'Datei wird geholt …' : fitFile.state.ready ? 'Datei ist bereit: jetzt sichern' : 'FIT-Datei laden' }}</span>
                                    <span v-if="fitFile.state.error" class="block text-[13px] font-semibold text-danger" role="alert">{{ fitFile.state.error }}</span>
                                    <span class="block text-[13px] leading-snug text-ink-3">Für Garmin Connect und andere Trainings-Apps: dort unter „Daten importieren“ hochladen.</span>
                                </span>
                            </a>
                        </div>

                        <p v-if="deleteError" class="z-error text-center">{{ deleteError }}</p>
                        <div class="overflow-hidden rounded-card bg-surface">
                            <button type="button" class="flex min-h-[44px] w-full items-center px-4 py-3 text-left text-[17px] text-danger transition-colors active:bg-surface-2"
                                @click="confirmDelete = true">
                                Aktivität löschen
                            </button>
                        </div>
                    </section>
                </div>
            </div>

            <ConfirmSheet
                :show="confirmDelete"
                title="Aktivität löschen?"
                :message="deleteMessage"
                confirm-label="Löschen"
                :loading="deleting"
                @confirm="destroyActivity"
                @close="confirmDelete = false"
            />
        </div>
        <ConfirmSheet
            :show="!!linkTarget"
            title="Mit Einheit verbinden?"
            :message="linkMessage"
            confirm-label="Verbinden"
            tone="primary"
            :loading="linking"
            @confirm="linkSession"
            @close="linkTarget = null"
        />
        <ShareRunSheet :show="shareOpen" :data="shareData" :execution="execution" :crew-post="crewPost"
            @close="shareOpen = false" @crew="shareOpen = false; crewShareOpen = true" />
        <ShareSessionSheet v-if="linkedSession" :show="crewShareOpen" :session-id="linkedSession.id" @close="crewShareOpen = false" />
    </AuthenticatedLayout>
</template>

<style>
/* Mutiges Design am Telefon (Vorschau): die übrigen Karten der Seite nehmen
   die runderen Ecken der neuen Blöcke an. */
.activity-bold .rounded-card { border-radius: 24px; }
</style>
