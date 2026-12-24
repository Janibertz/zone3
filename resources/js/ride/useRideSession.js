/**
 * Eine Fahrt in Zone3 Ride: Uhr, Zielleistung, Aufzeichnung, Sichern.
 *
 * Zwei Zeiten laufen nebeneinander:
 *   - `wall`    Sekunden seit dem Start, Pausen eingeschlossen. Daran hängen
 *               die Messpunkte und die Runden (so erwartet es der Server).
 *   - `elapsed` gefahrene Sekunden. Daran hängt die Einheit: in einer Pause
 *               bleibt der Abschnitt stehen.
 *
 * Gerechnet wird nach Zeitstempeln, nicht nach gezählten Ticks: ein Tab im
 * Hintergrund drosselt Timer, die Uhr läuft trotzdem richtig weiter.
 */
import { computed, onBeforeUnmount, reactive, ref } from 'vue';
import axios from 'axios';
import { locate, startOf, targetAt, totalSeconds } from './timeline.js';

/** So lange ohne Leistung, dann pausiert die Fahrt von selbst. */
const AUTO_PAUSE_SECONDS = 5;
/** Feinstellung in Schritten von 5 %, zwischen 70 und 130 %. */
const BIAS_STEP = 0.05;
const BIAS_MIN = 0.7;
const BIAS_MAX = 1.3;
/** Der Server nimmt eine Fahrt ab einer Minute an (`RidePlan::MIN_SECONDS`). */
const MIN_SECONDS = 60;
/** Freie Abschnitte (ERG aus): der Widerstand als Steigung, in Schritten von 0,5 %. */
const GRADE_STEP = 0.5;
const GRADE_MIN = -5;
const GRADE_MAX = 12;
/**
 * Rampentest: so lange unter 80 % des Ziels oder unter 40 Umdrehungen, dann
 * ist die Rampe vorbei. Erst nach zwei Stufen, vorher pausiert die Fahrt wie
 * sonst auch.
 */
const RAMP_FAIL_SECONDS = 10;
const RAMP_FAIL_SHARE = 0.8;
const RAMP_FAIL_CADENCE = 40;
const RAMP_GRACE_SECONDS = 120;
/** So lange ohne neuen Wert, dann zeigt die Fahrt keinen Puls mehr (Gurt weg oder verrutscht). */
const HEART_RATE_STALE_MS = 10000;
const BACKUP_EVERY = 15;
const BACKUP_MAX_AGE = 2 * 24 * 3600;

const backupKey = (sessionId) => `zone3-ride-${sessionId}`;

/** Eine Fahrt, die ohne Netz oder mit geschlossenem Tab endete. */
export function readBackup(sessionId) {
    try {
        const raw = JSON.parse(localStorage.getItem(backupKey(sessionId)) ?? 'null');
        if (!raw || !Array.isArray(raw.samples) || raw.samples.length < MIN_SECONDS) return null;
        if (Date.now() / 1000 - raw.started_at > BACKUP_MAX_AGE) return null;

        return raw;
    } catch {
        return null;
    }
}

export function dropBackup(sessionId) {
    try {
        localStorage.removeItem(backupKey(sessionId));
    } catch {
        // privater Modus: nichts zu löschen
    }
}

export function useRideSession({ sessionId, segments, ftp, finishUrl, speed = 1, dryRun = () => false }) {
    const phase = ref('setup'); // setup · riding · paused · saving · done · failed · short
    const pausedBy = ref(null); // hand · auto
    const elapsed = ref(0);
    const wall = ref(0);
    const bias = ref(1);
    const erg = ref(true);
    const grade = ref(0);
    const live = reactive({ power: 0, shown: 0, heartRate: null, cadence: null, speed: 0 });
    const result = ref(null);
    const error = ref('');

    const total = totalSeconds(segments);

    let driver = null;
    let simulated = false;
    let deviceName = null;
    let timer = null;
    let startedAt = 0; // Unix-Sekunden
    let origin = 0; // performance.now() beim Start
    let samples = [];
    let laps = [];
    let lapFrom = 0;
    let lapIndex = 0;
    let sentTarget = null;
    let idle = 0;
    let failing = 0;
    let heartRateAt = 0;
    let bucket = []; // Leistungswerte der laufenden Sekunde
    let recent = []; // letzte drei Sekunden für die Anzeige
    let wakeLock = null;

    const position = computed(() => locate(segments, elapsed.value));
    const segment = computed(() => segments[position.value.index]);
    const next = computed(() => segments[position.value.index + 1] ?? null);
    const target = computed(() => targetAt(segments, elapsed.value, ftp, bias.value));
    /** Hält der Trainer gerade die Leistung? Nicht in freien Abschnitten und nicht mit „ERG aus“. */
    const steering = computed(() => erg.value && !segment.value?.free);

    /** Messwerte des Treibers. */
    function onData(data) {
        if (data.power !== undefined && data.power !== null) {
            live.power = data.power;
            bucket.push(data.power);
        }
        if (data.heartRate !== undefined && data.heartRate !== null) {
            live.heartRate = data.heartRate;
            heartRateAt = performance.now();
        }
        if (data.cadence !== undefined && data.cadence !== null) live.cadence = Math.round(data.cadence);
        if (data.speed !== undefined && data.speed !== null) live.speed = data.speed;
    }

    function sendTarget(force = false) {
        if (!driver) return;

        if (!steering.value) {
            // ERG aus: flache Strecke bzw. die eingestellte Steigung.
            const key = `frei:${grade.value}`;
            if (!force && key === sentTarget) return;
            sentTarget = key;
            driver.release(grade.value);

            return;
        }

        const watts = target.value;
        if (!force && watts === sentTarget) return;
        sentTarget = watts;
        driver.setTargetPower(watts);
    }

    /** Sekunden, die im laufenden Test schon gefahren sind. */
    function intoTest(index) {
        let first = index;
        while (first > 0 && segments[first - 1].test === segments[index].test) first--;

        return elapsed.value - startOf(segments, first);
    }

    /** Der Test ist vorbei (Rampe: es geht nicht mehr): weiter beim Ausfahren. */
    function endTest() {
        if (!['riding', 'paused'].includes(phase.value)) return;
        const here = locate(segments, elapsed.value).index;
        if (!segments[here]?.test) return;

        let after = here;
        while (after < segments.length && segments[after].test) after++;

        failing = 0;
        idle = 0;
        closeLap(wall.value);
        if (after >= segments.length) {
            finish();

            return;
        }
        elapsed.value = startOf(segments, after);
        lapIndex = after;
        if (phase.value === 'paused') resume();
        else sendTarget(true);
    }

    function closeLap(to) {
        if (to > lapFrom) laps.push({ i: segments[lapIndex].i, from: lapFrom, to });
        lapFrom = to;
    }

    /** Eine Sekunde Wanduhr ist vergangen. */
    function step() {
        wall.value += 1;

        const watts = bucket.length ? Math.round(bucket.reduce((a, b) => a + b, 0) / bucket.length) : live.power;
        bucket = [];
        recent = [...recent.slice(-2), watts];
        live.shown = Math.round(recent.reduce((a, b) => a + b, 0) / recent.length);

        // Ein Puls, der nicht mehr kommt, bleibt nicht als alte Zahl stehen.
        if (live.heartRate !== null && performance.now() - heartRateAt > HEART_RATE_STALE_MS) live.heartRate = null;

        if (phase.value === 'paused') {
            // Wer wieder tritt, fährt weiter — nur nach einer Pause von selbst.
            if (pausedBy.value === 'auto' && watts > 0) resume();

            return;
        }

        const here = locate(segments, elapsed.value).index;
        const ramp = segments[here]?.test === 'ramp' && intoTest(here) >= RAMP_GRACE_SECONDS;

        idle = watts > 0 ? 0 : idle + 1;
        // In der Rampe heißt „keine Leistung mehr“ nicht Pause, sondern Ende.
        if (idle >= AUTO_PAUSE_SECONDS && !ramp) {
            pause('auto');

            return;
        }

        samples.push([wall.value - 1, watts, live.heartRate ?? 0, live.cadence ?? 0, Math.round(live.speed * 100) / 100]);
        elapsed.value += 1;

        if (ramp) {
            const slow = live.cadence !== null && live.cadence > 0 && live.cadence < RAMP_FAIL_CADENCE;
            failing = watts < target.value * RAMP_FAIL_SHARE || slow ? failing + 1 : 0;
            if (failing >= RAMP_FAIL_SECONDS) {
                endTest();

                return;
            }
        } else {
            failing = 0;
        }

        const now = locate(segments, elapsed.value);
        if (now.done) {
            closeLap(wall.value);
            finish();

            return;
        }
        if (now.index !== lapIndex) {
            closeLap(wall.value);
            lapIndex = now.index;
        }

        sendTarget();

        if (samples.length % BACKUP_EVERY === 0) backup();
    }

    function tick() {
        const should = Math.floor(((performance.now() - origin) / 1000) * speed);
        // Nach einem langen Schlaf des Tabs nicht tausende Schritte auf einmal.
        let guard = 0;
        while (wall.value < should && guard < 600 && (phase.value === 'riding' || phase.value === 'paused')) {
            step();
            guard++;
        }
    }

    function payload() {
        const open = wall.value > lapFrom && phase.value !== 'done' ? [{ i: segments[lapIndex].i, from: lapFrom, to: wall.value }] : [];

        return { started_at: startedAt, device: deviceName, simulated, samples, laps: [...laps, ...open] };
    }

    function backup() {
        try {
            localStorage.setItem(backupKey(sessionId), JSON.stringify(payload()));
        } catch {
            // voll oder gesperrt: die Fahrt läuft trotzdem weiter
        }
    }

    async function keepAwake() {
        try {
            wakeLock = await navigator.wakeLock?.request('screen');
        } catch {
            wakeLock = null;
        }
    }

    function onVisible() {
        if (document.visibilityState === 'visible' && (phase.value === 'riding' || phase.value === 'paused')) keepAwake();
    }

    function start(withDriver, { simulated: sim = false, device = null } = {}) {
        driver = withDriver;
        simulated = sim;
        deviceName = device;
        startedAt = Math.floor(Date.now() / 1000);
        origin = performance.now();
        samples = [];
        laps = [];
        lapFrom = 0;
        lapIndex = 0;
        idle = 0;
        failing = 0;
        grade.value = 0;
        elapsed.value = 0;
        wall.value = 0;
        phase.value = 'riding';
        sendTarget(true);
        timer = setInterval(tick, 200);
        keepAwake();
        document.addEventListener('visibilitychange', onVisible);
    }

    function pause(by = 'hand') {
        if (phase.value !== 'riding') return;
        phase.value = 'paused';
        pausedBy.value = by;
        backup();
    }

    function resume() {
        if (phase.value !== 'paused') return;
        phase.value = 'riding';
        pausedBy.value = null;
        idle = 0;
        sendTarget(true);
    }

    function nudge(direction) {
        if (!steering.value) {
            // Frei gefahren: schwerer oder leichter über die Steigung.
            grade.value = Math.min(GRADE_MAX, Math.max(GRADE_MIN, Math.round((grade.value + direction * GRADE_STEP) * 10) / 10));
            sendTarget();

            return;
        }
        if (segment.value?.fixed) return;
        bias.value = Math.min(BIAS_MAX, Math.max(BIAS_MIN, Math.round((bias.value + direction * BIAS_STEP) * 100) / 100));
        sendTarget();
    }

    function toggleErg() {
        erg.value = !erg.value;
        sendTarget(true);
    }

    /** Nach einem Abriss hält der Trainer das Ziel nicht mehr: neu senden. */
    const resend = () => sendTarget(true);

    async function upload(data) {
        phase.value = 'saving';
        error.value = '';
        try {
            const res = await axios.post(finishUrl, data);
            result.value = res.data;
            dropBackup(sessionId);
            phase.value = 'done';
        } catch (e) {
            error.value = e.response?.data?.message ?? 'Die Fahrt konnte nicht gespeichert werden. Sie liegt sicher auf diesem Gerät.';
            phase.value = 'failed';
        }
    }

    let pending = null;

    /** Fahrt beenden: am Ende der Einheit von selbst, vorher über „Beenden“. */
    async function finish() {
        if (!['riding', 'paused'].includes(phase.value)) return;
        clearInterval(timer);
        wakeLock?.release?.().catch(() => {});
        document.removeEventListener('visibilitychange', onVisible);

        pending = payload();
        driver?.release();

        if (pending.samples.length < MIN_SECONDS) {
            dropBackup(sessionId);
            phase.value = 'short';

            return;
        }

        // Eine simulierte Fahrt wird in der Produktion nie gespeichert.
        if (dryRun()) {
            dropBackup(sessionId);
            phase.value = 'done';

            return;
        }

        backup();
        await upload(pending);
    }

    const retry = () => pending && upload(pending);

    /** Eine liegengebliebene Fahrt von vorhin nachreichen. */
    const uploadBackup = (data) => {
        pending = data;

        return upload(data);
    };

    onBeforeUnmount(() => {
        clearInterval(timer);
        wakeLock?.release?.().catch(() => {});
        document.removeEventListener('visibilitychange', onVisible);
    });

    return {
        phase, pausedBy, elapsed, wall, bias, erg, grade, steering, live, result, error, total,
        position, segment, next, target,
        onData, start, pause, resume, nudge, toggleErg, resend, finish, endTest, retry, uploadBackup,
    };
}
