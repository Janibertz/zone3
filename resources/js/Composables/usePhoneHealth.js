import { ref } from 'vue';
import axios from 'axios';
import { isAndroidApp, isIosApp, nativePlugin } from '@/Composables/useNativeApp';

/**
 * Die Gesundheitsdaten des Telefons: Apple Health in der iOS-App
 * (08.11.2026) und Health Connect in der Android-App (08.12.2026), beide über
 * dasselbe Plugin (@capgo/capacitor-health, JS-Name „Health“).
 *
 * Gelesen wird, was Jan freigegeben hat (08.11.2026, „Watch-Läufe +
 * Erholung“; für Health Connect dasselbe, 08.12.2026): Schlafdauer, HRV,
 * Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz — und die Trainings mit
 * Herzfrequenz und Strecke. Kein Gewicht, keine Schritte, keine Kalorien,
 * nie Zyklusdaten; jede weitere Art steht im Dialog und schreckt ab.
 *
 * HealthKit verrät nie, ob Lesen erlaubt wurde (Datenschutz): eine
 * Ablehnung sieht aus wie „keine Daten“. Deshalb merkt sich die Seite dort
 * nur, dass gefragt wurde, und liest dann einfach. Health Connect sagt, was
 * erlaubt ist; dort gilt, was es sagt.
 */
export const APPLE_HEALTH_TYPES = [
    'sleep', 'heartRateVariability', 'restingHeartRate', 'vo2Max',
    'oxygenSaturation', 'respiratoryRate',
    'workouts', 'heartRate', 'distance',
];

/**
 * Health Connect: dieselben Arten. Im Manifest stehen genau ihre
 * READ-Berechtigungen (android/app/src/main/AndroidManifest.xml); eine Art
 * hier ohne Eintrag dort ließe den Dialog jedes Mal neu aufgehen.
 */
export const HEALTH_CONNECT_TYPES = APPLE_HEALTH_TYPES;

/** Je Plattform, was sich unterscheidet. */
export const PLATFORMS = {
    apple: {
        label: 'Apple Health',
        types: APPLE_HEALTH_TYPES,
        // Mit jeder neuen Art eine neue Fassung: iOS fragt nur nach Arten, über die
        // noch nicht entschieden ist, und die Karte soll dann wieder „Freigeben“ zeigen.
        askedKey: 'apple_health_asked_v2',
        syncKey: 'apple_health_sent_at',
        // Rückblick der Trainings: einmal je Gerät 90 Tage, auch für Konten, die vor
        // dem 29.11.2026 nur 42 Tage bekommen haben. Erst gesetzt, wenn alles ankam.
        backfillKey: 'apple_health_workouts_back_v90',
        backfillDays: 90,
        metricsDays: 30,
        routes: { metrics: 'apple-health.metrics', workouts: 'apple-health.workouts' },
        state: 'appleHealth',
    },
    connect: {
        label: 'Health Connect',
        types: HEALTH_CONNECT_TYPES,
        askedKey: 'health_connect_asked_v1',
        syncKey: 'health_connect_sent_at',
        // Health Connect gibt ohne READ_HEALTH_DATA_HISTORY nur 30 Tage heraus
        // (Jan, 08.12.2026: erst einmal ohne). Mehr zu fragen bringt nichts.
        backfillKey: 'health_connect_workouts_back_v30',
        backfillDays: 30,
        metricsDays: 30,
        routes: { metrics: 'health-connect.metrics', workouts: 'health-connect.workouts' },
        state: 'healthConnect',
    },
};

/** Die Plattform dieses Geräts, null im Browser. */
export function phonePlatform() {
    if (isIosApp()) return 'apple';
    if (isAndroidApp()) return 'connect';
    return null;
}

// Der Server nimmt höchstens 120 Trainings je Anfrage; mit Messpunkten sind
// 25 je Anfrage eine handliche Grösse.
const WORKOUT_CHUNK = 25;

/** Schlafphasen, die als Schlaf zählen; „im Bett“ und „wach“ nicht. */
const ASLEEP = new Set(['asleep', 'rem', 'deep', 'light']);

function localDate(iso) {
    const d = new Date(iso);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

/**
 * Schlaf je Nacht in Minuten, dem Tag des Aufwachens zugeordnet (wie bei
 * Garmin). iPhone und Watch schreiben oft beide — die Abschnitte werden
 * deshalb vereinigt statt addiert, sonst zählte eine Nacht doppelt.
 *
 * Health Connect liefert eine Schlafsitzung ohne Phasen (`hasStageData`
 * false), wenn die App keine schreibt; dann zählt die ganze Sitzung.
 */
export function sleepMinutesByDay(samples) {
    const byDay = {};
    for (const s of samples) {
        const segments = s.stages?.length
            ? s.stages.filter((st) => ASLEEP.has(st.stage)).map((st) => [st.startDate, st.endDate])
            : (ASLEEP.has(s.sleepState) || s.hasStageData === false ? [[s.startDate, s.endDate]] : []);
        for (const [start, end] of segments) {
            const a = Date.parse(start);
            const b = Date.parse(end);
            if (!(b > a)) continue;
            (byDay[localDate(end)] ??= []).push([a, b]);
        }
    }

    const out = {};
    for (const [day, ranges] of Object.entries(byDay)) {
        ranges.sort((x, y) => x[0] - y[0]);
        let total = 0;
        let [curA, curB] = ranges[0];
        for (const [a, b] of ranges.slice(1)) {
            if (a <= curB) { curB = Math.max(curB, b); continue; }
            total += curB - curA;
            [curA, curB] = [a, b];
        }
        total += curB - curA;
        out[day] = Math.round(total / 60000);
    }
    return out;
}

/** Mittelwert je Tag (HRV, Ruhepuls, Atemfrequenz, Blutsauerstoff). */
export function averageByDay(samples, map = (v) => v) {
    const sums = {};
    for (const s of samples) {
        if (typeof s.value !== 'number' || !(s.value > 0)) continue;
        const day = localDate(s.startDate);
        (sums[day] ??= [0, 0]);
        sums[day][0] += map(s.value);
        sums[day][1] += 1;
    }
    return Object.fromEntries(Object.entries(sums).map(([d, [sum, n]]) => [d, Math.round((sum / n) * 10) / 10]));
}

/** Jüngster Wert je Tag (VO2max kommt höchstens einmal am Tag). */
export function latestByDay(samples) {
    const out = {};
    const at = {};
    for (const s of samples) {
        if (typeof s.value !== 'number' || !(s.value > 0)) continue;
        const day = localDate(s.startDate);
        const t = Date.parse(s.startDate);
        if (at[day] === undefined || t > at[day]) { at[day] = t; out[day] = Math.round(s.value * 10) / 10; }
    }
    return out;
}

/** HealthKit liefert Blutsauerstoff als Anteil (0,97), Zone3 rechnet in Prozent. */
export const asPercent = (v) => (v <= 1.5 ? v * 100 : v);

/** Tageszeilen, neueste zuerst: {date, sleep_min, hrv_ms, resting_hr, vo2max, spo2, respiration}. */
export function combineDays({ sleep = {}, hrv = {}, resting = {}, vo2 = {}, spo2 = {}, respiration = {} }) {
    const sources = [sleep, hrv, resting, vo2, spo2, respiration];
    const days = new Set(sources.flatMap((o) => Object.keys(o)));
    return [...days].sort().reverse().map((date) => ({
        date,
        sleep_min: sleep[date] ?? null,
        hrv_ms: hrv[date] ?? null,
        resting_hr: resting[date] ?? null,
        vo2max: vo2[date] ?? null,
        spo2: spo2[date] != null ? Math.round(spo2[date] * 10) / 10 : null,
        respiration: respiration[date] ?? null,
    }));
}

function inWindow(samples, from, to) {
    return samples.filter((s) => {
        const t = Date.parse(s.startDate);
        return t >= from && t < to;
    });
}

function hrStats(samples) {
    const values = samples.map((s) => s.value).filter((v) => typeof v === 'number' && v > 0);
    if (!values.length) return { avg: null, max: null };
    return {
        avg: Math.round((values.reduce((a, b) => a + b, 0) / values.length) * 10) / 10,
        max: Math.round(Math.max(...values)),
    };
}

/**
 * Strecke als Zeitreihe [Sekunden ab Start, Meter gesamt] aus den
 * Streckenabschnitten der Watch — daraus rechnet der Server die Bestzeiten.
 * Höchstens `max` Punkte, der letzte bleibt immer.
 */
export function distanceStream(samples, startMs, max = 2000) {
    const sorted = [...samples].sort((a, b) => Date.parse(a.endDate) - Date.parse(b.endDate));
    const points = [[0, 0]];
    let total = 0;
    for (const s of sorted) {
        if (typeof s.value !== 'number' || !(s.value > 0)) continue;
        total += s.value;
        points.push([Math.round((Date.parse(s.endDate) - startMs) / 1000), Math.round(total * 10) / 10]);
    }
    if (points.length <= max) return points.length > 1 ? points : [];
    const step = Math.ceil(points.length / max);
    const kept = points.filter((_, i) => i % step === 0);
    if (kept[kept.length - 1] !== points[points.length - 1]) kept.push(points[points.length - 1]);
    return kept;
}

/**
 * Die Streckenwerte des Geräts, das das Training aufgezeichnet hat.
 *
 * iPhone und Watch schreiben während eines Laufs beide Distanz nach Apple
 * Health. Zusammengezählt war die Strecke doppelt so lang und ein Lauf in
 * 7:27/km enthielt rechnerisch 5 km in 18:35 — die falsche Bestzeit hob den
 * VDOT auf 54 (Saskia, 03.12.2026). Darum nur eine Quelle: die des Trainings,
 * sonst die, deren Summe der Trainingsstrecke am nächsten kommt.
 */
export function distanceSamplesFor(w, samples) {
    const groups = new Map();
    for (const s of samples) {
        const key = s.sourceId ?? s.sourceName ?? '';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(s);
    }
    if (groups.size <= 1) return samples;

    const own = w.sourceId ?? w.sourceName;
    if (own != null && groups.has(own)) return groups.get(own);

    const sum = (list) => list.reduce((t, s) => t + (s.value > 0 ? s.value : 0), 0);
    const ranked = [...groups.values()];
    const target = w.totalDistance > 0 ? w.totalDistance : null;
    ranked.sort((a, b) => (target != null
        ? Math.abs(sum(a) - target) - Math.abs(sum(b) - target)
        : sum(b) - sum(a)));
    return ranked[0];
}

/**
 * Health Connect nennt als Quelle das Paket der App, die das Training
 * geschrieben hat. Bekannte Pakete bekommen ihren Namen, unbekannte keinen —
 * „Aufgezeichnet mit com.example.app“ hilft niemandem.
 */
const ANDROID_APPS = {
    'com.sec.android.app.shealth': 'Samsung Health',
    'com.google.android.apps.fitness': 'Google Fit',
    'com.fitbit.FitbitMobile': 'Fitbit',
    'com.google.android.apps.healthdata': 'Health Connect',
    'com.garmin.android.apps.connectmobile': 'Garmin Connect',
    'com.huawei.health': 'Huawei Health',
    'com.mi.health': 'Mi Fitness',
    'com.xiaomi.wearable': 'Mi Fitness',
    'com.coros.coros': 'COROS',
    'com.polar.polarflow': 'Polar Flow',
    'com.suunto.android': 'Suunto',
    'com.stt.android.suunto': 'Suunto',
    'com.withings.wiscale2': 'Withings',
    'com.ouraring.oura': 'Oura',
    'com.whoop.android': 'WHOOP',
    'com.strava': 'Strava',
    'com.zepp.android': 'Zepp',
    'com.huami.watch.hmwatchmanager': 'Zepp',
};

export function sourceLabel(w) {
    const name = w.sourceName ?? null;
    if (name == null || name !== w.sourceId) return name;
    return ANDROID_APPS[name] ?? null;
}

/**
 * Ein Training, so wie `POST /health/apple|connect/workouts` es erwartet:
 * Summen, Herzfrequenz, Runden (aus den Rundenmarken der Apple Watch; Health
 * Connect kennt keine) und für Läufe die Streckenreihe.
 */
export function workoutPayload(w, heartRate = [], distance = []) {
    const start = Date.parse(w.startDate);
    const end = Date.parse(w.endDate);
    const hr = hrStats(inWindow(heartRate, start, end));
    const isRun = ['running', 'runningTreadmill', 'trackAndField'].includes(w.workoutType);
    distance = distanceSamplesFor(w, inWindow(distance, start - 1000, end + 1000));

    const laps = (w.workoutEvents ?? [])
        .filter((e) => e.type === 'lap' && e.durationSeconds > 0)
        .map((e) => {
            const from = Date.parse(e.date);
            const to = from + e.durationSeconds * 1000;
            const lapHr = hrStats(inWindow(heartRate, from, to));
            const lapDistance = e.distanceMeters
                ?? inWindow(distance, from, to).reduce((sum, s) => sum + (s.value > 0 ? s.value : 0), 0);
            return {
                duration_s: Math.round(e.durationSeconds),
                distance_m: lapDistance ? Math.round(lapDistance * 10) / 10 : null,
                avg_hr: lapHr.avg,
                max_hr: lapHr.max,
            };
        });

    // Health Connect gibt die Gesamtstrecke nur zusammen mit den Kalorien
    // heraus, und die liest Zone3 nicht (Jan). Dann zählt die Strecke der
    // Quelle, die oben ausgewählt wurde — einmal, nicht je Gerät.
    const sampled = distance.reduce((sum, s) => sum + (s.value > 0 ? s.value : 0), 0);
    const total = w.totalDistance > 0 ? w.totalDistance : (sampled > 0 ? Math.round(sampled * 10) / 10 : null);

    return {
        start: new Date(start).toISOString(),
        end: new Date(end).toISOString(),
        type: w.workoutType,
        duration_s: Math.round(w.duration ?? (end - start) / 1000),
        distance_m: total,
        avg_hr: hr.avg,
        max_hr: hr.max,
        source_name: sourceLabel(w),
        laps,
        stream: isRun ? distanceStream(inWindow(distance, start, end + 1000), start) : [],
    };
}

export function usePhoneHealth(key = phonePlatform() ?? 'apple') {
    const cfg = PLATFORMS[key];
    const plugin = nativePlugin('Health');
    const supported = ref(!!plugin);
    const available = ref(false);
    // Warum nicht verfügbar: Health Connect fehlt oder braucht ein Update
    // (Android), sonst null.
    const reason = ref(null);
    const asked = ref(false);
    // Nur Health Connect sagt, welche Arten erlaubt sind; null = unbekannt.
    const granted = ref(null);
    const busy = ref(false);
    const error = ref(null);
    const days = ref([]);

    try { asked.value = !!localStorage.getItem(cfg.askedKey); } catch { /* privat */ }

    async function check() {
        if (!plugin) return false;
        try {
            const res = await plugin.isAvailable();
            available.value = !!res?.available;
            reason.value = res?.available ? null : (res?.reason ?? null);
        } catch {
            available.value = false;
        }
        if (available.value && key === 'connect' && asked.value) {
            try {
                const res = await plugin.checkAuthorization({ read: cfg.types, write: [] });
                granted.value = res?.readAuthorized ?? null;
            } catch { /* unbekannt */ }
        }
        return available.value;
    }

    async function read(dataType, start, end, limit = 5000) {
        try {
            const { samples = [] } = await plugin.readSamples({
                dataType,
                startDate: start.toISOString(),
                endDate: end.toISOString(),
                limit,
                ascending: true,
            });
            return samples;
        } catch {
            // Eine nicht freigegebene oder auf dem Gerät fehlende Art soll
            // die anderen nicht mitreißen.
            return [];
        }
    }

    function dayStart(n) {
        const start = new Date();
        start.setHours(0, 0, 0, 0);
        start.setDate(start.getDate() - (n - 1));
        return start;
    }

    /** Tageswerte der letzten `n` Tage (Schlaf bis heute Morgen), ohne Zustand. */
    async function readDays(n = 7) {
        const end = new Date();
        const start = dayStart(n);
        // Die Nacht zum ersten Tag beginnt am Abend davor.
        const sleepStart = new Date(start.getTime() - 12 * 3600 * 1000);

        const [sleep, hrv, resting, vo2, spo2, respiration] = await Promise.all([
            read('sleep', sleepStart, end),
            read('heartRateVariability', start, end),
            read('restingHeartRate', start, end),
            read('vo2Max', start, end),
            read('oxygenSaturation', start, end, 20000),
            read('respiratoryRate', start, end, 20000),
        ]);

        const startDay = localDate(start.toISOString());
        const sleepDays = Object.fromEntries(Object.entries(sleepMinutesByDay(sleep)).filter(([d]) => d >= startDay));

        return combineDays({
            sleep: sleepDays,
            hrv: averageByDay(hrv),
            resting: averageByDay(resting),
            vo2: latestByDay(vo2),
            spo2: averageByDay(spo2, asPercent),
            respiration: averageByDay(respiration),
        });
    }

    /** Trainings der letzten `n` Tage samt Herzfrequenz und Strecke, als Nutzlast für den Server. */
    async function readWorkouts(n = 3) {
        const end = new Date();
        const start = dayStart(n);
        let workouts = [];
        try {
            ({ workouts = [] } = await plugin.queryWorkouts({
                startDate: start.toISOString(),
                endDate: end.toISOString(),
                limit: 500,
                ascending: true,
            }));
        } catch {
            return [];
        }

        const out = [];
        // Nacheinander: ein Rückblick über sechs Wochen sind sonst hunderte
        // gleichzeitige HealthKit-Abfragen.
        for (const w of workouts) {
            const from = new Date(Date.parse(w.startDate) - 1000);
            const to = new Date(Date.parse(w.endDate) + 1000);
            const [heartRate, distance] = await Promise.all([
                read('heartRate', from, to, 20000),
                read('distance', from, to, 20000),
            ]);
            out.push(workoutPayload(w, heartRate, distance));
        }
        return out;
    }

    /** Liest die letzten `n` Tage für die Vorschau im Profil. */
    async function load(n = 7) {
        if (!plugin) return [];
        busy.value = true;
        error.value = null;
        try {
            days.value = await readDays(n);
            return days.value;
        } catch (e) {
            error.value = e?.message || `${cfg.label} antwortet nicht.`;
            return [];
        } finally {
            busy.value = false;
        }
    }

    /**
     * Zeigt den Dialog. iOS fragt nur beim ersten Mal, danach entscheiden
     * die Einstellungen; Health Connect fragt erneut, bis zweimal abgelehnt
     * wurde, und sagt, was erlaubt ist.
     */
    async function connect() {
        if (!plugin) return false;
        busy.value = true;
        error.value = null;
        try {
            // Ohne Rückblick über 30 Tage (READ_HEALTH_DATA_HISTORY steht
            // nicht im Manifest, Jan 08.12.2026).
            const res = await plugin.requestAuthorization({ read: cfg.types, write: [], requestHistoryAccess: false });
            try { localStorage.setItem(cfg.askedKey, new Date().toISOString()); } catch { /* privat */ }
            asked.value = true;
            if (key === 'connect') {
                granted.value = res?.readAuthorized ?? [];
                if (!granted.value.length) {
                    error.value = 'Health Connect hat nichts freigegeben. Du kannst es in den Health-Connect-Einstellungen ändern.';
                    return false;
                }
            }
        } catch (e) {
            error.value = e?.message || `${cfg.label} hat die Anfrage abgelehnt.`;
            return false;
        } finally {
            busy.value = false;
        }
        await load();
        return true;
    }

    /** Health Connect: Einstellungen öffnen (Freigaben ändern). */
    async function openSettings() {
        try { await plugin?.openHealthConnectSettings(); } catch { /* alter Build */ }
    }

    return { platform: cfg, supported, available, reason, asked, granted, busy, error, days, check, connect, openSettings, load, readDays, readWorkouts };
}

/** Apple Health (iOS), wie bisher. */
export function useAppleHealth() {
    return usePhoneHealth('apple');
}

/** Health Connect (Android). */
export function useHealthConnect() {
    return usePhoneHealth('connect');
}

/**
 * Schickt Erholungswerte und Trainings an den Server — beim Öffnen und
 * beim Zurückkehren in die App, höchstens alle 15 Minuten. `state` ist
 * `auth.appleHealth` (null = keine Einwilligung → nichts lesen).
 *
 * Beim ersten Mal liest die App weiter zurück: 30 Tage Erholung (für die
 * Grundlinie), 90 Tage Trainings (Bestzeiten, Schwelle, Umfang und VDOT;
 * Jan, 29.11.2026, vorher 42). Danach reichen drei Tage — der Schlaf eines Tages kommt erst
 * nach dem Aufwachen, und die Watch gibt ein Training manchmal später ab.
 */
// Läuft schon ein Abgleich (Öffnen der App und Karte im Profil zugleich),
// wartet der zweite auf ihn statt dieselben Tage noch einmal zu schicken.
const running = {};

export function syncPhoneHealth(key, state, options = {}) {
    if (running[key]) return running[key];
    running[key] = runPhoneHealthSync(key, state, options).finally(() => { running[key] = null; });
    return running[key];
}

export function syncAppleHealth(state, options = {}) {
    return syncPhoneHealth('apple', state, options);
}

export function syncHealthConnect(state, options = {}) {
    return syncPhoneHealth('connect', state, options);
}

async function runPhoneHealthSync(key, state, { force = false } = {}) {
    if (!state || (!state.metrics && !state.workouts)) return null;
    const health = usePhoneHealth(key);
    const cfg = health.platform;
    if (!health.supported.value || !health.asked.value) return null;

    try {
        const last = parseInt(localStorage.getItem(cfg.syncKey) ?? '0', 10);
        if (!force && Date.now() - last < 15 * 60 * 1000) return null;
        localStorage.setItem(cfg.syncKey, String(Date.now()));
    } catch { /* privat */ }

    if (!(await health.check())) return null;

    const result = {};
    if (state.metrics) {
        const days = await health.readDays(state.metrics_synced ? 3 : cfg.metricsDays);
        result.metrics = (await axios.post(route(cfg.routes.metrics), { days })).data;
    }
    if (state.workouts) {
        let backDone = false;
        try { backDone = localStorage.getItem(cfg.backfillKey) === '1'; } catch { /* privat */ }
        const full = !state.workouts_synced || !backDone;
        const workouts = await health.readWorkouts(full ? cfg.backfillDays : 3);
        const outcomes = {};
        // Auch ohne Trainings einmal schicken: der Server merkt sich den Abgleich.
        for (let i = 0; i === 0 || i < workouts.length; i += WORKOUT_CHUNK) {
            const { data } = await axios.post(route(cfg.routes.workouts), { workouts: workouts.slice(i, i + WORKOUT_CHUNK) });
            if (!data?.accepted) { result.workouts = data; return result; }
            for (const [k, v] of Object.entries(data.outcomes ?? {})) outcomes[k] = (outcomes[k] ?? 0) + v;
        }
        result.workouts = { accepted: true, outcomes };
        if (full) {
            try { localStorage.setItem(cfg.backfillKey, '1'); } catch { /* privat */ }
        }
    }
    return result;
}
