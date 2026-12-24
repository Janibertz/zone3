/**
 * Live-Ansicht am iPhone: fragt den Stand der Fahrt ab, die am Laptop läuft
 * (`RideLive` auf dem Server). Dasselbe Konto, kein Koppeln.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';

export function useRideLive({ url, initial = null, every = 1000, withPlan = false }) {
    const live = ref(initial);
    let timer = null;
    let busy = false;

    async function refresh() {
        if (busy || document.visibilityState === 'hidden') return;
        busy = true;
        try {
            // Die Abschnitte kommen nur mit, wenn sie fehlen oder die Einheit wechselt.
            const res = await axios.get(url, { params: withPlan && !live.value?.plan ? { plan: 1 } : {} });
            const next = res.data?.live ?? null;
            if (next && live.value?.plan && next.session_id === live.value.session_id && !next.plan) {
                next.plan = live.value.plan;
                next.ftp = live.value.ftp;
            }
            live.value = next;
        } catch {
            // kein Netz: der letzte Stand bleibt stehen
        } finally {
            busy = false;
        }
    }

    onMounted(() => {
        timer = setInterval(refresh, every);
        document.addEventListener('visibilitychange', refresh);
    });
    onBeforeUnmount(() => {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', refresh);
    });

    return { live, refresh };
}
