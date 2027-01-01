import { usePreview } from '@/Composables/usePreview';

/**
 * Navigation, Teil 1 (seit 01.01.2027, nur in der Vorschau): Zurück mit dem
 * Namen der Zielseite, Blätter im Verlauf, jede Seite in ihrem Tab, Rennen im
 * Plan-Tab, Statistik unter Aktivitäten, Freunde nur über Heute.
 *
 * Die eine Abfrage dafür. Sie gehört nicht zum mutigen Design, also fragt sie
 * die Vorschau (`auth.preview`) und bleibt auch nach dem großen Update nur für
 * Konten mit Vorschau. Nach Jans Okay fällt sie weg und mit ihr die alten
 * Zweige (Suche nach `useNewNav`).
 */
export function useNewNav() {
    return usePreview();
}
