<script setup>
import ActivitiesViewSwitch from '@/Components/Activities/ActivitiesViewSwitch.vue';

/**
 * Der eine Kopf des Tabs Aktivitäten (Navigation, Teil 1, nur mit Vorschau),
 * wie `PlanTabHeader` für Woche, Monat und Rennen: kleine Zeile über dem
 * Titel, „Aktivitäten“ 38 px, rechts die Aktionen der Ansicht (Slot
 * `action`), darunter „Liste | Statistik“. Liste und Statistik tragen ihn
 * beide, damit Titel und Schalter beim Wechsel nicht springen.
 *
 * Ab `lg` eine Zeile: Titel links, rechts der Schalter und die Aktionen.
 */
defineProps({
    /** `list` oder `stats`. */
    active:  { type: String, required: true },
    /** Die kleine Zeile über dem Titel; ohne bleibt ihr Platz frei. */
    eyebrow: { type: String, default: null },
    /** Dieselbe Breite wie der Inhalt darunter. */
    width:   { type: String, default: null },
});
</script>

<template>
    <div data-testid="activities-tab-header" :data-active="active"
        class="flex flex-col gap-4 px-4 pb-1 pt-2 lg:flex-row lg:items-end lg:gap-2.5 lg:px-8 lg:pb-3 lg:pt-7"
        :class="width ? ['mx-auto w-full', width] : null">
        <div class="flex min-h-[55px] items-end justify-between gap-3 lg:contents">
            <div class="min-w-0 lg:mr-auto">
                <p class="h-[14px] truncate text-[11px] font-extrabold uppercase leading-[14px] tracking-[0.08em] text-ink-3 lg:mb-1 lg:h-4 lg:text-[12px] lg:leading-4">{{ eyebrow }}</p>
                <h1 class="mt-[3px] text-[38px] font-black leading-none tracking-[-0.045em] text-ink lg:text-[46px]">Aktivitäten</h1>
            </div>
            <div class="flex h-11 shrink-0 items-center gap-1 lg:order-3 lg:gap-2.5">
                <slot name="action" />
            </div>
        </div>
        <ActivitiesViewSwitch :active="active" class="lg:order-2 lg:w-[320px] lg:shrink-0" />
    </div>
</template>
