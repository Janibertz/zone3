/**
 * Töne in der Fahrt (Jan, 24.12.2026 nach der ersten Testfahrt: „ein kurzer
 * Signalton, wenn es vom Einfahren in den Hauptteil geht“ — wer auf die
 * Serie schaut, sieht den Wechsel nicht).
 *
 * Web Audio ohne Dateien, wie die Töne des geführten Krafttrainings. Der
 * Browser lässt Ton erst nach einem Tipp zu: `unlock()` gehört in den Klick
 * auf „Los geht’s“. Ob die Töne an sind, merkt sich das Gerät.
 */
import { ref } from 'vue';

const KEY = 'zone3.ride.sound';

/** Frequenz (Hz), Beginn und Länge (s), Lautstärke (0–1). */
export const RIDE_SOUNDS = {
    // Die letzten drei Sekunden vor dem Wechsel.
    tick: [{ freq: 880, start: 0, length: 0.08, gain: 0.2 }],
    // Jetzt wird es härter: zwei Töne aufwärts.
    harder: [{ freq: 784, start: 0, length: 0.14, gain: 0.34 }, { freq: 1175, start: 0.16, length: 0.34, gain: 0.36 }],
    // Jetzt wird es leichter: zwei Töne abwärts.
    easier: [{ freq: 784, start: 0, length: 0.14, gain: 0.3 }, { freq: 523, start: 0.16, length: 0.3, gain: 0.3 }],
    // Geschafft: kleiner Dreiklang.
    done: [
        { freq: 784, start: 0, length: 0.16, gain: 0.32 },
        { freq: 988, start: 0.16, length: 0.16, gain: 0.32 },
        { freq: 1319, start: 0.32, length: 0.4, gain: 0.32 },
    ],
};

function read() {
    try {
        return localStorage.getItem(KEY) !== 'off';
    } catch {
        return true;
    }
}

const enabled = ref(read());
let ctx = null;

function context() {
    if (ctx) return ctx;
    const Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return null;
    ctx = new Ctor();

    return ctx;
}

/** Im Klick aufrufen, sonst bleibt der Browser stumm. */
export function unlockRideSounds() {
    const audio = context();
    if (audio?.state === 'suspended') audio.resume().catch(() => {});
}

export function playRideSound(name) {
    const notes = RIDE_SOUNDS[name];
    if (!enabled.value || !notes) return;
    const audio = context();
    if (!audio) return;
    if (audio.state === 'suspended') audio.resume().catch(() => {});

    const now = audio.currentTime + 0.02;
    for (const n of notes) {
        const osc = audio.createOscillator();
        const gain = audio.createGain();
        osc.type = 'sine';
        osc.frequency.value = n.freq;
        // Weich ein- und ausblenden, sonst knackt es.
        gain.gain.setValueAtTime(0.0001, now + n.start);
        gain.gain.exponentialRampToValueAtTime(n.gain, now + n.start + 0.015);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + n.start + n.length);
        osc.connect(gain).connect(audio.destination);
        osc.start(now + n.start);
        osc.stop(now + n.start + n.length + 0.03);
    }
}

/** Welcher Ton zum Wechsel passt: härter, leichter oder keiner (gleich hart). */
export function soundForChange(from, to) {
    if (!to) return 'done';
    if (!from) return null;
    const level = (s) => (s.free ? 2 : Math.max(s.from, s.to));
    const a = level(from);
    const b = level(to);
    if (to.kind === 'work' && from.kind !== 'work') return 'harder';
    if (from.kind === 'work' && to.kind !== 'work') return 'easier';

    return b > a + 0.005 ? 'harder' : b < a - 0.005 ? 'easier' : 'harder';
}

export function useRideSounds() {
    const toggle = () => {
        enabled.value = !enabled.value;
        try {
            localStorage.setItem(KEY, enabled.value ? 'on' : 'off');
        } catch {
            // privater Modus: gilt bis zum Neuladen
        }
        if (enabled.value) playRideSound('tick');
    };

    return { soundOn: enabled, toggleSound: toggle };
}
