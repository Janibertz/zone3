import { usePreview } from '@/Composables/usePreview';

/**
 * „Warum heute?“ und „Passt / Ändern“ auf „Dein Plan steht“ (Schritt 6,
 * 02.01.2027): kein Design, nur in der Vorschau, auch nach dem großen
 * Update. Die eine Abfrage dafür, die Bausteine fragen nur sie.
 */
export function useWhyToday() {
    return usePreview();
}
