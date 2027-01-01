<script setup>
/**
 * Telegram als eigene Seite unter Geräte & Apps (Navigation, Teil 2,
 * 01.01.2027, Board 6). Verbinden, Morgen-Briefing (dieselbe Uhrzeit wie die
 * Tagesform-Erinnerung unter Mitteilungen), Trennen. Nur mit Vorschau.
 */
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { useTelegramLink } from '@/Composables/useMessaging';

const props = defineProps({
    telegram: { type: Object, default: () => ({ available: false, linked: false }) },
    briefing: { type: String, default: '08:00' },
    coach:    { type: String, default: null },
});

const { telegramForm, linkTelegram, unlinkTelegram } = useTelegramLink();
</script>

<template>
    <Head title="Telegram" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas" data-device-page="telegram">
            <PageHeader width="max-w-2xl" title="Telegram" :back="route('more.devices')" back-label="Geräte & Apps" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <div class="rounded-card bg-info p-4 text-white" data-device-state>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-white/20 px-2.5 py-1 text-[13px] font-semibold">
                        <span class="h-[7px] w-[7px] rounded-full bg-white" />{{ props.telegram.linked ? 'Verbunden' : 'Nicht verbunden' }}
                    </span>
                    <p class="mt-3 text-[22px] font-bold leading-7">{{ props.coach ?? 'Dein Coach' }} im Messenger</p>
                    <p class="mt-1 text-[15px] leading-snug text-white/90">Morgens deine Einheit, nach jedem Lauf die Nachricht, Vorschläge mit Knöpfen.</p>
                </div>

                <p v-if="!props.telegram.available" class="mx-1 text-[15px] text-ink-3">Telegram ist auf diesem Server nicht eingerichtet.</p>

                <template v-else-if="props.telegram.linked">
                    <FormGroup footer="Die Uhrzeit ist dieselbe wie die der Tagesform-Erinnerung unter Einstellungen → Mitteilungen.">
                        <Link :href="route('profile.edit', { section: 'notifications', from: 'einstellungen' })"
                            class="flex min-h-[48px] items-center gap-3 px-4 py-2 transition-colors active:bg-surface-2">
                            <span class="min-w-0 flex-1 text-[17px] text-ink">Morgen-Briefing</span>
                            <span class="shrink-0 text-[17px] text-ink-3">{{ props.briefing }}</span>
                            <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </Link>
                    </FormGroup>
                    <FormGroup>
                        <button type="button" :disabled="telegramForm.processing"
                            class="flex min-h-[48px] w-full items-center px-4 text-[17px] text-danger active:bg-surface-2 disabled:opacity-40"
                            @click="unlinkTelegram">Telegram trennen</button>
                    </FormGroup>
                </template>

                <template v-else>
                    <AppButton variant="primary" class="w-full" :disabled="telegramForm.processing" @click="linkTelegram">Mit Telegram verbinden</AppButton>
                    <p class="mx-1 text-[13px] text-ink-3">Öffnet den Zone3-Bot in Telegram. Dort auf „Start“ tippen, dann ist er verbunden.</p>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
