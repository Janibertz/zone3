/**
 * „FIT-Datei laden“ in der App. Die iOS- und Android-App zeigen Zone3 in
 * einer WebView, und die lädt keine Dateien herunter: ein Tipp auf den Link
 * tat dort nichts (Jan, 24.12.2026). In der App und in der Homescreen-App
 * holt die Seite die Datei deshalb selbst und gibt sie an das Teilen-Menü
 * („In Dateien sichern“, Garmin Connect …). Im Browser bleibt es der
 * gewöhnliche Download.
 */
import { reactive } from 'vue';
import { isNativeApp } from '@/Composables/useNativeApp';

const standalone = () => typeof window !== 'undefined'
    && (window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true);

/** Dateiname aus dem Kopf der Antwort, sonst ein neutraler. */
function nameFrom(response) {
    const header = response.headers.get('content-disposition') ?? '';
    const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(header);

    return match ? decodeURIComponent(match[1]) : 'zone3-fahrt.fit';
}

export function useFitFile() {
    const state = reactive({ busy: false, ready: false, error: '' });
    let file = null;

    /** Teilen statt Laden: nur wo die Umgebung keinen Download kann und Dateien teilen darf. */
    const shares = () => (isNativeApp() || standalone()) && typeof navigator.share === 'function';

    async function share() {
        try {
            await navigator.share({ files: [file] });
            state.ready = false;
        } catch (e) {
            if (e?.name === 'AbortError') return;
            // Der Tipp ist dem System zu lange her: die Datei liegt bereit, der nächste Tipp teilt sofort.
            if (e?.name === 'NotAllowedError') {
                state.ready = true;

                return;
            }
            state.error = 'Die Datei ließ sich nicht übergeben.';
        }
    }

    /** Klick auf den Link. Im Browser passiert hier nichts, der Link lädt selbst. */
    async function open(event, url) {
        if (!shares()) return;
        event.preventDefault();
        if (state.busy) return;
        state.error = '';

        if (file && state.ready) {
            await share();

            return;
        }

        state.busy = true;
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            const blob = await response.blob();
            file = new File([blob], nameFrom(response), { type: 'application/octet-stream' });
            if (navigator.canShare && !navigator.canShare({ files: [file] })) {
                state.error = 'Dieses Gerät kann die Datei nicht übergeben. Öffne die Aktivität im Browser.';

                return;
            }
            await share();
        } catch {
            state.error = 'Die Datei ließ sich nicht laden.';
        } finally {
            state.busy = false;
        }
    }

    return { state, open };
}
