<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SportHero from '@/Components/Training/SportHero.vue';
import ChoiceChips from '@/Components/Training/ChoiceChips.vue';
import SavedToast from '@/Components/Training/SavedToast.vue';
import { useAutosave, useFieldFocus, DAY_KEYS, DAY_SHORT } from '@/Composables/useTrainingSetup';

/**
 * „Rad“ unter Ich (Mockup „Rad“): große Karte mit Schalter, FTP, wofür, wie
 * oft, welche Tage, Saison. Sichert ohne Knopf über `onboarding.bike`; mit
 * laufendem Plan rechnet der Server gleich neu, die Einheit von heute bleibt.
 */
const props = defineProps({
    bike:          { type: Object, required: true },
    ftpSuggestion: { type: Object, default: null },
    indoor:        { type: Array, default: () => [] },
});

useFieldFocus();

const state = ref({ ...props.bike, bike_preferred_days: [...(props.bike.bike_preferred_days ?? [])] });
const { toast, undo } = useAutosave('onboarding.bike', state, {
    payload: (s) => ({ ...s, ftp: s.ftp || null }),
    savedText: 'Gesichert. Ab morgen im Plan.',
    onSaved: () => router.reload({ only: ['ftpSuggestion'] }),
});

// Die FTP wird erst beim Verlassen des Felds übernommen: „2“ auf dem Weg zu
// „250“ wäre sonst ein Fehler.
const ftpText = ref(state.value.ftp ? String(state.value.ftp) : '');
const ftpError = ref('');
function commitFtp() {
    const text = ftpText.value.trim();
    if (text === '') { ftpError.value = ''; state.value.ftp = null; return; }
    const n = Number(text);
    if (!Number.isInteger(n) || n < 50 || n > 600) {
        ftpError.value = 'Bitte eine Zahl zwischen 50 und 600 Watt.';
        return;
    }
    ftpError.value = '';
    state.value.ftp = n;
}
function takeSuggestion() {
    ftpText.value = String(props.ftpSuggestion.estimate);
    commitFtp();
}
const showSuggestion = computed(() => props.ftpSuggestion && state.value.ftp !== props.ftpSuggestion.estimate);

const SEASONS = { winter: 'Nov bis März', all_year: 'Ganzes Jahr' };
// Kurz für die große Zahl oben, wie im Mockup („Winter“).
const SEASON_SHORT = { winter: 'Winter', all_year: 'Ganzjährig' };
const PURPOSES = [
    { value: 'easy',      label: 'Locker' },
    { value: 'intervals', label: 'Intervalle' },
    { value: 'both',      label: 'Beides' },
];

const stats = computed(() => [
    { label: 'FTP', value: state.value.ftp ? `${state.value.ftp} W` : '–' },
    { label: 'Pro Woche', value: state.value.bike_enabled ? `bis ${state.value.bike_max_per_week}×` : '–' },
    { label: 'Saison', value: SEASON_SHORT[state.value.bike_season] ?? '–' },
]);

const goesTo = computed(() => props.indoor.length ? props.indoor.join(' und ') : 'Zwift');
</script>

<template>
    <Head title="Rad" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas pb-10">
            <div class="mx-auto max-w-2xl space-y-6 px-4 pt-3 lg:px-8 lg:pt-8">
                <SportHero name="Rad" :subtitle="`Zusätzlich zum Laufen · geht zu ${goesTo}`"
                    gradient="linear-gradient(135deg,#BF5AF2,#7D2BB8)" sport="bike" :back="route('more')"
                    v-model:on="state.bike_enabled" :stats="stats" />

                <div v-if="showSuggestion" class="rounded-card bg-surface p-4">
                    <p class="text-[17px] font-semibold">⚡ {{ ftpSuggestion.current ? 'Deine FTP wirkt zu niedrig' : 'FTP aus deinen Fahrten' }}</p>
                    <p class="mt-1 text-[15px] leading-snug text-ink-2">
                        „{{ ftpSuggestion.activity_name }}“ am {{ ftpSuggestion.date }} spricht für mindestens
                        <span class="font-semibold tabular-nums">{{ ftpSuggestion.estimate }} W</span><template v-if="ftpSuggestion.current">, eingetragen sind {{ ftpSuggestion.current }} W</template>.
                    </p>
                    <button type="button" class="mt-3 rounded-full bg-accent px-4 py-2 text-[15px] font-semibold text-on-accent active:scale-[0.97]"
                        @click="takeSuggestion">Auf {{ ftpSuggestion.estimate }} W setzen</button>
                </div>

                <div data-feld="ftp" class="rounded-card bg-surface p-4">
                    <label for="ftp" class="text-[13px] font-semibold uppercase tracking-wide text-ink-3">FTP</label>
                    <div class="mt-1 flex items-baseline gap-2">
                        <input id="ftp" v-model="ftpText" inputmode="numeric" placeholder="z. B. 230"
                            class="w-32 border-0 bg-transparent p-0 font-rounded text-[34px] font-extrabold tabular-nums focus:ring-0"
                            @blur="commitFtp" @keydown.enter.prevent="$event.target.blur()" />
                        <span class="text-[17px] text-ink-3">Watt</span>
                    </div>
                    <p v-if="ftpError" class="z-error mt-1">{{ ftpError }}</p>
                    <p v-else class="mt-1 text-[13px] text-ink-3">
                        Freiwillig. Die Einheiten stehen in % FTP, mit FTP zeigt Zone3 auch Watt.
                    </p>
                </div>

                <p v-if="!state.bike_enabled" class="mx-1 text-[15px] text-ink-3">
                    Aus. Schalte Rad oben ein, dann plant Zone3 Radeinheiten zusätzlich zum Laufen. Eigene Rad-Workouts gehen auch ohne.
                </p>

                <template v-else>
                    <ChoiceChips data-feld="rad-zweck" v-model="state.bike_purpose" label="Wofür" :options="PURPOSES" />
                    <ChoiceChips data-feld="rad-anzahl" v-model="state.bike_max_per_week" label="Höchstens pro Woche"
                        :options="[1, 2, 3, 4].map(n => ({ value: n, label: `${n}×` }))" />
                    <ChoiceChips data-feld="rad-tage" v-model="state.bike_preferred_days" multiple label="Am liebsten"
                        :options="DAY_KEYS.map((k, i) => ({ value: k, label: DAY_SHORT[i] }))" />
                    <ChoiceChips data-feld="rad-saison" v-model="state.bike_season" label="Saison"
                        :options="Object.entries(SEASONS).map(([value, label]) => ({ value, label }))" />
                    <p class="mx-1 text-[13px] text-ink-3">
                        Rad kommt zusätzlich zum Laufen, an Tagen mit freier Zeit. Nur in einer Entlastungswoche ersetzt es einen lockeren Lauf.
                        Den langen Lauf, Schwelle und Rennen ersetzt es nie.
                    </p>
                    <p class="mx-1 text-[13px] text-ink-3">
                        <template v-if="indoor.length">Deine Radeinheiten kommen von selbst zu {{ goesTo }}.</template>
                        <template v-else>Jede Radeinheit lässt sich als Zwift-Datei laden. Von selbst geht es über intervals.icu oder ROUVY unter
                            <Link :href="route('more.devices')" class="font-semibold text-accent">Geräte &amp; Apps</Link>.</template>
                    </p>
                </template>
            </div>
        </div>

        <SavedToast :show="toast.show" :text="toast.text" :note="toast.note" :undo="toast.undo" :error="toast.error"
            @undo="undo" @hide="toast.show = false" />
    </AuthenticatedLayout>
</template>
