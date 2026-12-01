/**
 * Töne fürs geführte Krafttraining (Jan, 01.12.2026: „einen Ton abspielen,
 * wenn es weitergeht bzw. eine Pause kommt").
 *
 * In der iOS-App spielt das Plugin `WorkoutSounds` (WorkoutSoundsPlugin.swift)
 * die Töne mit eigener Audio-Session: unabhängig vom Stummschalter, Musik
 * läuft weiter und wird nur kurz leiser. Web Audio im WKWebView blieb am
 * iPhone stumm und stoppte die Musik (Jan, 01.12.2026).
 *
 * Im Browser und in älteren App-Builds bleibt Web Audio. `audioSession` steht
 * dort auf „ambient“, damit Musik weiterläuft; der Stummschalter schaltet die
 * Töne dann stumm. Freigeschaltet wird synchron im Tipp auf
 * „Training starten“ (`unlockWorkoutSounds()`), sonst bleibt iOS stumm.
 *
 * Ob die Töne an sind, merkt sich das Gerät (localStorage), nicht das Konto.
 */
import { ref } from 'vue';
import { nativePlugin } from '@/Composables/useNativeApp.js';

const KEY = 'zone3.strength.sound';

/** Frequenz (Hz), Beginn und Länge (s), Lautstärke (0–1). */
export const SOUNDS = {
    // Pause beginnt: zwei tiefe Töne, abwärts.
    rest: [{ freq: 660, start: 0, length: 0.16, gain: 0.32 }, { freq: 494, start: 0.2, length: 0.22, gain: 0.32 }],
    // Die letzten drei Sekunden der Pause.
    tick: [{ freq: 880, start: 0, length: 0.09, gain: 0.22 }],
    // Weiter: ein heller, längerer Ton.
    go: [{ freq: 1175, start: 0, length: 0.32, gain: 0.36 }],
    // Fertig: kleiner Dreiklang aufwärts.
    done: [
        { freq: 784, start: 0, length: 0.16, gain: 0.32 },
        { freq: 988, start: 0.16, length: 0.16, gain: 0.32 },
        { freq: 1319, start: 0.32, length: 0.36, gain: 0.32 },
    ],
};

let ctx = null;

function read() {
    try {
        return localStorage.getItem(KEY) !== 'off';
    } catch {
        return true;
    }
}

const enabled = ref(read());

function native() {
    return nativePlugin('WorkoutSounds');
}

function context() {
    if (ctx) return ctx;
    const Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return null;
    ctx = new Ctor();
    return ctx;
}

/** Läuft der Kontext nicht (suspended, oder „interrupted“ nach einer Unterbrechung), wieder anwerfen. */
function wake(c) {
    if (c.state !== 'running') c.resume?.().catch(() => {});
}

/** Ein kurzer Ton mit weichem Ein- und Ausklang (kein Knacken). */
function tone({ freq, start, length, gain }) {
    const c = context();
    if (!c) return;
    const t = c.currentTime + start;
    const osc = c.createOscillator();
    const amp = c.createGain();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(freq, t);
    amp.gain.setValueAtTime(0.0001, t);
    amp.gain.exponentialRampToValueAtTime(gain, t + 0.015);
    amp.gain.exponentialRampToValueAtTime(0.0001, t + length);
    osc.connect(amp).connect(c.destination);
    osc.start(t);
    osc.stop(t + length + 0.05);
}

/** Muss synchron in einem Tipp laufen (iOS gibt Audio sonst nicht frei). */
export function unlockWorkoutSounds() {
    if (native()) return;
    try {
        if (navigator.audioSession) navigator.audioSession.type = 'ambient';
    } catch { /* ältere Safari */ }
    const c = context();
    if (!c) return;
    wake(c);
    // Ein stummer Ton schaltet iOS endgültig frei.
    tone({ freq: 440, start: 0, length: 0.02, gain: 0.0002 });
}

export function useWorkoutSounds() {
    function play(kind) {
        if (!enabled.value || !SOUNDS[kind]) return;
        const plugin = native();
        if (plugin) {
            plugin.play({ tones: SOUNDS[kind] }).catch(() => {});
            return;
        }
        const c = context();
        if (!c) return;
        wake(c);
        SOUNDS[kind].forEach(tone);
    }

    function toggle() {
        enabled.value = !enabled.value;
        try {
            localStorage.setItem(KEY, enabled.value ? 'on' : 'off');
        } catch { /* privates Fenster */ }
        if (enabled.value) {
            unlockWorkoutSounds();
            play('go');
        }
    }

    return { enabled, unlock: unlockWorkoutSounds, play, toggle };
}
