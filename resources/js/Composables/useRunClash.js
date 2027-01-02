import { reactive } from 'vue';
import axios from 'axios';
import { usePreview } from '@/Composables/usePreview';

/**
 * Eine Einheit auf einen anderen Tag legen (Ziehen oder „Anderer Tag“). Steht
 * dort schon ein Lauf, fragt ein Blatt „Tauschen oder zusätzlich?“ (Jan,
 * 02.01.2027; vorher standen danach stumm zwei Läufe an dem Tag). Kein Design,
 * darum zuerst nur in der Vorschau, auch nach dem großen Update; ohne Vorschau
 * bleibt es beim alten Verschieben. Die Regeln rechnet der Server
 * (`SessionScheduleService::clash()`), das Blatt steht im Layout
 * (`Components/Plan/RunClashSheet.vue`).
 */
const state = reactive({ open: false, clash: null, date: null, from: null, resolve: null });

export function useRunClashState() {
    return state;
}

/** Antwort aus dem Blatt: 'swap', 'extra' oder null (abgebrochen). */
export function answerRunClash(mode) {
    const resolve = state.resolve;
    state.open = false;
    state.resolve = null;
    resolve?.(mode);
}

function askRunClash(clash, date, from) {
    return new Promise((resolve) => {
        Object.assign(state, { open: true, clash, date, from, resolve });
    });
}

/**
 * `move(session, date)` legt die Einheit um. Gibt false zurück, wenn im
 * Blatt abgebrochen wurde; andere Fehler wirft es wie axios.
 */
export function useMoveSession() {
    const preview = usePreview();

    return async function move(session, date) {
        const url = route('training-sessions.move', session.id);
        try {
            await axios.patch(url, { date, ask: preview.value });
            return true;
        } catch (e) {
            const clash = e?.response?.status === 409 ? e.response.data?.clash : null;
            if (!clash) throw e;
            const mode = await askRunClash(clash, date, session.planned_date);
            if (!mode) return false;
            await axios.patch(url, { date, mode });
            return true;
        }
    };
}
