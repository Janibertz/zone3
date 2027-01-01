<script setup>
/**
 * Eine Seite je Gerät unter Geräte & Apps (Navigation, Teil 2, 01.01.2027,
 * Jan: „ja“ zu Punkt 1; Board 5 im Mockup „Navigation, Teil 2“). Stand,
 * Freigaben, „Plan auf die Uhr“, Trennen und „Aktivitäten kommen von“ —
 * dieselben Bausteine wie im Profil unter Verbindungen, nur einzeln.
 * Nur mit Vorschau; ohne steht alles weiter im Profil.
 */
import { computed, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import FormGroup from '@/Components/UI/FormGroup.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import GarminConnection from '@/Components/Settings/GarminConnection.vue';
import CorosConnection from '@/Components/Settings/CorosConnection.vue';
import StravaConnection from '@/Components/Settings/StravaConnection.vue';
import SuuntoConnection from '@/Components/Settings/SuuntoConnection.vue';
import PolarConnection from '@/Components/Settings/PolarConnection.vue';
import WhoopConnection from '@/Components/Settings/WhoopConnection.vue';
import IntervalsConnection from '@/Components/Settings/IntervalsConnection.vue';
import RouvyConnection from '@/Components/Settings/RouvyConnection.vue';
import AppleHealthCard from '@/Components/Settings/AppleHealthCard.vue';
import AppleWatchCard from '@/Components/Settings/AppleWatchCard.vue';
import HealthConnectCard from '@/Components/Settings/HealthConnectCard.vue';
import ActivitySourcePicker from '@/Components/Settings/ActivitySourcePicker.vue';
import { isIosApp } from '@/Composables/useNativeApp';

const props = defineProps({
    provider:       { type: String, required: true },
    name:           { type: String, required: true },
    stravaConnected:{ type: Boolean, default: false },
    stravaAccount:  { type: Object, default: null },
    garminOfficial: { type: Object, default: () => ({ available: false, connection: null }) },
    coros:          { type: Object, default: () => ({ available: false, connection: null }) },
    polar:          { type: Object, default: () => ({ available: false, connection: null }) },
    whoop:          { type: Object, default: () => ({ available: false, connection: null }) },
    suunto:         { type: Object, default: () => ({ available: false, connection: null }) },
    intervals:      { type: Object, default: () => ({ available: false, connection: null }) },
    rouvy:          { type: Object, default: () => ({ available: false, connection: null }) },
    appleHealth:    { type: Object, default: () => ({ consent_at: null }) },
    healthConnect:  { type: Object, default: () => ({ consent_at: null }) },
    appleWatch:     { type: Object, default: null },
    activitySource: { type: Object, default: () => ({ current: 'strava', usable: [] }) },
    // Was die Seite sonst noch mitbekommt, braucht sie nicht.
    telegram:       { type: Object, default: null },
    calendarFeed:   { type: Object, default: null },
});

const iosApp = isIosApp();
const page = usePage();

/** Was Zone3 von diesem Dienst bekommt — eine Zeile unter dem Namen. */
const GETS = {
    garmin:           'Aktivitäten, Erholung, Plan auf der Uhr',
    coros:            'Plan auf der Uhr, mit Einwilligung Aktivitäten und Erholung',
    suunto:           'Aktivitäten, Erholung, Läufe als Guides auf der Uhr',
    polar:            'Aktivitäten, Schlaf und Erholung',
    whoop:            'Aktivitäten, Schlaf und Recovery',
    intervals:        'Radeinheiten zu Zwift, ROUVY und MyWhoosh',
    rouvy:            'Radeinheiten in die Bibliothek, Fahrten zurück',
    apple:            'Plan auf die Watch, Werte und Trainings aus Health',
    'health-connect': 'Werte und Trainings vom Android-Telefon',
    strava:           'Aktivitäten',
};

const connected = computed(() => ({
    garmin:           !!props.garminOfficial?.connection,
    coros:            !!props.coros?.connection,
    suunto:           !!props.suunto?.connection,
    polar:            !!props.polar?.connection,
    whoop:            !!props.whoop?.connection,
    intervals:        !!props.intervals?.connection,
    rouvy:            !!props.rouvy?.connection,
    apple:            !!props.appleHealth?.consent_at,
    'health-connect': !!props.healthConnect?.consent_at,
    strava:           !!props.stravaConnected,
})[props.provider] ?? false);

const logo = computed(() => (['garmin', 'coros', 'suunto', 'polar', 'whoop', 'intervals', 'rouvy'].includes(props.provider) ? props.provider : null));
const stravaOffered = computed(() => !!page.props.auth?.strava || props.stravaConnected);

// Strava trennen fragt nach, wie im Profil.
const confirmStravaDisconnect = ref(false);
const stravaDisconnectForm = useForm({});
const disconnectStrava = () => stravaDisconnectForm.delete(route('strava.disconnect'), {
    onSuccess: () => { confirmStravaDisconnect.value = false; },
});
</script>

<template>
    <Head :title="name" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas" :data-device-page="provider">
            <PageHeader width="max-w-2xl" :title="name" :back="route('more.devices')" back-label="Geräte & Apps" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <!-- Stand: grün, wenn verbunden -->
                <div class="rounded-card p-4" :class="connected ? 'bg-success-soft' : 'bg-surface'" data-device-state>
                    <div class="flex items-center gap-3">
                        <PartnerLogo v-if="logo" :brand="logo" :height="22" :alt="name" />
                        <span v-else class="text-[17px] font-bold text-ink">{{ name }}</span>
                        <span class="ml-auto inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[13px] font-semibold"
                            :class="connected ? 'bg-surface text-success-ink' : 'bg-surface-2 text-ink-3'">
                            <span class="h-[7px] w-[7px] rounded-full" :class="connected ? 'bg-success' : 'bg-ink-3'" />
                            {{ connected ? 'Verbunden' : 'Nicht verbunden' }}
                        </span>
                    </div>
                    <p class="mt-2 text-[15px] leading-snug" :class="connected ? 'text-success-ink' : 'text-ink-2'">{{ GETS[provider] }}</p>
                </div>

                <FormGroup v-if="provider === 'garmin'"><GarminConnection :garmin="garminOfficial" open /></FormGroup>
                <FormGroup v-else-if="provider === 'coros'"><CorosConnection :coros="coros" /></FormGroup>
                <FormGroup v-else-if="provider === 'suunto'"><SuuntoConnection :connection="suunto.connection" :status="suunto.status" allow-disconnect /></FormGroup>
                <FormGroup v-else-if="provider === 'polar'"><PolarConnection :connection="polar.connection" :status="polar.status" allow-disconnect /></FormGroup>
                <FormGroup v-else-if="provider === 'whoop'"><WhoopConnection :connection="whoop.connection" :status="whoop.status" allow-disconnect /></FormGroup>
                <FormGroup v-else-if="provider === 'intervals'"><IntervalsConnection :connection="intervals.connection" :status="intervals.status" allow-disconnect /></FormGroup>
                <FormGroup v-else-if="provider === 'rouvy'"><RouvyConnection :connection="rouvy.connection" :status="rouvy.status" allow-disconnect /></FormGroup>
                <FormGroup v-else-if="provider === 'apple'">
                    <AppleHealthCard :state="appleHealth" :activity-source="activitySource?.current" />
                    <AppleWatchCard v-if="iosApp && appleWatch" :state="appleWatch" />
                </FormGroup>
                <FormGroup v-else-if="provider === 'health-connect'">
                    <HealthConnectCard :state="healthConnect" :activity-source="activitySource?.current" />
                </FormGroup>
                <FormGroup v-else-if="provider === 'strava'"
                    :footer="stravaConnected ? 'Beim Trennen bleiben deine bisherigen Aktivitäten in Zone3. Neue kommen erst wieder, wenn du neu verbindest.' : null">
                    <StravaConnection v-if="stravaOffered" :connected="stravaConnected" :account="stravaAccount" @disconnect="confirmStravaDisconnect = true" />
                    <p v-else class="px-4 py-3 text-[15px] text-ink-3">Strava ist für dein Konto nicht freigeschaltet.</p>
                </FormGroup>

                <ActivitySourcePicker :source="activitySource" />
            </div>
        </div>

        <ConfirmSheet
            :show="confirmStravaDisconnect"
            title="Strava wirklich trennen?"
            message="Die Verbindung wird entfernt. Deine bisherigen Aktivitäten bleiben in Zone3, deine Daten auf Strava bleiben unverändert."
            confirm-label="Trennen"
            :loading="stravaDisconnectForm.processing"
            @confirm="disconnectStrava"
            @close="confirmStravaDisconnect = false"
        />
    </AuthenticatedLayout>
</template>
