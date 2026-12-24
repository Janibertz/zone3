<script setup>
/**
 * „Wie gerechnet“ unter Soll und Ist: geplant gegen gelaufen als zwei Profile
 * und der Absatz zur Rechnung. Steht am Telefon aufgeklappt in der
 * `ScoreCard`, am Desktop unter dem Kopf.
 */
import StepProfile from '@/Components/UI/StepProfile.vue';

defineProps({
    execution: { type: Object, required: true },
});
</script>

<template>
    <div>
        <div class="space-y-2">
            <div class="grid grid-cols-[64px_minmax(0,1fr)] items-end gap-3">
                <span class="text-[13px] text-ink-3">geplant</span>
                <StepProfile :parts="execution.planned" :total="execution.total" :height="26" class="opacity-40" label="Ablauf geplant" />
            </div>
            <div class="grid grid-cols-[64px_minmax(0,1fr)] items-end gap-3">
                <span class="text-[13px] font-semibold text-ink">{{ execution.method === 'ride' ? 'gefahren' : 'gelaufen' }}</span>
                <StepProfile :parts="execution.actual" :total="execution.total" :height="26" :label="execution.method === 'ride' ? 'Ablauf gefahren' : 'Ablauf gelaufen'" />
            </div>
        </div>
        <p v-if="execution.method === 'ride'" class="mt-4 rounded-[14px] bg-surface-2 p-3 text-[13px] leading-snug text-ink-2">
            Zone3 Ride vergleicht je Abschnitt deine mittlere Leistung mit dem Ziel. Im Bereich (mindestens 3 % um das Ziel) ist ein Block 100.
            Darunter kostet jedes Prozent 5 Punkte, darüber sind die ersten 5 % frei, danach kostet jedes Prozent 2,5 Punkte.
            Was kürzer war als geplant, zählt anteilig. Die Blöcke zählen nach ihrer Dauer, Ein- und Ausfahren ein Fünftel,
            und nur, wenn sie deutlich zu hart waren.
        </p>
        <p v-else class="mt-4 rounded-[14px] bg-surface-2 p-3 text-[13px] leading-snug text-ink-2">
            Jede Runde der Uhr gehört zu einem Abschnitt des Plans. Im Pace-Bereich ist ein Block 100, jede Sekunde daneben kostet 8 Punkte,
            und was kürzer war als geplant, zählt anteilig. Die Blöcke zählen nach ihrer Dauer, Ein- und Auslaufen ein Fünftel —
            und nur, wenn sie mehr als 10 s zu schnell waren.
            <template v-if="execution.method === 'stream'">
                Deine Uhr hatte keine Runde je Abschnitt (etwa Autolap je Kilometer). Darum sind die Abschnitte
                der Reihe nach auf die Messpunkte gelegt, nach ihrer Strecke oder Zeit.
            </template>
        </p>
        <p v-if="execution.easy" class="mt-3 text-[13px] text-ink-3">{{ execution.easy }}</p>
    </div>
</template>
