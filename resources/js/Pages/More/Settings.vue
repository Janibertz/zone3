<script setup>
import { clearWidget } from '@/Composables/useWidget';
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import RowGroup from '@/Components/More/RowGroup.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import { useDarkMode } from '@/Composables/useDarkMode';
import { fmtNum } from '@/Composables/useFormat';

/**
 * „Einstellungen“ hinter einer Zeile auf „Ich“ (Design-Prüfung Dezember
 * 2026): was man einmal einrichtet und dann selten anfasst. Rechts grau der
 * Stand, jede Zeile führt in ihren Abschnitt des Profils und von dort
 * wieder hierher zurück (`from`).
 */
const props = defineProps({
    summary: { type: Object, required: true },
});

const s = computed(() => props.summary);

const { theme, setTheme } = useDarkMode();
const themeOptions = [
    { value: 'system', label: 'Automatisch' },
    { value: 'light',  label: 'Hell' },
    { value: 'dark',   label: 'Dunkel' },
];

const profile = (section) => route('profile.edit', { section, from: 'einstellungen' });

const training = computed(() => [
    { name: 'Athletenprofil', href: profile('athlete'),
      value: s.value.vdot ? `VDOT ${fmtNum(s.value.vdot)}` : 'unvollständig',
      foot: [s.value.model, s.value.days ? `${s.value.days} Tage` : null, s.value.bike ? 'Rad' : null].filter(Boolean).join(' · ') },
]);

const app = computed(() => [
    { name: 'Mitteilungen', href: profile('notifications'), value: s.value.push ? (s.value.reminder ?? 'an') : 'aus' },
    { name: 'Live-Verfolgung', href: route('live.manage') },
]);

const connections = computed(() => [
    { name: 'Telegram', href: profile('connections'), value: s.value.telegram ? 'verbunden' : 'aus' },
    { name: 'Kalender-Abo', href: profile('connections'), value: s.value.calendar ? 'an' : 'aus' },
]);

const account = [
    { name: 'Persönliche Daten', href: profile('personal') },
    { name: 'Sicherheit', href: profile('security') },
    { name: 'Konto', href: profile('account') },
];
</script>

<template>
    <Head title="Einstellungen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Einstellungen" :back="route('more')" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-8 pt-3 lg:px-8">
                <RowGroup title="Training" :rows="training" />
                <RowGroup title="App" :rows="app" />
                <RowGroup title="Verbindungen" :rows="connections" />
                <RowGroup title="Konto" :rows="account" />

                <section>
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Darstellung</h2>
                    <SegmentedControl :model-value="theme" :options="themeOptions" @update:model-value="setTheme" />
                    <p class="mx-4 mt-1.5 text-[13px] text-ink-3">„Automatisch“ folgt der Einstellung deines Geräts.</p>
                </section>

                <div class="overflow-hidden rounded-card bg-surface">
                    <Link :href="route('logout')" method="post" as="button" @click="clearWidget"
                        class="flex min-h-[48px] w-full items-center justify-center text-[17px] text-danger transition-colors active:bg-surface-2">
                        Abmelden
                    </Link>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
