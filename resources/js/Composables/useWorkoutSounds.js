/**
 * Töne fürs geführte Krafttraining (Jan, 01.12.2026: „einen Ton abspielen,
 * wenn es weitergeht bzw. eine Pause kommt").
 *
 * Web Audio statt Dateien: kein Download, kein Lizenzthema, und die Töne
 * lassen sich exakt timen. iOS gibt den AudioContext erst nach einer
 * Berührung frei — `unlock()` gehört deshalb in den Tipp auf
 * „Training starten". `navigator.audioSession` (Safari 16.4+) stellt auf
 * „playback", damit die Töne neben laufender Musik zu hören sind und den
 * Stummschalter nicht brauchen; wo es das nicht gibt, folgt Safari dem
 * Schalter.
 *
 * Ob die Töne an sind, merkt sich das Gerät (localStorage), nicht das Konto.
 */
import { ref } from 'vue';

const KEY = 'zone3.strength.sound';

let ctx = null;

function read() {
    try {
        return localStorage.getItem(KEY) !== 'off';
    } catch {
        return true;
    }
}

const enabled = ref(read());

function context() {
    if (ctx) return ctx;
    const Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return null;
    ctx = new Ctor();
    return ctx;
}

/** Ein kurzer Ton mit weichem Ein- und Ausklang (kein Knacken). */
function tone(freq, start, length = 0.14, gain = 0.32) {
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

export function useWorkoutSounds() {
    function unlock() {
        try {
            if (navigator.audioSession) navigator.audioSession.type = 'playback';
        } catch { /* ältere Safari */ }
        const c = context();
        if (c && c.state === 'suspended') c.resume();
        // Ein stummer Ton schaltet iOS endgültig frei.
        if (c) tone(440, 0, 0.02, 0.0002);
    }

    function play(kind) {
        if (!enabled.value) return;
        const c = context();
        if (!c) return;
        if (c.state === 'suspended') c.resume();
        switch (kind) {
            // Pause beginnt: zwei tiefe Töne, abwärts.
            case 'rest':
                tone(660, 0, 0.16);
                tone(494, 0.2, 0.22);
                break;
            // Die letzten drei Sekunden der Pause.
            case 'tick':
                tone(880, 0, 0.09, 0.22);
                break;
            // Weiter: ein heller, längerer Ton.
            case 'go':
                tone(1175, 0, 0.32, 0.36);
                break;
            // Fertig: kleiner Dreiklang aufwärts.
            case 'done':
                tone(784, 0, 0.16);
                tone(988, 0.16, 0.16);
                tone(1319, 0.32, 0.36);
                break;
        }
    }

    function toggle() {
        enabled.value = !enabled.value;
        try {
            localStorage.setItem(KEY, enabled.value ? 'on' : 'off');
        } catch { /* privates Fenster */ }
        if (enabled.value) play('go');
    }

    return { enabled, unlock, play, toggle };
}
