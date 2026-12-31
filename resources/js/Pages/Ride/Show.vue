<script setup>
/**
 * Zone3 Ride, Paket R1 „Fahren“ (Jan, 23.12.2026, Mockups „Zone3 Ride“):
 * eine Radeinheit aus dem Plan direkt in Zone3 fahren. Drei Bildschirme im
 * Vollbild ohne App-Hülle: Start (Geräte koppeln), Intervall-Bühne, Fertig.
 *
 * Der Trainer hängt per Web Bluetooth am Browser (Chrome und Edge), in der
 * iOS-App über das Plugin `RideBluetooth` (`nativeBluetooth.js`), und hält
 * im ERG-Modus die Leistung des Abschnitts. Zeitachse und Bewertung kommen
 * vom Server (`RidePlan`, `RideExecution`), die Seite zeichnet und steuert.
 */
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch, watchEffect } from 'vue';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { clock, fmtIf } from '@/Composables/useFormat';
import { floatingWindowAvailable, openFloatingWindow } from '@/ride/floatingWindow';
import { createSimulatorDriver } from '@/ride/simulator';
import { playRideSound, soundForChange, unlockRideSounds, useRideSounds } from '@/ride/sounds';
import { dropBackup, readBackup, useRideSession } from '@/ride/useRideSession';
import { createNativeBluetoothDriver, nativeBluetooth } from '@/ride/nativeBluetooth';
import { createWebBluetoothDriver, isCancelled, knownDevices, webBluetoothAvailable } from '@/ride/webBluetooth';
import { isIosApp } from '@/Composables/useNativeApp';
import { useFitFile } from '@/ride/fitFile';

const fitFile = useFitFile();

const props = defineProps({
    session:   { type: Object, required: true },
    segments:  { type: Array, required: true },
    ftp:       { type: Number, default: null },
    ftpKnown:  { type: Boolean, default: true },
    test:      { type: Object, default: null },
    refusal:   { type: String, default: null },
    // Ein anderes Gerät hat die Einheit schon erledigt: dorthin, wenn hier nichts mehr liegt.
    recorded:  { type: String, default: null },
    coach:     { type: Object, default: null },
    simulator: { type: Object, default: () => ({ allowed: false, saves: false }) },
    urls:      { type: Object, required: true },
});

/** Farbe je Zone: dieselbe Reihenfolge wie die Zonenfarben der App, hier auf Schwarz. */
const ZONE_COLOR = { 1: '#8E8E93', 2: '#30D158', 3: '#0A84FF', 4: '#FF9F0A', 5: '#FF453A' };
const KIND_WORD = { warmup: 'Einfahren', work: 'Belastung', rest: 'Pause', cooldown: 'Ausfahren' };

const query = new URLSearchParams(window.location.search);
const simSpeed = props.simulator.allowed ? Math.min(240, Math.max(1, Number(query.get('speed')) || 1)) : 1;
const simOffset = props.simulator.allowed ? Number(query.get('offset')) || 0 : 0;
const simMax = props.simulator.allowed ? Number(query.get('max')) || 0 : 0;

// In der App das eigene Plugin (ein älterer Build hat es nicht), sonst der Browser.
const native = nativeBluetooth();
const bluetooth = !!native || webBluetoothAvailable();
const oldApp = isIosApp() && !native;
const devices = reactive({
    trainer:   { state: 'off', name: '', controllable: false },
    heartRate: { state: 'off', name: '' },
});
const connectError = ref('');
// Geräte, die dieser Browser der Seite schon erlaubt hat: ein Tipp statt der Suche.
const known = reactive({ trainer: null, heartRate: null });
const usingSimulator = ref(false);

const ride = useRideSession({
    sessionId: props.session.id,
    segments: props.segments,
    ftp: props.ftp ?? 0,
    finishUrl: props.urls.finish,
    speed: simSpeed,
    dryRun: () => usingSimulator.value && !props.simulator.saves,
});
const { phase, pausedBy, elapsed, bias, erg, grade, steering, live, result, error, total, position, segment, next, target } = ride;

const driverEvents = {
    data: ride.onData,
    state(part, state, name, extra = {}) {
        const wasLost = devices[part].state === 'lost';
        devices[part].state = state;
        devices[part].name = name || devices[part].name;
        if (part === 'heartRate' && state !== 'connected') live.heartRate = null;
        if (part === 'trainer' && state === 'connected') {
            devices.trainer.controllable = !!extra.controllable;
            if (!extra.controllable) erg.value = false;
            if (wasLost) ride.resend();
        }
    },
    erg() {},
    error() {},
};

let driver = null;

function useDriver(simulated) {
    if (driver && usingSimulator.value === simulated) return driver;
    driver?.disconnect();
    usingSimulator.value = simulated;
    driver = simulated ? createSimulatorDriver(driverEvents, { offset: simOffset, speed: simSpeed, max: simMax }) : native
            ? createNativeBluetoothDriver(driverEvents, native)
            : createWebBluetoothDriver(driverEvents);

    return driver;
}

async function connect(part, { remembered = false } = {}) {
    connectError.value = '';
    try {
        const d = useDriver(false);
        const options = { known: remembered };
        await (part === 'trainer' ? d.connectTrainer(options) : d.connectHeartRate(options));
        known[part] = (await knownDevices())[part];
    } catch (e) {
        if (isCancelled(e)) {
            if (devices[part].state === 'connecting') devices[part].state = 'off';

            return;
        }
        devices[part].state = 'off';
        // Bluetooth aus oder nicht erlaubt: das sagt die App selbst am besten.
        if (['unauthorized', 'off', 'unsupported'].includes(e?.code)) {
            connectError.value = e.message;

            return;
        }
        if (remembered) {
            // Das gemerkte Gerät meldet sich nicht: beim nächsten Tipp sucht der Browser neu.
            known[part] = null;
            connectError.value = part === 'trainer'
                ? 'Der Trainer meldet sich nicht. Ist er an? Tippe noch einmal, dann sucht der Browser neu.'
                : 'Der Pulsgurt meldet sich nicht. Sitzt er, sind die Kontakte feucht? Tippe noch einmal, dann sucht der Browser neu.';

            return;
        }
        connectError.value = part === 'trainer'
            ? 'Der Trainer ließ sich nicht verbinden. Ist er an und mit keiner anderen App verbunden?'
            : 'Der Pulsgurt ließ sich nicht verbinden. Feuchte die Kontakte an und versuch es noch einmal.';
    }
}

/** In der Fahrt: der Gurt ist weg, ein Tipp auf die Puls-Kachel verbindet neu. */
const strapGone = computed(() => !usingSimulator.value && ['lost', 'off'].includes(devices.heartRate.state) && !!devices.heartRate.name);

function reconnectStrap() {
    if (usingSimulator.value || devices.heartRate.state === 'connected' || devices.heartRate.state === 'connecting') return;
    connect('heartRate', { remembered: !!known.heartRate });
}

async function connectSimulator() {
    connectError.value = '';
    const d = useDriver(true);
    await d.connectTrainer();
    await d.connectHeartRate();
}

const ready = computed(() => devices.trainer.state === 'connected' && !props.refusal);

const { soundOn, toggleSound } = useRideSounds();

function go() {
    if (!ready.value) return;
    // Im Klick, sonst lässt der Browser später keinen Ton zu.
    unlockRideSounds();
    ride.start(driver, { simulated: usingSimulator.value, device: devices.trainer.name });
}

// Eine Fahrt von vorhin, die nicht mehr gespeichert werden konnte.
const leftover = ref(null);

function saveLeftover() {
    const data = leftover.value;
    leftover.value = null;
    ride.uploadBackup(data);
}

function dropLeftover() {
    dropBackup(props.session.id);
    leftover.value = null;
    if (props.recorded) router.visit(props.recorded, { replace: true });
}

/* ---------- Live-Ansicht am iPhone ---------- */

// Einmal pro Sekunde meldet der Laptop seinen Stand; das iPhone desselben
// Kontos zeigt ihn und legt Befehle ab, die mit der Antwort zurückkommen.
const REMOTE = {
    easier: () => ride.nudge(-1),
    harder: () => ride.nudge(1),
    pause: () => ride.pause(),
    resume: () => ride.resume(),
};
let beating = false;

async function beat(as = null) {
    if (beating && !as) return;
    beating = true;
    try {
        const res = await axios.post(props.urls.live, {
            phase: as ?? phase.value,
            paused_by: pausedBy.value,
            elapsed: elapsed.value,
            power: live.shown,
            target: target.value,
            heart_rate: live.heartRate,
            cadence: live.cadence,
            bias: bias.value,
            grade: grade.value,
            steering: steering.value,
        });
        for (const action of res.data?.commands ?? []) REMOTE[action]?.();
    } catch {
        // ohne Netz fährt die Fahrt weiter, das iPhone zeigt dann nichts Neues
    } finally {
        beating = false;
    }
}

const beatTimer = setInterval(() => {
    if (phase.value === 'riding' || phase.value === 'paused') beat();
}, 1000);

/* ---------- Bühne ---------- */

const accent = computed(() => ZONE_COLOR[segment.value?.zone] ?? ZONE_COLOR[2]);

const headline = computed(() => {
    const s = segment.value;
    if (!s) return '';
    const name = s.label || KIND_WORD[s.kind] || 'Abschnitt';

    return s.block && s.blocks > 1 ? `${name} · Block ${s.block} von ${s.blocks}` : name;
});

const percent = computed(() => (props.ftp ? Math.round((target.value / props.ftp) * 100) : 0));

/** Frei gefahren (ERG aus im Abschnitt): kein Ziel, der Fahrer bestimmt. */
const free = computed(() => !!segment.value?.free);
const inRamp = computed(() => segment.value?.test === 'ramp');
const gradeLabel = computed(() => `${grade.value > 0 ? '+' : ''}${grade.value.toLocaleString('de-DE', { minimumFractionDigits: 1 })} %`);

/** Der Bereich, in dem die Leistung als getroffen gilt: der des Abschnitts, mindestens ±3 %. */
const band = computed(() => {
    const s = segment.value;
    const t = target.value;
    if (!s || !t) return { low: 0, high: 0 };

    return {
        low: Math.min(Math.round(s.low * props.ftp * bias.value), Math.round(t * 0.97)),
        high: Math.max(Math.round(s.high * props.ftp * bias.value), Math.round(t * 1.03)),
    };
});

const hit = computed(() => {
    if (live.shown < band.value.low) return { word: 'zu wenig', color: '#A1A1AA' };
    if (live.shown > band.value.high) return { word: 'drüber', color: '#FF453A' };

    return { word: 'im Ziel', color: '#30D158' };
});

/** Marker auf dem Zielbalken: die Mitte ist das Ziel, das Band reicht ±10 %. */
const marker = computed(() => {
    if (!target.value) return 50;

    return Math.min(98, Math.max(2, 50 + ((live.shown - target.value) / target.value) * 100));
});

const until = computed(() => {
    const n = next.value;
    if (!n) return { top: 'bis ins Ziel', bottom: 'dann ist es geschafft' };
    const top = { rest: 'bis zur Pause', work: 'bis zum nächsten Block', cooldown: 'bis zum Ausfahren', warmup: 'bis es weitergeht' }[n.kind] ?? 'bis es weitergeht';
    const minutes = Math.max(1, Math.round(n.seconds / 60));
    const what = n.kind === 'rest' ? 'locker' : (n.label || KIND_WORD[n.kind] || '');

    return { top, bottom: `danach ${n.seconds < 60 ? `${n.seconds} s` : `${minutes} min`} ${what}`.trim() };
});

const progress = computed(() => (total > 0 ? Math.min(100, (elapsed.value / total) * 100) : 0));

/** Höhe eines Balkens im Profil: Anteil der FTP, gegen den härtesten Abschnitt. */
const peak = Math.max(...props.segments.map((s) => Math.max(s.from, s.to)), 0.01);
const barHeight = (s) => `${Math.max(14, Math.round((Math.max(s.from, s.to) / peak) * 100))}%`;

/* ---------- Fertig ---------- */

const execution = computed(() => result.value?.execution ?? null);
const summary = computed(() => result.value?.summary ?? null);

const verdict = computed(() => {
    const score = execution.value?.score;
    if (score === undefined || score === null) return ['Geschafft.', ''];
    if (score >= 90) return ['Sauber', 'getroffen.'];
    if (score >= 75) return ['Gut', 'gefahren.'];

    return ['Durch-', 'gezogen.'];
});

const blockPeak = computed(() => Math.max(1, ...(execution.value?.blocks ?? []).flatMap((b) => [b.target_watts, b.actual_watts])));
const column = (watts) => `${Math.max(8, Math.round((watts / blockPeak.value) * 100))}%`;

/* ---------- FTP-Test ---------- */

const ftpTest = computed(() => result.value?.ftp_test ?? null);
const ftpAccept = reactive({ state: 'idle', error: '' }); // idle · saving · done

async function acceptFtp() {
    if (!ftpTest.value?.ftp || ftpAccept.state === 'saving') return;
    ftpAccept.state = 'saving';
    ftpAccept.error = '';
    try {
        await axios.post(ftpTest.value.accept);
        ftpAccept.state = 'done';
    } catch (e) {
        ftpAccept.error = e.response?.data?.message ?? 'Die FTP ließ sich nicht speichern.';
        ftpAccept.state = 'idle';
    }
}

function leave() {
    router.visit(result.value?.url ?? props.urls.back);
}

function back() {
    if (window.history.length > 1) window.history.back();
    else router.visit(props.urls.back);
}

/* ---------- Rahmen ---------- */

const active = computed(() => ['riding', 'paused', 'saving', 'failed'].includes(phase.value));

function warnBeforeLeaving(e) {
    if (!active.value) return;
    e.preventDefault();
    e.returnValue = '';
}

/**
 * Tasten in der Fahrt: Leertaste = Pause/Weiter, Pfeil hoch/rechts und „+“ =
 * 5 % schwerer, Pfeil runter/links und „-“ = 5 % leichter. So lässt sich die
 * Fahrt auch über eine Fernbedienung steuern, die Tastendrücke schickt (etwa
 * BikeControl mit dem Zwift Click). Gilt auch im schwebenden Fenster.
 */
const KEY_NUDGE = { ArrowUp: 1, ArrowRight: 1, NumpadAdd: 1, ArrowDown: -1, ArrowLeft: -1, NumpadSubtract: -1 };

function onKey(e) {
    if (e.ctrlKey || e.metaKey || e.altKey || !['riding', 'paused'].includes(phase.value)) return;

    if (e.code === 'Space') {
        e.preventDefault();
        if (phase.value === 'riding') ride.pause();
        else ride.resume();

        return;
    }

    const direction = KEY_NUDGE[e.code] ?? ({ '+': 1, '-': -1 })[e.key];
    if (!direction || phase.value !== 'riding') return;
    e.preventDefault();
    ride.nudge(direction);
}

/* ---------- Schwebendes Fenster (Probe) ---------- */

const canFloat = floatingWindowAvailable();
const floating = ref(null);
const floatError = ref('');

async function toggleFloating() {
    floatError.value = '';
    if (floating.value) {
        floating.value.close();

        return;
    }
    try {
        floating.value = await openFloatingWindow({ onKey, onClose: () => { floating.value = null; } });
    } catch {
        floatError.value = 'Das Fenster ließ sich nicht öffnen.';
    }
}

watchEffect(() => {
    if (!floating.value) return;

    if (phase.value === 'riding' || phase.value === 'paused') {
        floating.value.update({
            label: phase.value === 'paused' ? 'Pause' : headline.value,
            color: accent.value,
            watts: live.shown,
            left: clock(position.value.left),
            target: target.value,
            heartRate: live.heartRate,
            cadence: live.cadence,
        });
    } else if (phase.value === 'setup') {
        floating.value.update({ label: 'Probe · so sieht es in der Fahrt aus', color: ZONE_COLOR[4], watts: 248, left: '3:12', target: 250, heartRate: 152, cadence: 91 });
    } else {
        floating.value.close();
    }
});

watch(phase, (now, before) => {
    if (now === 'done' || now === 'short') driver?.disconnect();
    // Nicht gespeichert (zu kurz, Simulator in der Produktion): am iPhone ist die Fahrt vorbei.
    if (now === 'short' || (now === 'done' && before !== 'saving')) beat('ended');
    if (now === 'saving' || (now === 'done' && before !== 'saving')) playRideSound('done');
});

// Signalton beim Wechsel des Abschnitts, davor drei kurze Töne (nicht im schnellen Zeitraffer).
watch(() => position.value.index, (now, before) => {
    if (phase.value !== 'riding' || now === before) return;
    const sound = soundForChange(props.segments[before], props.segments[now]);
    if (sound) playRideSound(sound);
});
watch(() => position.value.left, (left) => {
    if (phase.value !== 'riding' || simSpeed > 4 || !next.value) return;
    if (left <= 3 && left >= 1 && segment.value?.seconds > 10) playRideSound('tick');
});

onMounted(() => {
    leftover.value = readBackup(props.session.id);
    if (props.recorded && !leftover.value) router.visit(props.recorded, { replace: true });
    window.addEventListener('beforeunload', warnBeforeLeaving);
    window.addEventListener('keydown', onKey);
    knownDevices().then((found) => Object.assign(known, found));
    if (props.simulator.allowed && query.get('sim') === '1') connectSimulator();
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warnBeforeLeaving);
    window.removeEventListener('keydown', onKey);
    clearInterval(beatTimer);
    floating.value?.close();
    driver?.disconnect();
});

const DEVICE_STATE = { off: 'Verbinden', connecting: 'Sucht …', connected: 'Verbunden', lost: 'Verbindet neu …' };
</script>

<template>
    <Head :title="`Jetzt fahren · ${session.title}`" />

    <div class="ride relative min-h-[100dvh] overflow-hidden bg-[#0B0B0F] text-white" data-ride :data-phase="phase">
        <!-- ====================== Start ====================== -->
        <div v-if="phase === 'setup'" class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col px-5 pb-safe">
            <header class="pt-safe">
                <div class="flex items-center justify-between pt-4">
                    <button type="button" class="-ml-2 flex h-11 items-center px-2 text-[15px] font-bold text-[#A1A1AA] active:opacity-60" @click="back">
                        ‹ Zurück
                    </button>
                    <span class="rounded-full bg-[#17171D] px-3 py-1 text-[12px] font-extrabold uppercase tracking-wide text-[#A1A1AA]">Beta</span>
                </div>
                <p class="mt-3 text-[14px] font-bold text-[#A1A1AA]">{{ session.day }}</p>
                <h1 class="text-[40px] font-black leading-[1.05] tracking-[-0.03em]">Jetzt fahren</h1>
            </header>

            <!-- Die Einheit -->
            <section class="mt-5 rounded-[26px] bg-[#FF9F0A] p-[18px] text-[#1A1200]" data-ride-card>
                <p class="text-[13px] font-extrabold uppercase tracking-wide">{{ test ? 'FTP-Test' : session.today ? 'Heute im Plan' : 'Aus deinem Plan' }} · Rad</p>
                <h2 class="mt-1 text-[26px] font-black leading-tight tracking-[-0.02em] hyphens-auto" lang="de">{{ session.title }}</h2>
                <div class="mt-3 flex gap-6">
                    <div>
                        <p class="text-[12px] font-bold opacity-70">{{ test?.kind === 'ramp' ? 'Höchstens' : 'Dauer' }}</p>
                        <p class="text-[24px] font-black tabular-nums">{{ clock(session.seconds) }}</p>
                    </div>
                    <div v-if="session.if">
                        <p class="text-[12px] font-bold opacity-70">IF</p>
                        <p class="text-[24px] font-black tabular-nums">{{ fmtIf(session.if) }}</p>
                    </div>
                    <div v-if="session.tss">
                        <p class="text-[12px] font-bold opacity-70">TSS</p>
                        <p class="text-[24px] font-black tabular-nums">{{ Math.round(session.tss) }}</p>
                    </div>
                </div>
                <p v-if="test" class="mt-3 text-[14px] font-semibold leading-snug" data-ride-test-text>{{ test.text }}</p>
                <div class="mt-3 flex h-[46px] items-end gap-[3px]" aria-hidden="true">
                    <div v-for="s in segments" :key="s.i" class="rounded-[4px] bg-[#1A1200]"
                        :style="{ flex: s.seconds, height: barHeight(s), opacity: s.kind === 'work' ? 0.9 : 0.45 }"></div>
                </div>
            </section>

            <!-- Geht hier nicht -->
            <section v-if="refusal && !(recorded && leftover)" class="mt-4 rounded-[22px] bg-[#17171D] p-4" data-ride-refusal>
                <p class="text-[16px] font-bold">{{ refusal }}</p>
                <a v-if="!ftp" :href="urls.ftp" class="mt-3 inline-flex min-h-[44px] items-center rounded-[14px] bg-[#FF9F0A] px-4 text-[15px] font-extrabold text-[#1A1200]">
                    FTP eintragen
                </a>
            </section>

            <!-- Fahrt von vorhin -->
            <section v-else-if="leftover" class="mt-4 rounded-[22px] bg-[#17171D] p-4" data-ride-leftover>
                <p class="text-[16px] font-bold">Eine Fahrt von vorhin ist noch nicht gespeichert.</p>
                <p class="mt-1 text-[13px] text-[#A1A1AA]">{{ clock(leftover.samples.length) }} gefahren. Sie liegt auf diesem Gerät.</p>
                <div class="mt-3 flex gap-2">
                    <button type="button" class="min-h-[44px] flex-1 rounded-[14px] bg-[#30D158] text-[15px] font-extrabold text-[#04210C] active:opacity-80" @click="saveLeftover">Speichern</button>
                    <button type="button" class="min-h-[44px] flex-1 rounded-[14px] bg-[#26262E] text-[15px] font-bold active:opacity-80" @click="dropLeftover">Verwerfen</button>
                </div>
            </section>

            <!-- Geräte -->
            <section v-if="!refusal" class="mt-4 rounded-[22px] bg-[#17171D] px-4 py-[6px]" data-ride-devices>
                <div class="flex min-h-[60px] items-center gap-3 border-b border-white/5 py-2">
                    <span class="h-[10px] w-[10px] shrink-0 rounded-full" :class="devices.trainer.state === 'connected' ? 'bg-[#30D158]' : 'bg-[#3A3A45]'"></span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[16px] font-bold">{{ devices.trainer.name || known.trainer?.name || 'Smart-Trainer' }}</p>
                        <p class="text-[13px] text-[#A1A1AA]">
                            <template v-if="devices.trainer.state === 'connected'">Leistung, Widerstand · {{ devices.trainer.controllable ? 'ERG bereit' : 'ohne ERG' }}</template>
                            <template v-else-if="known.trainer">Zuletzt verbunden · <button type="button" class="font-bold text-white underline underline-offset-2" data-ride-other="trainer" @click="known.trainer = null">anderes Gerät</button></template>
                            <template v-else>Trainer einschalten und kurz antreten</template>
                        </p>
                    </div>
                    <button v-if="devices.trainer.state !== 'connected'" type="button" :disabled="!bluetooth || devices.trainer.state === 'connecting'"
                        class="flex min-h-[40px] shrink-0 items-center gap-2 rounded-[12px] bg-[#FF9F0A] px-3 text-[14px] font-extrabold text-[#1A1200] active:opacity-80 disabled:opacity-40"
                        data-ride-connect="trainer" @click="connect('trainer', { remembered: !!known.trainer })">
                        <ZoneSpinner v-if="devices.trainer.state === 'connecting'" class="h-4" />
                        {{ DEVICE_STATE[devices.trainer.state] }}
                    </button>
                    <span v-else class="shrink-0 text-[13px] font-bold text-[#30D158]">Verbunden</span>
                </div>
                <div class="flex min-h-[60px] items-center gap-3 border-b border-white/5 py-2">
                    <span class="h-[10px] w-[10px] shrink-0 rounded-full" :class="devices.heartRate.state === 'connected' ? 'bg-[#30D158]' : 'bg-[#3A3A45]'"></span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[16px] font-bold">{{ devices.heartRate.name || known.heartRate?.name || 'Pulsgurt' }}</p>
                        <p class="text-[13px] text-[#A1A1AA]">
                            <template v-if="devices.heartRate.state === 'connected'">Puls wird gesendet</template>
                            <template v-else-if="known.heartRate">Zuletzt verbunden · <button type="button" class="font-bold text-white underline underline-offset-2" data-ride-other="heartRate" @click="known.heartRate = null">anderes Gerät</button></template>
                            <template v-else>Freiwillig, geht auch ohne</template>
                        </p>
                    </div>
                    <button v-if="devices.heartRate.state !== 'connected'" type="button" :disabled="!bluetooth || devices.heartRate.state === 'connecting'"
                        class="flex min-h-[40px] shrink-0 items-center gap-2 rounded-[12px] bg-[#26262E] px-3 text-[14px] font-bold active:opacity-80 disabled:opacity-40"
                        data-ride-connect="heartRate" @click="connect('heartRate', { remembered: !!known.heartRate })">
                        <ZoneSpinner v-if="devices.heartRate.state === 'connecting'" class="h-4" />
                        {{ DEVICE_STATE[devices.heartRate.state] }}
                    </button>
                    <span v-else class="shrink-0 text-[13px] font-bold text-[#30D158]">Verbunden</span>
                </div>
                <div class="flex min-h-[60px] items-center gap-3 py-2">
                    <span class="h-[10px] w-[10px] shrink-0 rounded-full" :class="devices.trainer.state === 'connected' ? 'bg-[#30D158]' : 'bg-[#3A3A45]'"></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-[16px] font-bold">Trittfrequenz</p>
                        <p class="text-[13px] text-[#A1A1AA]">kommt vom Trainer</p>
                    </div>
                </div>
            </section>

            <p v-if="!refusal && !bluetooth && !usingSimulator" class="mt-3 rounded-[16px] bg-[#17171D] p-4 text-[14px] leading-snug text-[#A1A1AA]" data-ride-no-bluetooth>
                <template v-if="oldApp">
                    Diese Version der Zone3-App kann noch keine Bluetooth-Geräte koppeln. Aktualisiere die App, oder öffne Zone3 am
                    Laptop in <strong class="text-white">Chrome</strong> oder <strong class="text-white">Edge</strong>.
                </template>
                <template v-else>
                    Dieser Browser kann keine Bluetooth-Geräte koppeln. Öffne Zone3 in der <strong class="text-white">Zone3-App</strong>
                    oder am Laptop in <strong class="text-white">Chrome</strong> oder <strong class="text-white">Edge</strong>.
                </template>
            </p>
            <p v-if="connectError" class="mt-3 text-[14px] font-bold text-[#FF453A]" role="alert">{{ connectError }}</p>
            <p v-if="!refusal && test && !ftpKnown" class="mt-3 text-[13px] text-[#A1A1AA]" data-ride-no-ftp>
                {{ test.kind === 'ramp' ? 'Du brauchst noch keine FTP: der Test fährt feste Watt.' : 'Ohne FTP fährst du den ganzen Test frei und nach Gefühl. Einfacher ist der Rampentest.' }}
            </p>
            <p v-if="!refusal && ftp && ftpKnown" class="mt-3 text-[13px] text-[#A1A1AA]">
                Gerechnet mit deiner FTP von {{ ftp }} W.
                <a :href="urls.ftp" class="font-bold text-white underline-offset-2 hover:underline">Ändern</a>
            </p>
            <button v-if="!refusal && simulator.allowed && devices.trainer.state !== 'connected'" type="button"
                class="mt-2 self-start py-2 text-[13px] font-bold text-[#A1A1AA] underline underline-offset-2" data-ride-simulator @click="connectSimulator">
                Ohne Trainer ansehen (Simulator)
            </button>

            <div v-if="!refusal && canFloat" class="mt-3 rounded-[16px] bg-[#17171D] p-4" data-ride-float-probe>
                <p class="text-[14px] font-bold">Werte über dem Film</p>
                <p class="mt-1 text-[13px] leading-snug text-[#A1A1AA]">
                    Ein kleines Fenster mit deinen Werten, das über anderen Fenstern liegt. In der Fahrt: Leertaste pausiert, Pfeil hoch und runter ändern um 5 %.
                </p>
                <button type="button" class="mt-3 min-h-[44px] rounded-[14px] bg-[#26262E] px-4 text-[14px] font-extrabold active:opacity-80" data-ride-float @click="toggleFloating">
                    {{ floating ? 'Fenster schließen' : 'Fenster testen' }}
                </button>
                <p v-if="floatError" class="mt-2 text-[13px] font-bold text-[#FF453A]" role="alert">{{ floatError }}</p>
            </div>

            <p v-if="!refusal" class="mt-4 text-center text-[13px] font-semibold text-[#A1A1AA]" data-ride-phone-hint>
                Öffne Zone3 am iPhone, sobald du fährst: dort siehst du deine Werte und steuerst die Fahrt.
            </p>

            <div class="mt-auto pb-5 pt-6">
                <button type="button" :disabled="!ready"
                    class="min-h-[60px] w-full rounded-[20px] bg-[#30D158] text-[20px] font-black text-[#04210C] transition active:scale-[0.98] disabled:bg-[#17171D] disabled:text-[#5A5A66]"
                    data-ride-go @click="go">
                    Los geht’s
                </button>
            </div>
        </div>

        <!-- ====================== Bühne ====================== -->
        <div v-else-if="phase === 'riding' || phase === 'paused'" class="mx-auto flex min-h-[100dvh] w-full max-w-[560px] flex-col px-5 pb-safe lg:max-w-[760px]">
            <div class="pointer-events-none absolute -left-[140px] -top-[160px] h-[420px] w-[420px] rounded-full opacity-[0.16] transition-colors duration-700"
                :style="{ background: accent }" aria-hidden="true"></div>

            <header class="relative pt-safe">
                <div class="flex items-start justify-between gap-3 pt-6">
                    <div class="min-w-0">
                        <p class="text-[13px] font-bold uppercase tracking-wide transition-colors duration-500" :style="{ color: accent }" data-ride-headline>{{ headline }}</p>
                        <h1 class="truncate text-[20px] font-extrabold">{{ session.title }}</h1>
                    </div>
                    <div class="flex shrink-0 gap-2">
                        <button v-if="canFloat" type="button" class="flex h-12 w-12 items-center justify-center rounded-full bg-[#17171D] active:scale-95"
                            :class="floating ? 'text-[#30D158]' : 'text-white'" :aria-label="floating ? 'Werte-Fenster schließen' : 'Werte-Fenster öffnen'"
                            :aria-pressed="!!floating" data-ride-float @click="toggleFloating">
                            <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="5" width="18" height="14" rx="3" /><rect x="12" y="11.5" width="7" height="5.5" rx="1.2" fill="currentColor" stroke="none" />
                            </svg>
                        </button>
                        <button type="button" class="flex h-12 w-12 items-center justify-center rounded-full bg-[#17171D] active:scale-95"
                            :class="soundOn ? 'text-white' : 'text-[#5A5A66]'" :aria-label="soundOn ? 'Töne ausschalten' : 'Töne einschalten'"
                            :aria-pressed="soundOn" data-ride-sound @click="toggleSound">
                            <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5H4z" fill="currentColor" stroke="none" />
                                <template v-if="soundOn"><path d="M15.5 9a4.2 4.2 0 0 1 0 6" /><path d="M18 6.5a7.8 7.8 0 0 1 0 11" /></template>
                                <path v-else d="M16 9.5l5 5m0-5l-5 5" />
                            </svg>
                        </button>
                        <button type="button" class="flex h-12 w-12 items-center justify-center rounded-full bg-[#17171D] text-[16px] font-black tracking-[0.08em] active:scale-95"
                            aria-label="Pause" data-ride-pause @click="ride.pause()">
                            II
                        </button>
                    </div>
                </div>
            </header>

            <p v-if="devices.trainer.state === 'lost' || devices.trainer.state === 'off'" class="relative mt-3 rounded-[14px] bg-[#FF453A] px-4 py-3 text-[14px] font-bold" role="alert">
                Der Trainer ist weg. {{ devices.trainer.state === 'lost' ? 'Zone3 verbindet neu …' : 'Pausiere und verbinde ihn neu.' }}
            </p>

            <!-- Watt -->
            <div class="relative mt-2">
                <p class="font-black leading-[0.95] tracking-[-0.06em] tabular-nums" style="font-size: clamp(104px, min(34vw, 27vh), 230px)" data-ride-watts>
                    {{ live.shown }}<span class="ml-2 text-[28px] font-extrabold tracking-normal text-[#A1A1AA]">W</span>
                </p>
                <p v-if="free" class="mt-1 text-[16px] font-semibold text-[#A1A1AA]" data-ride-free>
                    <span class="font-bold text-white">Frei fahren</span> ·
                    {{ segment?.test === 'twenty' ? 'so hart, wie du es 20 Minuten hältst' : 'du bestimmst die Leistung' }}
                    <template v-if="ftpKnown && segment?.kind === 'work'"> · Richtwert {{ target }} W</template>
                </p>
                <p v-else class="mt-1 text-[16px] font-semibold text-[#A1A1AA]">
                    Ziel <span class="text-white" data-ride-target>{{ target }} W</span><template v-if="ftpKnown && !segment?.fixed"> · {{ percent }} % FTP</template> ·
                    <span class="font-bold" :style="{ color: hit.color }" data-ride-hit>{{ hit.word }}</span>
                </p>
            </div>

            <!-- Zielbalken -->
            <div class="relative mt-4 h-[14px] rounded-full bg-[#17171D]" :class="free ? 'invisible' : ''" aria-hidden="true">
                <div class="absolute inset-y-0 left-[40%] w-[20%] rounded-full opacity-[0.55] transition-colors duration-500" :style="{ background: accent }"></div>
                <div class="absolute top-1/2 h-[24px] w-[6px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-white transition-[left] duration-300 ease-out-strong"
                    :style="{ left: `${marker}%` }"></div>
            </div>

            <!-- Countdown -->
            <div class="relative mt-5 flex items-end justify-between gap-4">
                <p class="text-[64px] font-black leading-none tracking-[-0.04em] tabular-nums transition-colors duration-500 lg:text-[92px]" :style="{ color: accent }" data-ride-countdown>
                    {{ clock(position.left).padStart(5, '0') }}
                </p>
                <p class="pb-1 text-right text-[14px] leading-tight text-[#A1A1AA]">
                    {{ until.top }}<br>{{ until.bottom }}
                </p>
            </div>

            <!-- Kacheln -->
            <div class="relative mt-5 grid grid-cols-3 gap-2">
                <button v-if="strapGone" type="button" class="rounded-[18px] bg-[#17171D] px-[14px] py-3 text-left ring-1 ring-[#FF453A]/60 active:scale-[0.98]"
                    data-ride-strap-gone @click="reconnectStrap">
                    <span class="block text-[12px] font-bold text-[#FF453A]">Pulsgurt weg</span>
                    <span class="mt-1 block text-[14px] font-extrabold leading-tight">{{ devices.heartRate.state === 'lost' ? 'Verbindet neu …' : 'Tippen zum Verbinden' }}</span>
                </button>
                <div v-else class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Puls</p>
                    <p class="text-[28px] font-extrabold tabular-nums text-[#FF453A]" data-ride-hr>
                        {{ live.heartRate ?? '–' }}<span v-if="live.heartRate" class="ml-1 text-[12px] font-bold text-[#A1A1AA]">bpm</span>
                    </p>
                </div>
                <div class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Tritt<template v-if="segment?.cadence"> · Ziel {{ segment.cadence }}</template></p>
                    <p class="text-[28px] font-extrabold tabular-nums">
                        {{ live.cadence ?? '–' }}<span v-if="live.cadence !== null" class="ml-1 text-[12px] font-bold text-[#A1A1AA]">rpm</span>
                    </p>
                </div>
                <div class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Zeit</p>
                    <p class="text-[28px] font-extrabold tabular-nums" data-ride-elapsed>{{ clock(elapsed) }}</p>
                </div>
            </div>

            <!-- Profil -->
            <div class="relative mt-5">
                <div class="relative flex h-[70px] items-end gap-[3px]" aria-hidden="true">
                    <div v-for="(s, i) in segments" :key="s.i" class="rounded-[4px] transition-opacity duration-500"
                        :style="{ flex: s.seconds, height: barHeight(s), background: ZONE_COLOR[s.zone] ?? ZONE_COLOR[2], opacity: i < position.index ? 0.35 : 1 }"></div>
                    <div class="absolute inset-y-[-4px] w-[2px] rounded-full bg-white" :style="{ left: `${progress}%` }"></div>
                </div>
                <p class="mt-2 flex justify-between text-[12px] tabular-nums text-[#A1A1AA]">
                    <span>0:00</span><span>noch {{ clock(total - elapsed) }}</span><span>{{ clock(total) }}</span>
                </p>
            </div>

            <!-- Steuerung -->
            <div v-if="inRamp" class="relative mt-auto pb-5 pt-6">
                <button type="button" class="min-h-[52px] w-full rounded-[16px] bg-[#17171D] text-[16px] font-extrabold active:scale-[0.98]" data-ride-end-test @click="ride.endTest()">
                    Ich kann nicht mehr
                </button>
                <p class="mt-2 text-center text-[12px] text-[#A1A1AA]">Hörst du auf zu treten, endet die Rampe von selbst.</p>
            </div>
            <div v-else class="relative mt-auto flex gap-2 pb-5 pt-6">
                <button type="button" class="min-h-[52px] flex-1 rounded-[16px] bg-[#17171D] text-[16px] font-extrabold active:scale-[0.97] disabled:opacity-40"
                    :disabled="steering && segment?.fixed" data-ride-less @click="ride.nudge(-1)">
                    {{ steering ? '− 5 %' : 'Leichter' }}
                </button>
                <button v-if="free" type="button" disabled class="min-h-[52px] flex-[1.4] rounded-[16px] bg-[#17171D] text-[15px] font-black text-white" data-ride-grade>
                    Frei · Steigung {{ gradeLabel }}
                </button>
                <button v-else type="button" class="min-h-[52px] flex-[1.4] rounded-[16px] text-[16px] font-black transition-colors duration-300 active:scale-[0.97] disabled:opacity-40"
                    :class="erg ? 'text-[#1A1200]' : 'bg-[#17171D] text-white'" :style="erg ? { background: accent } : {}"
                    :disabled="!devices.trainer.controllable" data-ride-erg @click="ride.toggleErg()">
                    {{ erg ? 'ERG an' : `ERG aus · ${gradeLabel}` }}<template v-if="erg && bias !== 1 && !segment?.fixed"> · {{ Math.round(bias * 100) }} %</template>
                </button>
                <button type="button" class="min-h-[52px] flex-1 rounded-[16px] bg-[#17171D] text-[16px] font-extrabold active:scale-[0.97] disabled:opacity-40"
                    :disabled="steering && segment?.fixed" data-ride-more @click="ride.nudge(1)">
                    {{ steering ? '+ 5 %' : 'Schwerer' }}
                </button>
            </div>

            <!-- Pause -->
            <div v-if="phase === 'paused'" class="absolute inset-0 z-10 flex flex-col items-center justify-center bg-[#0B0B0F]/90 px-6 backdrop-blur-md" data-ride-paused>
                <p class="text-[13px] font-extrabold uppercase tracking-wide text-[#A1A1AA]">{{ clock(elapsed) }} gefahren · noch {{ clock(total - elapsed) }}</p>
                <p class="mt-2 text-[64px] font-black leading-none tracking-[-0.04em]">Pause</p>
                <p class="mt-3 max-w-[300px] text-center text-[15px] text-[#A1A1AA]">
                    {{ pausedBy === 'auto' ? 'Tritt wieder an, dann geht es von selbst weiter.' : 'Die Einheit wartet auf dich.' }}
                </p>
                <div class="mt-8 flex w-full max-w-[340px] flex-col gap-2">
                    <button type="button" class="min-h-[56px] rounded-[18px] bg-[#30D158] text-[18px] font-black text-[#04210C] active:scale-[0.98]" data-ride-resume @click="ride.resume()">
                        Weiter fahren
                    </button>
                    <button type="button" class="min-h-[52px] rounded-[16px] bg-[#17171D] text-[16px] font-bold active:scale-[0.98]" data-ride-end @click="ride.finish()">
                        {{ elapsed < 60 ? 'Abbrechen' : 'Beenden und speichern' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- ====================== Sichern ====================== -->
        <div v-else-if="phase === 'saving' || phase === 'failed' || phase === 'short'" class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col items-center justify-center px-6 text-center">
            <template v-if="phase === 'saving'">
                <ZoneSpinner class="h-10 text-[#30D158]" />
                <p class="mt-4 text-[20px] font-extrabold">Deine Fahrt wird gespeichert</p>
            </template>
            <template v-else-if="phase === 'short'">
                <p class="text-[32px] font-black tracking-[-0.02em]">Zu kurz zum Speichern</p>
                <p class="mt-2 text-[15px] text-[#A1A1AA]">Unter einer Minute zählt nicht als Fahrt. Die Einheit bleibt offen.</p>
                <button type="button" class="mt-6 min-h-[52px] w-full max-w-[320px] rounded-[16px] bg-[#17171D] text-[16px] font-bold" @click="leave">Zurück</button>
            </template>
            <template v-else>
                <p class="text-[32px] font-black tracking-[-0.02em]">Noch nicht gespeichert</p>
                <p class="mt-2 text-[15px] text-[#A1A1AA]" role="alert">{{ error }}</p>
                <button type="button" class="mt-6 min-h-[56px] w-full max-w-[320px] rounded-[18px] bg-[#30D158] text-[18px] font-black text-[#04210C]" data-ride-retry @click="ride.retry()">
                    Noch einmal versuchen
                </button>
            </template>
        </div>

        <!-- ====================== Fertig ====================== -->
        <div v-else class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col px-5 pb-safe" data-ride-done>
            <div class="pointer-events-none absolute -right-[120px] -top-[140px] h-[360px] w-[360px] rounded-full bg-[#30D158] opacity-20" aria-hidden="true"></div>

            <header class="relative pt-safe">
                <p class="pt-10 text-[13px] font-extrabold uppercase tracking-wide text-[#30D158]">Erledigt · {{ clock(summary?.seconds ?? elapsed) }}</p>
                <h1 class="mt-1 text-[54px] font-black leading-none tracking-[-0.03em]">{{ verdict[0] }}<br v-if="verdict[1]">{{ verdict[1] }}</h1>
            </header>

            <section v-if="ftpTest" class="relative mt-5 rounded-[26px] bg-[#FF9F0A] p-[18px] text-[#1A1200]" data-ride-ftp-result>
                <template v-if="ftpTest.ftp">
                    <p class="text-[13px] font-extrabold uppercase tracking-wide">Deine FTP aus dem Test</p>
                    <p class="mt-1 text-[84px] font-black leading-[0.95] tracking-[-0.05em] tabular-nums" data-ride-ftp-new>
                        {{ ftpTest.ftp }}<span class="ml-2 text-[24px] font-extrabold tracking-normal">W</span>
                    </p>
                    <p class="mt-1 text-[14px] font-bold">
                        <template v-if="ftpKnown && ftpTest.old">Bisher {{ ftpTest.old }} W · </template>{{ ftpTest.kind === 'ramp' ? '75 % deiner besten Minute' : '95 % deiner 20 Minuten' }}
                    </p>
                    <button v-if="ftpAccept.state !== 'done'" type="button" :disabled="ftpAccept.state === 'saving'"
                        class="mt-4 min-h-[52px] w-full rounded-[16px] bg-[#1A1200] text-[16px] font-black text-white active:scale-[0.98] disabled:opacity-60"
                        data-ride-ftp-accept @click="acceptFtp">
                        {{ ftpAccept.state === 'saving' ? 'Speichert …' : 'Übernehmen' }}
                    </button>
                    <p v-else class="mt-4 text-[15px] font-extrabold" data-ride-ftp-accepted>Übernommen. Deine Radeinheiten rechnen jetzt mit {{ ftpTest.ftp }} W.</p>
                    <p v-if="ftpAccept.error" class="mt-2 text-[13px] font-bold" role="alert">{{ ftpAccept.error }}</p>
                </template>
                <template v-else>
                    <p class="text-[13px] font-extrabold uppercase tracking-wide">Kein Ergebnis</p>
                    <p class="mt-1 text-[17px] font-bold leading-snug">
                        {{ ftpTest.kind === 'ramp' ? 'Die Rampe war zu kurz für eine FTP. Fahr mindestens drei Stufen.' : 'Für eine FTP braucht es die vollen 20 Minuten.' }}
                    </p>
                </template>
            </section>

            <template v-if="execution">
                <div class="relative mt-5 flex items-end gap-3">
                    <p class="text-[110px] font-black leading-[0.9] tracking-[-0.05em] tabular-nums text-[#30D158]" data-ride-score>{{ execution.score }}</p>
                    <p class="pb-2 text-[15px] leading-tight text-[#A1A1AA]">von 100<br>Soll gegen Ist</p>
                </div>

                <div v-if="execution.blocks.length" class="relative mt-5 grid gap-2" :class="execution.blocks.length > 3 ? 'grid-cols-4' : execution.blocks.length === 3 ? 'grid-cols-3' : 'grid-cols-2'">
                    <div v-for="b in execution.blocks.slice(0, 8)" :key="b.n" class="min-w-0 rounded-[18px] bg-[#17171D] p-3">
                        <p class="text-[12px] font-bold text-[#A1A1AA]">Block {{ b.n }}</p>
                        <div class="mt-2 flex h-[70px] items-end gap-[6px]" aria-hidden="true">
                            <div class="flex-1 rounded-[6px] bg-[#3A3A45]" :style="{ height: column(b.target_watts) }"></div>
                            <div class="flex-1 rounded-[6px]" :style="{ height: column(b.actual_watts), background: ZONE_COLOR[b.zone] ?? ZONE_COLOR[4] }"></div>
                        </div>
                        <p class="mt-2 whitespace-nowrap text-[20px] font-black tabular-nums">{{ b.actual_watts }} W</p>
                        <p class="whitespace-nowrap text-[12px] tabular-nums text-[#A1A1AA]">Soll {{ b.target_watts }} · {{ b.score }}</p>
                    </div>
                </div>
            </template>
            <p v-else-if="usingSimulator" class="relative mt-5 rounded-[18px] bg-[#17171D] p-4 text-[15px] text-[#A1A1AA]">
                Das war der Simulator. Eine simulierte Fahrt wird nicht gespeichert, die Einheit bleibt offen.
            </p>

            <div v-if="summary" class="relative mt-2 grid grid-cols-3 gap-2">
                <div class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Ø Puls</p>
                    <p class="text-[28px] font-extrabold tabular-nums text-[#FF453A]">{{ summary.heartrate ?? '–' }}</p>
                </div>
                <div class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">TSS</p>
                    <p class="text-[28px] font-extrabold tabular-nums">{{ summary.tss ?? '–' }}</p>
                </div>
                <div class="rounded-[18px] bg-[#17171D] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">NP</p>
                    <p class="text-[28px] font-extrabold tabular-nums">{{ summary.np ?? summary.watts ?? '–' }}<span class="ml-1 text-[12px] font-bold text-[#A1A1AA]">W</span></p>
                </div>
            </div>

            <div v-if="execution?.sentence" class="relative mt-2 flex items-center gap-3 rounded-[18px] bg-[#17171D] p-4">
                <CoachAvatar v-if="coach" :coach="coach" class="h-11 w-11 shrink-0 text-[15px]" />
                <p class="text-[15px] font-semibold leading-snug">{{ [execution.sentence, execution.easy].filter(Boolean).join(' ') }}</p>
            </div>

            <div class="relative mt-auto pb-5 pt-6">
                <a v-if="result?.fit_url" :href="result.fit_url" download data-ride-fit @click="fitFile.open($event, result.fit_url)"
                    class="mb-2 flex min-h-[52px] w-full flex-col items-center justify-center rounded-[16px] border border-white/15 px-4 py-2 text-center active:scale-[0.98]">
                    <span class="text-[16px] font-extrabold">{{ fitFile.state.busy ? 'Datei wird geholt …' : fitFile.state.ready ? 'Datei ist bereit: jetzt sichern' : 'FIT-Datei laden' }}</span>
                    <span class="text-[12px] font-semibold text-[#A1A1AA]">Für Garmin Connect und andere Trainings-Apps</span>
                </a>
                <p v-if="fitFile.state.error" class="mb-2 text-center text-[13px] font-bold text-[#FF453A]" role="alert">{{ fitFile.state.error }}</p>
                <button type="button" class="min-h-[52px] w-full rounded-[16px] bg-[#17171D] text-[16px] font-extrabold active:scale-[0.98]" data-ride-finish @click="leave">
                    {{ result?.url ? 'Fertig' : 'Zurück' }}
                </button>
            </div>
        </div>
    </div>
</template>
