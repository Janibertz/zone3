import { computed } from 'vue';
import { usePreview } from '@/Composables/usePreview';

/**
 * Onboarding mit einer Frage je Seite (seit 01.01.2027). Kein Design, darum
 * die Vorschau je Konto und nicht `useBold()`: es bleibt auch nach dem großen
 * Update nur für Konten mit Vorschau. Triathlon bleibt beim alten Stand, bis
 * er eigene Seiten bekommt. Die eine Abfrage; `Pages/Onboarding.vue` fragt nur hier.
 */
export function useOneQuestionOnboarding({ triOffered, triActive }) {
    const preview = usePreview();
    return computed(() => preview.value && !triOffered.value && !triActive());
}
