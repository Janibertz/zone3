<script setup>
/**
 * Suunto verbinden (Profil → Verbindungen und Onboarding, 03.12.2026).
 *
 * Trainings mit Strecke, Runden und Puls, Schlaf, HRV, Ruhepuls und
 * Ressourcen; dazu legt Zone3 die Läufe der Woche als SuuntoPlus Guides auf
 * die Uhr. Die Verbindung gibt es nur mit Einwilligung. Trennen löscht
 * alles, was von Suunto kam, und nimmt die Guides von der Uhr.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppButton from '@/Components/UI/AppButton.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';

const props = defineProps({
    connection:     { type: Object, default: null },
    status:         { type: Object, default: null },
    allowDisconnect:{ type: Boolean, default: false },
    // Im Onboarding steht jede Uhr als eine Zeile; Einwilligung und Knopf
    // klappen erst beim Antippen auf (05.12.2026) — sieben offene Blöcke
    // untereinander waren ein Bildschirm voller Kleingedrucktem.
    collapsible:    { type: Boolean, default: false },
});

const consent = ref(false);
const busy    = ref(false);
const error   = ref('');
const linked  = computed(() => !!props.connection);
const open     = ref(false);
const showForm = computed(() => !linked.value && (!props.collapsible || open.value));

function connect() {
    if (!consent.value) return;
    busy.value = true;
    error.value = '';
    router.post(route('suunto.connect'), { ai_consent: true }, {
        onError: (e) => { error.value = e.ai_consent ?? 'Verbinden ging nicht.'; },
        onFinish: () => { busy.value = false; },
    });
}

function disconnect() {
    busy.value = true;
    router.delete(route('suunto.connection.destroy'), {
        preserveScroll: true,
        onFinish: () => { busy.value = false; },
    });
}
</script>

<template>
    <div id="conn-suunto" class="scroll-mt-[calc(4.5rem+env(safe-area-inset-top))]">
        <div class="flex min-h-[60px] items-center gap-3 px-4 py-2">
            <span class="min-w-0 flex-1">
                <span class="flex min-h-[24px] items-center pb-0.5"><PartnerLogo brand="suunto" :height="16" /></span>
                <span class="block text-[13px] leading-snug" :class="connection?.error ? 'text-danger' : 'text-ink-3'">
                    <template v-if="connection?.error">{{ connection.error }} · bitte trennen und neu verbinden</template>
                    <template v-else-if="linked">Verbunden{{ connection.device ? ` · ${connection.device}` : '' }} · Läufe als Guides auf der Uhr</template>
                    <template v-else>Trainings, Schlaf und HRV · Plan auf die Uhr</template>
                </span>
            </span>
            <button v-if="linked && allowDisconnect" type="button" :disabled="busy" class="shrink-0 text-[17px] text-danger active:opacity-60 disabled:opacity-40" @click="disconnect">
                {{ busy ? 'Trenne …' : 'Trennen' }}
            </button>
            <svg v-else-if="linked" class="h-5 w-5 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
            <button v-else-if="collapsible" type="button" :aria-expanded="open" class="shrink-0 text-[17px] text-accent active:opacity-60" @click="open = !open">
                {{ open ? 'Schließen' : 'Verbinden' }}
            </button>
        </div>

        <div v-if="showForm" class="space-y-3 px-4 pb-3">
            <label class="flex items-start gap-3 text-[15px] leading-snug text-ink-2">
                <input v-model="consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40" />
                <span>
                    Ich willige ein, dass Zone3 meine Suunto-Daten (Trainings mit Strecke, Runden und Herzfrequenz, Schlaf, HRV, Ruhepuls, Ressourcen) für Plan, Auswertungen und Coach an OpenAI übermittelt.
                    Nicht zum Training von KI-Modellen. Widerruf jederzeit durch Trennen.
                    <Link :href="route('privacy')" class="text-accent">Datenschutz</Link>
                </span>
            </label>
            <AppButton variant="secondary" block :loading="busy" :disabled="!consent" @click="connect">Mit Suunto verbinden</AppButton>
            <p v-if="error" class="text-[13px] text-danger">{{ error }}</p>
            <p class="text-[13px] leading-snug text-ink-3">Die Anmeldung läuft direkt bei Suunto. Zone3 holt die letzten sechs Wochen einmal mit und legt deine Läufe der nächsten sieben Tage als SuuntoPlus Guides auf die Uhr.</p>
        </div>

        <p v-if="linked && allowDisconnect" class="px-4 pb-3 text-[13px] leading-snug text-ink-3">
            Neue Trainings kommen Minuten nach dem Synchronisieren mit der Suunto-App. Die Läufe der Woche findest du auf der Uhr unter SuuntoPlus Guides. Trennen löscht alles, was von Suunto kam.
        </p>
        <p v-if="status" class="px-4 py-3 text-[13px]"
            :class="status.type === 'error' ? 'text-danger' : 'text-success-ink'">{{ status.message }}</p>
    </div>
</template>
