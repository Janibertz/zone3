<script setup>
import { computed } from 'vue';
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import DeviceTiles from '@/Components/Settings/DeviceTiles.vue';
import RowGroup from '@/Components/More/RowGroup.vue';
import ActivitySourcePicker from '@/Components/Settings/ActivitySourcePicker.vue';
import { useDeviceStatus } from '@/Composables/useDeviceStatus';
import { useNewNav } from '@/Composables/useNewNav';

/**
 * Geräte & Apps als eigene Seite hinter einer Zeile auf Mehr (Jan,
 * 10.11.2026: Kacheln mitten in der Einstellungsliste wirkten unstimmig).
 */
const props = defineProps({
    devices: { type: Object, required: true },
    // Navigation, Teil 2 (nur mit Vorschau gezeigt)
    messaging:      { type: Object, default: () => ({ telegram_available: false, telegram: false, calendar: false }) },
    activitySource: { type: Object, default: null },
});

// Navigation, Teil 2 (01.01.2027, nur in der Vorschau): jede Kachel führt auf
// die Seite des Geräts, Telegram und Kalender-Abo stehen als Zeilen darunter.
const nav = useNewNav();
const messagingRows = computed(() => [
    ...(props.messaging?.telegram_available
        ? [{ name: 'Telegram', href: route('more.device', { provider: 'telegram' }), value: props.messaging.telegram ? 'an' : 'aus' }]
        : []),
    { name: 'Kalender-Abo', href: route('more.device', { provider: 'kalender' }), value: props.messaging?.calendar ? 'an' : 'aus' },
]);

const status = useDeviceStatus(computed(() => props.devices));
const t = computed(() => status.value.tiles);
</script>

<template>
    <Head title="Geräte & Apps" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Geräte & Apps" :back="route('more')" />

            <div class="mx-auto max-w-2xl px-4 pb-8 pt-3 lg:px-8">
                <p v-if="!nav" class="mx-1 mb-4 text-[15px] text-ink-3">Antippen zum Verbinden oder für Einstellungen.</p>
                <h2 v-else class="mx-4 mb-1.5 text-[13px] text-ink-3">Uhren und Apps</h2>
                <DeviceTiles
                    :pages="nav"
                    :garmin="t.garmin"
                    :coros="t.coros"
                    :polar="t.polar"
                    :whoop="t.whoop"
                    :suunto="t.suunto"
                    :intervals="t.intervals"
                    :rouvy="t.rouvy"
                    :strava="t.strava"
                    :apple="t.apple"
                    :apple-detail="t.appleDetail"
                    :health-connect="t.healthConnect" />

                <template v-if="nav">
                    <div class="mt-7" data-devices-messaging>
                        <h2 class="mx-4 mb-1.5 flex items-center gap-2 text-[13px] text-ink-3">
                            Nachrichten und Kalender
                            <span class="rounded-full bg-accent px-1.5 py-px text-[11px] font-bold text-on-accent">NEU</span>
                        </h2>
                        <RowGroup :rows="messagingRows" />
                    </div>
                    <div v-if="activitySource" class="mt-7"><ActivitySourcePicker :source="activitySource" /></div>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
