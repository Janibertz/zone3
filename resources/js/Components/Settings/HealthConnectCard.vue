<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { syncHealthConnect, useHealthConnect } from '@/Composables/usePhoneHealth';
import { isAndroidApp } from '@/Composables/useNativeApp';
import { fmtNum } from '@/Composables/useFormat';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';

/**
 * Health Connect im Profil unter Verbindungen und im Onboarding (seit
 * 08.12.2026, das Gegenstück zu Apple Health in der Android-App).
 *
 * Health Connect misst selbst nichts: es sammelt, was Apps wie Samsung
 * Health, Fitbit, Google Fit oder die App einer Uhr dort ablegen. Zone3 liest
 * nur, mit Freigabe im Dialog von Android und eigenem Haken fürs Übertragen.
 * Im Browser gibt es Health Connect nicht; dort steht die Karte nur, solange
 * übertragen wird, damit man es auch dort beenden kann.
 */
const props = defineProps({
    state:          { type: Object, default: () => ({ consent_at: null, watch_metrics: false, synced_at: null }) },
    activitySource: { type: String, default: null },
    // Wo die Wahl der Aktivitätsquelle steht (im Onboarding nicht „unten“).
    sourceHint:     { type: String, default: null },
});

const PLAY_URL = 'https://play.google.com/store/apps/details?id=com.google.android.apps.healthdata';

const page = usePage();
const native = isAndroidApp();
const health = useHealthConnect();
const consent = ref(false);
const saving = ref(false);
const syncNote = ref(null);

const consented = computed(() => !!props.state?.consent_at);
const readable = computed(() => native && health.supported.value && health.available.value);
// Health Connect sagt, was erlaubt ist: eine leere Liste heißt „nichts“.
const nothingGranted = computed(() => Array.isArray(health.granted.value) && health.granted.value.length === 0);
const needsUpdate = computed(() => /update/i.test(health.reason.value ?? ''));

onMounted(async () => {
    if (await health.check() && health.asked.value && !nothingGranted.value) health.load();
});

function sleepLabel(min) {
    if (min == null) return '–';
    return `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}`;
}

function dayLabel(date) {
    return new Date(`${date}T12:00:00`).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' });
}

const num = (v, digits = 0) => (v == null ? '–' : fmtNum(v, digits));

const latestVo2 = computed(() => health.days.value.find((d) => d.vo2max != null) ?? null);

async function settings() {
    await health.openSettings();
}

function setConsent(enabled) {
    saving.value = true;
    router.patch(route('health-connect.consent'), { enabled, ai_consent: enabled }, {
        preserveScroll: true,
        // Im Onboarding bliebe sonst nicht der Verbinden-Schritt stehen.
        preserveState: true,
        onSuccess: async () => {
            if (!enabled) return;
            syncNote.value = 'Wird übertragen …';
            try {
                const res = await syncHealthConnect(page.props.auth?.healthConnect, { force: true });
                const days = Object.values(res?.metrics?.written ?? {}).reduce((a, b) => Math.max(a, b), 0);
                const runs = res?.workouts?.outcomes?.imported ?? 0;
                syncNote.value = `Übertragen: ${days} ${days === 1 ? 'Tag' : 'Tage'} Erholung` + (res?.workouts ? `, ${runs} neue Trainings.` : '.');
            } catch {
                syncNote.value = 'Übertragen hat nicht geklappt. Zone3 versucht es beim nächsten Öffnen wieder.';
            }
        },
        onFinish: () => { saving.value = false; },
    });
}
</script>

<template>
    <div>
        <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
            <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-white ring-1 ring-line" aria-hidden="true">
                <img src="/images/brands/health-connect.png" alt="" class="h-[20px] w-[20px]" draggable="false" />
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-[17px] text-ink">Health Connect</span>
                <span class="block text-[13px] leading-snug text-ink-3">
                    <template v-if="consented">Wird an Zone3 übertragen</template>
                    <template v-else-if="!native">Nur in der Android-App</template>
                    <template v-else-if="!health.supported.value">Erst mit der neuesten App aus dem Play Store</template>
                    <template v-else-if="!health.available.value && needsUpdate">Health Connect braucht ein Update</template>
                    <template v-else-if="!health.available.value">Health Connect fehlt auf diesem Gerät</template>
                    <template v-else-if="nothingGranted">Nichts freigegeben</template>
                    <template v-else-if="health.asked.value">Vorschau · noch nicht übertragen</template>
                    <template v-else>Nicht freigegeben</template>
                </span>
            </span>
            <a v-if="native && health.supported.value && !health.available.value" :href="PLAY_URL" target="_blank" rel="noopener"
                class="shrink-0 text-[17px] text-accent active:opacity-60">
                {{ needsUpdate ? 'Aktualisieren' : 'Installieren' }}
            </a>
            <button v-else-if="readable && (!health.asked.value || nothingGranted)" type="button"
                :disabled="health.busy.value"
                class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40"
                @click="health.connect()">
                Einrichten
            </button>
            <button v-else-if="readable" type="button"
                :disabled="health.busy.value"
                class="shrink-0 text-[17px] text-accent active:opacity-60 disabled:opacity-40"
                @click="health.load()">
                {{ health.busy.value ? 'Lese …' : 'Neu lesen' }}
            </button>
        </div>

        <p v-if="native && health.supported.value && !health.available.value" class="px-4 pb-3 text-[13px] leading-snug text-ink-3">
            Health Connect ist ab Android 14 eingebaut, davor eine App von Google im Play Store. Danach hier wieder öffnen.
        </p>

        <p v-if="readable && (!health.asked.value || nothingGranted)" class="px-4 pb-3 text-[13px] leading-snug text-ink-3">
            Zone3 liest Schlaf, HRV, Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz und deine Trainings mit Herzfrequenz und Strecke, sonst nichts, und schreibt nichts zurück. Android fragt dich gleich, welche Werte du erlaubst.
        </p>

        <template v-if="readable && health.asked.value && !nothingGranted">
            <p v-if="health.error.value" class="px-4 pb-3 text-[13px] text-danger">{{ health.error.value }}</p>
            <div v-else-if="health.days.value.length" class="px-4 pb-3">
                <table class="w-full text-[13px] tabular-nums">
                    <thead class="text-ink-3">
                        <tr>
                            <th class="py-1 text-left font-normal">Tag</th>
                            <th class="py-1 text-right font-normal">Schlaf</th>
                            <th class="py-1 text-right font-normal">HRV</th>
                            <th class="py-1 text-right font-normal">Ruhe</th>
                            <th class="py-1 text-right font-normal">SpO₂</th>
                            <th class="py-1 text-right font-normal">Atem</th>
                        </tr>
                    </thead>
                    <tbody class="text-ink">
                        <tr v-for="d in health.days.value" :key="d.date" class="border-t border-line">
                            <td class="py-1.5">{{ dayLabel(d.date) }}</td>
                            <td class="py-1.5 text-right">{{ sleepLabel(d.sleep_min) }}</td>
                            <td class="py-1.5 text-right">{{ num(d.hrv_ms) }}</td>
                            <td class="py-1.5 text-right">{{ num(d.resting_hr) }}</td>
                            <td class="py-1.5 text-right">{{ num(d.spo2) }}</td>
                            <td class="py-1.5 text-right">{{ num(d.respiration, 1) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="mt-2 text-[13px] leading-snug text-ink-3">
                    Schlaf in h:mm, HRV in ms (RMSSD), Ruhepuls in bpm, Blutsauerstoff in %, Atemzüge pro Minute.
                    <template v-if="latestVo2">VO2max {{ num(latestVo2.vo2max, 1) }} ({{ dayLabel(latestVo2.date) }}).</template>
                </p>
            </div>
            <p v-else-if="!health.busy.value" class="px-4 pb-3 text-[13px] leading-snug text-ink-3">
                Keine Werte aus den letzten sieben Tagen. Health Connect misst selbst nichts: die Werte kommen von einer App wie Samsung Health, Fitbit, Google Fit oder der App deiner Uhr, und die muss in Health Connect Daten teilen. Trainings überträgt Zone3 trotzdem, sobald welche da sind.
            </p>
            <button v-if="!health.busy.value" type="button" class="px-4 pb-3 text-[15px] text-accent active:opacity-60" @click="settings">
                Health-Connect-Einstellungen
            </button>

            <!-- Übertragen: eigener Haken, die Werte gehen in die Prompts. -->
            <div v-if="!consented" class="space-y-3 px-4 pb-4">
                <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                    <input v-model="consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                    <span>
                        Ich willige ein, dass Zone3 diese Werte und meine Trainings aus Health Connect speichert und für Plan, Auswertungen und Coach an OpenAI übermittelt.
                        Nicht zum Training von KI-Modellen. Widerruf jederzeit hier.
                        <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                    </span>
                </label>
                <button type="button" :disabled="!consent || saving"
                    class="w-full rounded-[12px] bg-accent py-3 text-[17px] font-semibold text-on-accent active:opacity-80 disabled:opacity-40"
                    @click="setConsent(true)">
                    An Zone3 übertragen
                </button>
            </div>
        </template>

        <p v-if="readable && nothingGranted" class="px-4 pb-3 text-[13px] leading-snug text-ink-3">
            Android fragt nach zweimal „Nicht zulassen“ nicht mehr. Dann in den
            <button type="button" class="text-accent active:opacity-60" @click="settings">Health-Connect-Einstellungen</button>
            unter App-Berechtigungen → Zone3 erlauben.
        </p>

        <div v-if="consented" class="space-y-2 px-4 pb-4 text-[13px] leading-snug text-ink-3">
            <p v-if="syncNote" class="text-ink-2">{{ syncNote }}</p>
            <p v-if="state.watch_metrics">Deine Erholungswerte kommen von deiner Uhr, die hat Vorrang. Aus Health Connect kommen nur Trainings, wenn Health Connect die Aktivitätsquelle ist.</p>
            <p v-else>Schlaf, HRV, Ruhepuls, VO2max, Blutsauerstoff und Atemfrequenz gehen beim Öffnen der App an Zone3.</p>
            <p v-if="activitySource === 'health_connect'">Deine Trainings kommen aus Health Connect.</p>
            <p v-else-if="sourceHint">{{ sourceHint }}</p>
            <p v-else>Trainings aus Health Connect übernimmt Zone3, wenn du unten bei „Aktivitäten kommen von“ Health Connect wählst.</p>
            <p v-if="!native">Übertragen wird nur aus der Android-App.</p>
            <button type="button" :disabled="saving" class="text-[15px] text-danger active:opacity-60 disabled:opacity-40" @click="setConsent(false)">
                Übertragung beenden
            </button>
            <p>Beenden löscht die Erholungswerte aus Health Connect in Zone3. Übernommene Trainings bleiben.</p>
        </div>
    </div>
</template>
