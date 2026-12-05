<script setup>
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import RowGroup from '@/Components/More/RowGroup.vue';

/**
 * „Hilfe & Feedback“ hinter einer Zeile auf „Ich“ (Design-Prüfung Dezember
 * 2026): wo man fragt, wo man nachliest, und das Rechtliche.
 */
const help = [
    { name: 'Nachricht schreiben', href: route('support.tickets.index'), foot: 'Frage stellen, Fehler melden, Idee schicken' },
    // Blade-Seite, kein Inertia: ein Link-Besuch bekäme HTML statt JSON.
    { name: 'Häufige Fragen', href: route('faq'), external: true },
];

const legal = [
    { name: 'Datenschutz', href: route('privacy') },
    { name: 'Nutzungsbedingungen', href: route('terms') },
    { name: 'Impressum', href: route('impressum') },
];
</script>

<template>
    <Head title="Hilfe & Feedback" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Hilfe & Feedback" :back="route('more')" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-8 pt-3 lg:px-8">
                <RowGroup :rows="help" />
                <RowGroup title="Rechtliches" :rows="legal" />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
