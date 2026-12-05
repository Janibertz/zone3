<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/UI/PageHeader.vue';
import PlanViewSwitch from '@/Components/Plan/PlanViewSwitch.vue';

/**
 * Der Kopf des Plan-Tabs (Design-Prüfung Dezember 2026, Mockup „Plan Woche
 * und Monat“): oben das Ziel als kleine Zeile, der Titel „Plan“, rechts der
 * Weg zu den Rennen, darunter „Woche | Monat“.
 *
 * Derselbe Kopf auf der Planseite, im Kalender und auf „Noch kein Plan“,
 * damit der Wechsel zwischen Woche und Monat nichts verschiebt.
 */
const props = defineProps({
    /**
     * Das Ziel des aktiven Plans (`name`, `event_date`, `goal_type`,
     * `block_number`) oder null ohne Plan. Die Zeile über dem Titel rechnet
     * der Kopf selbst, damit Woche und Monat dasselbe sagen.
     */
    event:  { type: Object, default: null },
    /** `week` oder `month`. */
    active: { type: String, required: true },
    /** Dieselbe Breite wie der Inhalt darunter, siehe `PageHeader`. */
    width:  { type: String, default: null },
});

/** „Halbmarathon Hannover · 11. April“, ohne Rennen „Fit bleiben · Block 2“. */
const eyebrow = computed(() => {
    const e = props.event;
    if (!e) return null;
    if (e.goal_type === 'open') return `${e.name} · Block ${e.block_number ?? 1}`;
    const day = new Date(e.event_date + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'long' });
    return `${e.name} · ${day}`;
});
</script>

<template>
    <div>
        <PageHeader :eyebrow="eyebrow" title="Plan" :width="width">
            <template #action>
                <div class="flex items-end gap-1">
                    <slot name="action" />
                    <Link :href="route('events.index')"
                        class="-mr-2 inline-flex items-center rounded-field px-2 pb-1 pt-3 text-[17px] text-accent transition-[opacity,transform] duration-150 ease-out-strong hover:opacity-70 active:scale-[0.97]">
                        Rennen
                    </Link>
                </div>
            </template>
        </PageHeader>
        <div class="px-4 pb-1 pt-1 lg:px-8" :class="width ? ['mx-auto', width] : null">
            <PlanViewSwitch :active="active" class="lg:max-w-xs" />
        </div>
    </div>
</template>
