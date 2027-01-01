<script setup>
/**
 * COROS verbinden, „Plan auf die Uhr“, „Daten übernehmen“ und trennen
 * (Zeilen einer FormGroup). Eine Stelle für Profil und die Seite „COROS“
 * unter Geräte & Apps (Navigation, Teil 2, 01.01.2027).
 */
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import FormRow from '@/Components/UI/FormRow.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';

const props = defineProps({
    /** `coros` aus `ConnectionProps`. */
    coros: { type: Object, required: true },
});

const corosConnection = computed(() => props.coros?.connection ?? null);
const corosBusy = ref(false);
const corosWorkoutSync = ref(props.coros?.connection?.workout_sync ?? true);
// Daten von COROS nur mit Einwilligung (COROS-Bedingung). Beim Verbinden
// freiwillig — ohne Haken gehen nur Workouts auf die Uhr.
const corosConsent = ref(false);
const corosReadsData = ref(props.coros?.connection?.reads_data ?? false);
watch(() => props.coros?.connection?.reads_data, (v) => { corosReadsData.value = !!v; });
function connectCoros() {
    corosBusy.value = true;
    router.post(route('coros.connect'), { ai_consent: corosConsent.value }, { onFinish: () => { corosBusy.value = false; } });
}
function toggleCorosDataImport() {
    const enabled = !corosReadsData.value;
    corosReadsData.value = enabled;
    router.patch(route('coros.data-import'), { enabled, ai_consent: enabled }, {
        preserveScroll: true,
        onError: () => { corosReadsData.value = !enabled; },
    });
}
function disconnectCoros() {
    corosBusy.value = true;
    router.delete(route('coros.connection.destroy'), {
        preserveScroll: true,
        onFinish: () => { corosBusy.value = false; },
    });
}
function toggleCorosWorkoutSync() {
    const enabled = !corosWorkoutSync.value;
    corosWorkoutSync.value = enabled;
    router.patch(route('coros.workout-sync'), { enabled }, {
        preserveScroll: true,
        onError: () => { corosWorkoutSync.value = !enabled; },
    });
}
</script>

<template>
    <!-- COROS (MCP): Workouts auf die Uhr, mit Einwilligung Erholungswerte. -->
    <template v-if="coros.available">
        <div id="conn-coros" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
            <span class="min-w-0 flex-1">
                <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="coros" :height="18" /></span>
                <span class="block text-[13px] leading-snug" :class="corosConnection?.refresh_error ? 'text-danger' : 'text-ink-3'">
                    <template v-if="corosConnection?.refresh_error">COROS nimmt die Verbindung nicht mehr an</template>
                    <template v-else-if="corosConnection">Verbunden · Workouts auf die Uhr<template v-if="corosReadsData"> · Aktivitäten und Erholung</template></template>
                    <template v-else>Nicht verbunden</template>
                </span>
            </span>
            <button v-if="corosConnection" type="button" :disabled="corosBusy" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="disconnectCoros">
                {{ corosBusy ? 'Trenne …' : 'Trennen' }}
            </button>
            <button v-else type="button" :disabled="corosBusy" class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40" @click="connectCoros">Verbinden</button>
        </div>
        <FormRow v-if="corosConnection" label="Plan auf die Uhr"
            hint="Die Läufe von heute und morgen stehen im COROS-Trainingskalender. Ändert sich der Plan, zieht die Einheit nach; fällt sie weg, steht dort „Entfällt“ (löschen kann Zone3 in COROS nicht). Vereinstermine, Rad und Kraft nicht.">
            <Toggle :model-value="corosWorkoutSync" label="Plan automatisch auf die COROS-Uhr" @update:model-value="toggleCorosWorkoutSync" />
        </FormRow>
        <FormRow v-if="corosConnection" label="Daten übernehmen"
            hint="Aktivitäten (alle 15 Minuten) sowie Schlaf, HRV, Ruhepuls, Stress, Schritte und VO2max (stündlich) von COROS. Mit dem Einschalten willigst du ein, dass Zone3 diese Daten für Plan, Auswertungen und Coach an OpenAI übermittelt; sie werden nicht zum Training von KI-Modellen verwendet. Ausschalten widerruft und löscht die übernommenen Aktivitäten und Werte.">
            <Toggle :model-value="corosReadsData" label="Daten von COROS übernehmen" @update:model-value="toggleCorosDataImport" />
        </FormRow>
        <div v-if="!corosConnection" class="space-y-2 px-4 pb-3">
            <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                <input v-model="corosConsent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                <span>
                    Auch Daten übernehmen: Ich willige ein, dass Zone3 meine COROS-Daten (Aktivitäten, Schlaf, HRV, Ruhepuls) für Plan, Auswertungen und Coach an OpenAI übermittelt.
                    Nicht zum Training von KI-Modellen. Widerruf jederzeit im Profil.
                    <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                </span>
            </label>
            <p class="text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei COROS. Ohne Haken schreibt Zone3 nur deine Läufe in den COROS-Kalender.</p>
        </div>
        <p v-if="coros.status" class="px-4 py-3 text-[13px]"
            :class="coros.status.type === 'error' ? 'text-danger' : 'text-success-ink'">{{ coros.status.message }}</p>
    </template>
</template>
