import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Das mutige Design (Jan, 29.12.2026: „am 31.12.2026 um 00:00 droppen“).
 * `auth.bold` ist wahr für Konten mit Vorschau und, ab dem Zeitpunkt des
 * großen Updates (`App\Services\Release\BigUpdate`, Admin → Einstellungen),
 * für alle:
 *
 *     const newLook = useBold();
 *     <MutigerBlock v-if="newLook" /> <AlterBlock v-else />
 *
 * Jede Abfrage, die das mutige Design schaltet, liest hier. Was nicht mit
 * dem großen Update für alle kommt (Wochenvorschau, offene Coach-Vorschläge)
 * oder seinen eigenen Schalter hat (Punkte), bleibt bei der Vorschau je Konto (Composable `usePreview`).
 */
export function useBold() {
    const page = usePage();

    return computed(() => Boolean(page.props.auth?.bold));
}
