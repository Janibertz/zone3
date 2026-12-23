import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Vorschau (Jan, 23.12.2026: „erst nur an mich ausrollen, bis es perfekt
 * ist“). Ein sichtbarer Umbau steht zuerst nur für Konten, bei denen ein Admin
 * die Vorschau eingeschaltet hat (`users.preview_enabled`, `auth.preview`):
 *
 *     const preview = usePreview();
 *     <NeuerBlock v-if="preview" /> <AlterBlock v-else />
 *
 * Nach Jans Okay fällt die Abfrage weg und der alte Zweig mit ihr.
 */
export function usePreview() {
    const page = usePage();

    return computed(() => Boolean(page.props.auth?.preview));
}
