<script setup>
/**
 * Garmin verbinden, „Plan auf die Uhr“ und trennen (Zeilen einer FormGroup).
 * Eine Stelle für zwei Seiten (Navigation, Teil 2, 01.01.2027): das Profil
 * (Verbindungen, alter Stand) und die Seite „Garmin“ unter Geräte & Apps.
 * Vorher stand der Block nur im Profil.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppButton from '@/Components/UI/AppButton.vue';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';

const props = defineProps({
    /** `garminOfficial` aus `ConnectionProps`. */
    garmin: { type: Object, required: true },
    /** Auf der Geräteseite steht das Formular gleich offen. */
    open:   { type: Boolean, default: false },
});

const showGarminForm = ref(props.open);

// Die Einwilligung ist Pflicht: Garmin verlangt sie für die KI-Auswertung.
const garminConsent   = ref(false);
const garminOAuthBusy = ref(false);

const garminOfficialConnection = computed(() => props.garmin?.connection ?? null);
const garminGranted = computed(() => {
    const c = garminOfficialConnection.value;
    if (!c) return '';
    return [c.activities && 'Aktivitäten', c.health && 'Erholungswerte', c.workouts && 'Workouts'].filter(Boolean).join(', ');
});

function connectGarminOfficial() {
    if (!garminConsent.value) return;
    garminOAuthBusy.value = true;
    router.post(route('garmin.connect'), { ai_consent: true }, {
        onFinish: () => { garminOAuthBusy.value = false; },
    });
}

// Plan automatisch auf die Uhr (Training API, die nächsten 7 Tage).
const garminWorkoutSync = ref(props.garmin?.workoutSync ?? true);
function toggleGarminWorkoutSync() {
    const enabled = !garminWorkoutSync.value;
    garminWorkoutSync.value = enabled;
    router.patch(route('profile.garmin-workout-sync'), { enabled }, {
        preserveScroll: true,
        onError: () => { garminWorkoutSync.value = !enabled; },
    });
}

function disconnectGarminOfficial() {
    garminOAuthBusy.value = true;
    router.delete(route('garmin.connection.destroy'), {
        preserveScroll: true,
        onFinish: () => { garminOAuthBusy.value = false; },
    });
}
</script>

<template>
    <!-- Garmin (Anker für die Kacheln auf der Mehr-Seite) -->
    <div id="conn-garmin" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
        <span class="min-w-0 flex-1">
            <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="garmin" :height="18" /></span>
            <span class="block text-[13px] leading-snug"
                :class="garminOfficialConnection && !garminGranted ? 'text-warn-ink' : 'text-ink-3'">
                <template v-if="!garmin.available">Auf diesem Server nicht eingerichtet</template>
                <template v-else-if="garminOfficialConnection && garminGranted">Verbunden · {{ garminGranted }}</template>
                <template v-else-if="garminOfficialConnection">Verbunden, aber keine Daten freigegeben</template>
                <template v-else>Nicht verbunden</template>
            </span>
        </span>
        <template v-if="garmin.available">
            <button v-if="garminOfficialConnection" type="button" :disabled="garminOAuthBusy" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="disconnectGarminOfficial">
                {{ garminOAuthBusy ? 'Trenne …' : 'Trennen' }}
            </button>
            <button v-else type="button" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="showGarminForm = !showGarminForm">Verbinden</button>
        </template>
    </div>
    <div v-if="garmin.available && showGarminForm && !garminOfficialConnection" class="space-y-3 px-4 py-3">
        <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
            <input v-model="garminConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
            <span>
                Ich willige ein, dass Zone3 meine Garmin-Daten für Plan, Auswertungen und Coach an OpenAI übermittelt.
                Die Daten werden nicht zum Training von KI-Modellen verwendet. Widerruf jederzeit durch Trennen.
                <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
            </span>
        </label>
        <AppButton block :disabled="!garminConsent" :loading="garminOAuthBusy" @click="connectGarminOfficial">Weiter zu Garmin</AppButton>
        <p class="text-[13px] leading-snug text-ink-3">
            Die Anmeldung läuft direkt bei Garmin, Zone3 sieht dein Passwort nie. Aktiviere dort alle Freigaben, sonst kommen keine Daten an.
        </p>
    </div>
    <FormRow v-if="garminOfficialConnection?.workouts" label="Plan auf die Uhr"
        hint="Die Läufe der nächsten 7 Tage stehen im Garmin-Kalender und ziehen nach, wenn sich der Plan ändert. Vereinstermine und Rad nicht.">
        <Toggle :model-value="garminWorkoutSync" label="Plan automatisch auf die Uhr" @update:model-value="toggleGarminWorkoutSync" />
    </FormRow>
    <p v-if="garminOfficialConnection && (!garminGranted || garminOfficialConnection.refresh_error)" class="px-4 py-3 text-[13px] leading-snug"
        :class="garminOfficialConnection.refresh_error ? 'text-danger' : 'text-ink-3'">
        <template v-if="garminOfficialConnection.refresh_error">Garmin nimmt die Verbindung nicht mehr an. Bitte trennen und neu verbinden.</template>
        <template v-else>Garmin hat Zone3 keine Daten freigegeben. In der Garmin Connect App unter Einstellungen → Verbundene Apps → Zone3 die Schalter einschalten, oder hier trennen und beim erneuten Verbinden alle Freigaben aktivieren.</template>
    </p>
    <p v-if="garmin.status" class="px-4 py-3 text-[13px]"
        :class="garmin.status.type === 'error' ? 'text-danger' : 'text-success-ink'">{{ garmin.status.message }}</p>
</template>
