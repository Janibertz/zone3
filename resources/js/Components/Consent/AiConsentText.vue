<script setup>
/**
 * Erklärung und Haken zur Übermittlung an OpenAI — im Onboarding (Coach)
 * und im Sheet für ältere Konten derselbe Wortlaut.
 */
const CONSENT = 'Ich willige ein, dass Zone3 diese Daten an OpenAI übermittelt.';

const checked = defineModel({ type: Boolean, default: false });

defineProps({
    /**
     * Nur ein Teil: `text` die Erklärung, `check` der Haken. Im Onboarding
     * steht die Erklärung im Fluss und der Haken fest über dem Knopf — unter
     * der Liste lag er hinter der Knopfleiste, und der Knopf blieb ohne
     * sichtbaren Grund gesperrt (Design-Prüfung, Befund 03).
     */
    only: { type: String, default: null },
    /**
     * `card`: der Haken als große Karte mit eigenem Kästchen (Onboarding mit
     * einer Frage je Seite). Der Wortlaut bleibt derselbe.
     */
    tone: { type: String, default: null },
});
</script>

<template>
    <div class="space-y-3">
        <p v-if="only !== 'check'" class="text-[15px] leading-snug text-ink-2">
            Plan, Auswertungen und die Antworten deines Coachs schreibt ein KI-Modell von <strong class="text-ink">OpenAI</strong>.
            Dafür schickt Zone3 bei jeder Anfrage die Daten, die die Aufgabe braucht: Trainings, Ziele, Tagesform,
            deine Nachrichten an den Coach und, wenn du sie verbunden hast, Erholungswerte deiner Uhr.
            OpenAI trainiert damit keine Modelle.
        </p>
        <label v-if="only !== 'text' && tone === 'card'" class="flex cursor-pointer items-start gap-3 rounded-[24px] bg-surface px-5 py-4">
            <input v-model="checked" type="checkbox" class="peer sr-only">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[8px] border-2 border-accent text-transparent peer-checked:bg-accent peer-checked:text-[#0B0B12] peer-focus-visible:ring-2 peer-focus-visible:ring-accent/50" aria-hidden="true">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7" /></svg>
            </span>
            <span class="text-[15px] font-bold leading-snug text-ink">{{ CONSENT }}
                <a href="/privacy#ki" target="_blank" class="text-accent">Mehr in der Datenschutzerklärung</a>
            </span>
        </label>
        <label v-else-if="only !== 'text'" class="flex cursor-pointer items-start gap-3 rounded-field bg-surface-2 px-4 py-3">
            <input v-model="checked" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-line-strong text-accent focus:ring-accent/40">
            <span class="text-[15px] leading-snug text-ink">
                {{ CONSENT }}
                <a href="/privacy#ki" target="_blank" class="text-accent">Mehr in der Datenschutzerklärung</a>
            </span>
        </label>
    </div>
</template>
