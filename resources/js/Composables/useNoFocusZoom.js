import { onMounted, onUnmounted } from 'vue';

/**
 * Kein Fokus-Zoom auf der Startseite am iPhone (Jan, 01.01.2027: „Ich möchte
 * Zoom auf der Startseite weg haben“). `app.blade.php` setzt `maximum-scale=1`
 * beim ersten Laden; diese Stelle hält den Viewport bei einem Seitenwechsel
 * per Inertia mit: beim Betreten der Startseite an, beim Verlassen wieder weg.
 * Alle anderen Seiten behalten das Vergrößern. Pinch und Doppeltipp auf
 * der Startseite sperrt `touch-action` in LandingCalm.vue (auf allen Geräten).
 */
const IOS = /iPhone|iPad|iPod/;

function setLimit(on) {
    const meta = document.querySelector('meta[name="viewport"]');
    if (!meta) return;
    const parts = meta.content.split(',').map((p) => p.trim()).filter((p) => p && !p.startsWith('maximum-scale') && !p.startsWith('minimum-scale'));
    if (on) parts.splice(parts.findIndex((p) => p.startsWith('initial-scale')) + 1, 0, 'maximum-scale=1', 'minimum-scale=1');
    meta.content = parts.join(', ');
}

export function useNoFocusZoom() {
    if (typeof navigator === 'undefined' || !IOS.test(navigator.userAgent)) return;
    onMounted(() => setLimit(true));
    onUnmounted(() => setLimit(false));
}
