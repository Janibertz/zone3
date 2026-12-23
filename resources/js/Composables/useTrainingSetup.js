/**
 * Gemeinsames für „Dein Training“ unter „Ich“ (Konzept 3, Jan 19.12.2026):
 * Wochenring auf „Ich“, Woche zum Ziehen, Vorschau, Sportarten.
 *
 * Die Farben folgen dem abgenommenen Mockup: locker grün, hart orange, lang
 * blau, Kraft grau, Rad lila gestreift, ein Rennen rot. Sie kommen aus den
 * Tokens, damit hell und dunkel stimmen.
 */

import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import axios from 'axios';

export const DAY_KEYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
export const DAY_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
export const DAY_LONG = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

/** Was der Plan an einem Tag setzt → Farbe (Klasse) und Name der Legende. */
export const PART_KINDS = {
    easy:     { label: 'Locker', bg: 'bg-sport-easy', stroke: 'rgb(var(--z-easy))' },
    hard:     { label: 'Hart',   bg: 'bg-sport-tempo', stroke: 'rgb(var(--z-tempo))' },
    long:     { label: 'Lang',   bg: 'bg-sport-long', stroke: 'rgb(var(--z-long))' },
    strength: { label: 'Kraft',  bg: 'bg-sport-strength', stroke: 'rgb(var(--z-strength))' },
    bike:     { label: 'Rad',    bg: 'bg-sport-bike', stroke: 'rgb(var(--z-bike))' },
    race:     { label: 'Rennen', bg: 'bg-sport-race', stroke: 'rgb(var(--z-race))' },
};

export const FIXED_TYPES = [
    { value: 'interval',  label: 'Intervalle' },
    { value: 'tempo_run', label: 'Tempolauf' },
    { value: 'easy_run',  label: 'Lockerer Lauf' },
    { value: 'long_run',  label: 'Langer Lauf' },
];

export const MIN_MINUTES = 15;
export const MAX_MINUTES = 300;
export const STEP_MINUTES = 15;

/** „45′“, „1 h“, „1,5 h“, „1:15 h“ — so stehen Zeiten über den Säulen. */
export function minutesLabel(min) {
    const m = Math.round(Number(min) || 0);
    if (m < 60) return `${m}′`;
    if (m % 60 === 0) return `${m / 60} h`;
    if (m % 30 === 0) return `${(m / 60).toLocaleString('de-DE')} h`;
    return `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')} h`;
}

/** „7:15“ — die Woche als Stunden und Minuten. */
export function hoursClock(min) {
    const m = Math.round(Number(min) || 0);
    return `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`;
}

export function snapMinutes(min) {
    const m = Math.round(min / STEP_MINUTES) * STEP_MINUTES;
    return Math.min(MAX_MINUTES, Math.max(MIN_MINUTES, m));
}

/** Das Wochenraster, wie `onboarding.availability` es nimmt. */
export function toPayload(grid) {
    const out = {};
    for (const key of DAY_KEYS) {
        const d = grid[key];
        const entry = { available: !!d.available, duration_min: d.available ? Number(d.duration_min) || 0 : 0 };
        if (d.available && d.second_min) entry.second_min = Number(d.second_min);
        if (d.available && d.fixed?.type) entry.fixed = { type: d.fixed.type, label: d.fixed.label || null };
        out[key] = entry;
    }
    return out;
}

export function cloneGrid(grid) {
    return JSON.parse(JSON.stringify(grid));
}

/**
 * Was sich zwischen zwei Rastern geändert hat, als Überschrift der
 * Vorschau: „Weniger Zeit am Sonntag.“
 */
export function changeTitle(before, after) {
    const changed = DAY_KEYS.map((k, i) => ({ k, i })).filter(({ k }) =>
        JSON.stringify(toPayload({ [k]: before[k], ...fill(k) })[k]) !== JSON.stringify(toPayload({ [k]: after[k], ...fill(k) })[k]));
    if (changed.length === 0) return 'Nichts geändert.';
    if (changed.length > 1) return 'Deine Woche ist neu verteilt.';
    const { k, i } = changed[0];
    const a = before[k], b = after[k];
    const name = DAY_LONG[i];
    if (a.available && !b.available) return `${name} frei.`;
    if (!a.available && b.available) return `${name} kommt dazu.`;
    if (!!a.fixed !== !!b.fixed) return b.fixed ? `Fester Termin am ${name}.` : `Kein fester Termin mehr am ${name}.`;
    if (b.duration_min < a.duration_min) return `Weniger Zeit am ${name}.`;
    if (b.duration_min > a.duration_min) return `Mehr Zeit am ${name}.`;
    return `${name} geändert.`;
}

// toPayload erwartet alle sieben Tage; für einen Vergleich je Tag reichen leere übrige.
function fill(except) {
    const out = {};
    for (const k of DAY_KEYS) if (k !== except) out[k] = { available: false, duration_min: 0 };
    return out;
}

/**
 * Aus der Suche: `?feld=ftp` scrollt die Unterseite zu `[data-feld="ftp"]`
 * und lässt es kurz aufleuchten (Mockup „Suche“).
 */
export function useFieldFocus() {
    onMounted(async () => {
        const key = new URLSearchParams(window.location.search).get('feld');
        if (!key) return;
        await nextTick();
        const el = document.querySelector(`[data-feld="${CSS.escape(key)}"]`);
        if (!el) return;
        el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        el.classList.add('field-flash');
        setTimeout(() => el.classList.remove('field-flash'), 1800);
    });
}

export const PLAN_UPDATING = 'Dein Plan wird angepasst, das dauert ein bis zwei Minuten.';

/**
 * Sichern ohne Knopf (Mockup Rad: „Gesichert. Ab morgen im Plan ·
 * Rückgängig“). Jede Änderung an `state` geht nach einer kurzen Pause an
 * `routeName`; „Rückgängig“ schickt den Stand davor und setzt ihn zurück.
 *
 * `payload(state)` baut, was der Endpunkt nimmt; `onSaved(data)` bekommt die
 * Antwort (z. B. für neue Props).
 */
export function useAutosave(routeName, state, { payload = (s) => ({ ...s }), onSaved = null, delay = 700, savedText = 'Gesichert.' } = {}) {
    const toast = ref({ show: false, text: '', note: null, undo: true, error: false });
    const saving = ref(false);
    let saved = JSON.stringify(state.value);
    let previous = null;
    let timer = null;
    let quiet = false;

    watch(state, () => {
        if (quiet) return;
        clearTimeout(timer);
        if (JSON.stringify(state.value) === saved) return;
        timer = setTimeout(save, delay);
    }, { deep: true });

    async function send(snapshot) {
        const { data } = await axios.post(route(routeName), payload(JSON.parse(snapshot)));
        return data;
    }

    async function save() {
        const now = JSON.stringify(state.value);
        if (now === saved) return;
        saving.value = true;
        try {
            const data = await send(now);
            previous = saved;
            saved = now;
            toast.value = { show: true, text: savedText, note: data?.plan_updating ? PLAN_UPDATING : null, undo: true, error: false };
            onSaved?.(data);
        } catch (e) {
            const msg = Object.values(e?.response?.data?.errors ?? {})[0]?.[0];
            toast.value = { show: true, text: msg ?? 'Das hat nicht geklappt. Bitte noch einmal.', note: null, undo: false, error: true };
        } finally {
            saving.value = false;
        }
    }

    async function undo() {
        toast.value.show = false;
        if (!previous) return;
        const back = previous;
        previous = null;
        try {
            const data = await send(back);
            saved = back;
            quiet = true;
            state.value = JSON.parse(back);
            await nextTick();
            quiet = false;
            toast.value = { show: true, text: 'Zurückgenommen.', note: data?.plan_updating ? PLAN_UPDATING : null, undo: false, error: false };
            onSaved?.(data);
        } catch {
            toast.value = { show: true, text: 'Zurücknehmen hat nicht geklappt.', note: null, undo: false, error: true };
        }
    }

    onUnmounted(() => {
        // Eine Änderung, die noch wartet, geht beim Verlassen noch raus.
        if (timer) { clearTimeout(timer); save(); }
    });

    return { toast, saving, undo, flush: save };
}
