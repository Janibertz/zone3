<script setup>
/**
 * In der Android-App: Health Connect an Zone3 schicken, beim Öffnen und bei jeder
 * Rückkehr in die App (Jans Entscheidung: kein Lesen im Hintergrund).
 * Ohne Einwilligung (`auth.healthConnect` = null) passiert nichts.
 *
 * Zeigt nichts an; Fehler landen nur in der Konsole — ein fehlgeschlagener
 * Abgleich wird beim nächsten Öffnen nachgeholt.
 */
import { onMounted, onBeforeUnmount } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { syncHealthConnect } from '@/Composables/usePhoneHealth';
import { nativePlugin } from '@/Composables/useNativeApp';

const page = usePage();
let listener = null;

function run() {
    syncHealthConnect(page.props.auth?.healthConnect).catch((e) => console.warn('Health Connect: Abgleich fehlgeschlagen', e));
}

onMounted(async () => {
    run();
    const app = nativePlugin('App');
    if (app) {
        listener = await app.addListener('appStateChange', ({ isActive }) => { if (isActive) run(); });
    }
});

onBeforeUnmount(() => listener?.remove?.());
</script>

<template>
    <span class="hidden" aria-hidden="true" />
</template>
