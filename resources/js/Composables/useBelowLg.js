import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Ist der Schirm schmaler als `lg` (Telefon und Hochformat-Tablet)?
 *
 * Für Stellen, an denen zwei Fassungen nicht nebeneinander im DOM stehen
 * können, weil sie etwas Teures tragen (die Streckenkarte der
 * Aktivitätsseite). Alles andere schaltet weiter mit `lg:hidden`.
 */
export function useBelowLg() {
    const query = typeof window !== 'undefined' ? window.matchMedia?.('(max-width: 1023.98px)') : null;
    const below = ref(query?.matches ?? false);
    const sync = (e) => { below.value = e.matches; };

    onMounted(() => query?.addEventListener?.('change', sync));
    onBeforeUnmount(() => query?.removeEventListener?.('change', sync));

    return below;
}
