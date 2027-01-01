<script setup>
import { clearWidget } from '@/Composables/useWidget';
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import RowGroup from '@/Components/More/RowGroup.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';
import { useDarkMode } from '@/Composables/useDarkMode';
import { useNewNav } from '@/Composables/useNewNav';

/**
 * „Einstellungen“ hinter einer Zeile auf „Ich“ (Design-Prüfung Dezember
 * 2026): was man einmal einrichtet und dann selten anfasst. Rechts grau der
 * Stand, jede Zeile führt in ihren Abschnitt des Profils und von dort
 * wieder hierher zurück (`from`).
 */
const props = defineProps({
    summary: { type: Object, required: true },
    values:  { type: Object, default: () => ({}) },
});

const s = computed(() => props.summary);

// Navigation, Teil 2 (01.01.2027, nur in der Vorschau, Jan: „Einstellungen nur
// Einmaliges“): Training steht unter Ich, Telegram und Kalender unter Geräte & Apps.
const nav = useNewNav();

const { theme, setTheme } = useDarkMode();
const themeOptions = [
    { value: 'system', label: 'Automatisch' },
    { value: 'light',  label: 'Hell' },
    { value: 'dark',   label: 'Dunkel' },
];

const profile = (section) => route('profile.edit', { section, from: 'einstellungen' });

// Dein Training: dieselben Unterseiten wie „Deine Sportarten“ auf Ich (seit 19.12.2026).
const v = computed(() => props.values ?? {});
const training = computed(() => [
    { name: 'Deine Woche', href: route('more.week'), value: v.value.week },
    { name: 'Laufen und Tempo', href: route('more.run'), value: v.value.threshold ? `Schwelle ${v.value.threshold}` : null,
      foot: v.value.model ?? null },
    { name: 'Kraft', href: route('more.strength'), value: v.value.strength },
    { name: 'Rad', href: route('more.bike'), value: v.value.bike },
    { name: 'Schwimmen', href: route('more.swim'), value: v.value.swim },
]);

const app = computed(() => [
    { name: 'Mitteilungen', href: profile('notifications'), value: s.value.push ? (s.value.reminder ?? 'an') : 'aus' },
    { name: 'Live-Verfolgung', href: route('live.manage') },
]);

const connections = computed(() => [
    { name: 'Telegram', href: profile('connections'), value: s.value.telegram ? 'verbunden' : 'aus' },
    { name: 'Kalender-Abo', href: profile('connections'), value: s.value.calendar ? 'an' : 'aus' },
]);

const account = computed(() => [
    { name: 'Persönliche Daten', href: profile('personal'), foot: 'Profilbild, Name, Wohnort' },
    { name: 'Sicherheit', href: profile('security') },
    { name: 'Konto', href: profile('account'), ...(nav.value ? { foot: 'Konto löschen' } : {}) },
]);
</script>

<template>
    <Head title="Einstellungen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Einstellungen" :back="route('more')" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-8 pt-3 lg:px-8">
                <RowGroup v-if="!nav" title="Training" :rows="training" />
                <RowGroup title="App" :rows="app" />
                <RowGroup v-if="!nav" title="Verbindungen" :rows="connections" />
                <RowGroup title="Konto" :rows="account" />

                <section>
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Darstellung</h2>
                    <SegmentedControl :model-value="theme" :options="themeOptions" @update:model-value="setTheme" />
                    <p class="mx-4 mt-1.5 text-[13px] text-ink-3">„Automatisch“ folgt der Einstellung deines Geräts.</p>
                </section>

                <p v-if="nav" class="mx-4 text-[13px] text-ink-3" data-settings-hint>Dein Training stellst du unter Ich ein, Uhren, Telegram und Kalender unter Geräte & Apps.</p>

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
