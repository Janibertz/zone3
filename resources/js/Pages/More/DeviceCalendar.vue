<script setup>
/**
 * Kalender-Abo als eigene Seite unter Geräte & Apps (Navigation, Teil 2,
 * 01.01.2027, Board 6). Inhalt wie im Profil, nur einzeln. Nur mit Vorschau.
 */
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { useCalendarFeed } from '@/Composables/useMessaging';

const props = defineProps({
    calendarFeed: { type: Object, default: null },
});

const { calendarForm, calendarCopied, confirmCalendarRenew, createCalendarFeed, removeCalendarFeed, copyCalendarUrl } = useCalendarFeed(() => props.calendarFeed);
</script>

<template>
    <Head title="Kalender-Abo" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas" data-device-page="kalender">
            <PageHeader width="max-w-2xl" title="Kalender-Abo" :back="route('more.devices')" back-label="Geräte & Apps" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <div class="rounded-card bg-surface p-4" data-device-state>
                    <p class="text-[17px] leading-snug text-ink">Plan und Rennen als ganztägige Termine im iPhone- oder Google-Kalender. Ruhetage nicht. Verschiebt der Coach eine Einheit, wandert der Termin mit.</p>
                </div>

                <template v-if="props.calendarFeed">
                    <FormGroup footer="Google Kalender: „Andere Kalender → Per URL“ und die Adresse einfügen; Google aktualisiert nur alle paar Stunden. Wer die Adresse hat, sieht deinen Plan.">
                        <a :href="props.calendarFeed.webcal" class="flex min-h-[48px] items-center px-4 text-[17px] text-accent active:bg-surface-2">Im Kalender abonnieren</a>
                        <button type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2" @click="copyCalendarUrl">{{ calendarCopied ? 'Kopiert' : 'Adresse kopieren' }}</button>
                        <button v-if="!confirmCalendarRenew" type="button" class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-accent active:bg-surface-2" @click="confirmCalendarRenew = true">Neue Adresse erzeugen</button>
                        <div v-else class="flex min-h-[48px] flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2 text-[15px]">
                            <span class="flex-1 text-ink-2">Die alte Adresse geht danach nicht mehr.</span>
                            <button type="button" :disabled="calendarForm.processing" class="font-semibold text-danger active:opacity-60" @click="createCalendarFeed">Erzeugen</button>
                            <button type="button" class="text-ink-3 active:opacity-60" @click="confirmCalendarRenew = false">Abbrechen</button>
                        </div>
                    </FormGroup>
                    <FormGroup>
                        <button type="button" :disabled="calendarForm.processing"
                            class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-danger active:bg-surface-2 disabled:opacity-40"
                            @click="removeCalendarFeed">Kalender-Abo abschalten</button>
                    </FormGroup>
                </template>

                <template v-else>
                    <AppButton variant="primary" class="w-full" :disabled="calendarForm.processing" @click="createCalendarFeed">Einrichten</AppButton>
                    <p class="mx-1 text-[13px] text-ink-3">Wer die Adresse hat, sieht deinen Plan. Du kannst sie jederzeit neu erzeugen.</p>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
