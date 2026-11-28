import axios from 'axios';
import { isNativeApp, nativePlugin } from '@/Composables/useNativeApp';

/**
 * Meldet einmal am Tag, worin Zone3 gerade läuft — für den Admin
 * (09.11.2026). Kein Gerät, keine Adresse, nur der Weg.
 *
 * In der iOS-App startet die Meldung zugleich die Live Activity des Tages
 * (Jan, 28.11.2026: beim ersten Öffnen, sonst um 12 Uhr). Darum zählt auch
 * die Rückkehr aus dem Hintergrund, und der Tag ist der Berliner Tag.
 */
export function usageVia() {
    if (isNativeApp()) return 'app';
    try {
        if (window.matchMedia('(display-mode: standalone)').matches || navigator.standalone) return 'homescreen';
    } catch { /* alter Browser */ }
    return 'browser';
}

export function reportUsage() {
    const via = usageVia();
    // sv-SE schreibt JJJJ-MM-TT; toISOString() wäre der UTC-Tag.
    const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Berlin' });
    const key = `zone3_seen_${via}`;
    try {
        if (localStorage.getItem(key) === today) return;
    } catch { /* privat */ }

    axios.post(route('usage.seen'), { via })
        .then(() => { try { localStorage.setItem(key, today); } catch { /* privat */ } })
        .catch(() => { /* nicht wichtig genug für eine Meldung */ });
}

let listening = false;

/** Meldet beim Laden und bei jeder Rückkehr in die App bzw. den Tab. */
export function startUsageReporting() {
    reportUsage();
    if (listening) return;
    listening = true;
    // In der App wie WidgetSync über appStateChange, im Browser über den Tab.
    const app = nativePlugin('App');
    if (app) {
        app.addListener('appStateChange', ({ isActive }) => { if (isActive) reportUsage(); });
    } else {
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') reportUsage();
        });
    }
}
