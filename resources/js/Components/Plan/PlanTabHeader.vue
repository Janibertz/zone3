<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/UI/PageHeader.vue';
import PlanViewSwitch from '@/Components/Plan/PlanViewSwitch.vue';
import { usePreview } from '@/Composables/usePreview';

/**
 * Der Kopf des Plan-Tabs (Design-Prüfung Dezember 2026, Mockup „Plan Woche
 * und Monat“): oben das Ziel als kleine Zeile, der Titel „Plan“, rechts der
 * Weg zu den Rennen, darunter „Woche | Monat“.
 *
 * Derselbe Kopf auf der Planseite, im Kalender und auf „Noch kein Plan“,
 * damit der Wechsel zwischen Woche und Monat nichts verschiebt.
 *
 * In der Vorschau (`usePreview()`, Paket Plan des mutigen Designs) steht am
 * Telefon der Kopf des Boards „Plan“: Ziel als kleine Versalzeile, Titel 38 px,
 * „Rennen“ als Pille, der Schalter als Pille. Ab `lg` steht derselbe Kopf in
 * einer Zeile (Board „Desktop · Plan“, 24.12.2026).
 */
const preview = usePreview();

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
        <!--
            Ab `lg` (Board „Desktop · Plan“) eine Zeile: Titel links, rechts
            der Schalter, „Rennen“ und die Aktionen der Seite als Pillen.
        -->
        <div v-if="preview" data-testid="bold-plan-header"
            class="flex flex-col gap-4 px-4 pb-1 pt-2 lg:flex-row lg:items-end lg:gap-2.5 lg:px-8 lg:pb-3 lg:pt-7"
            :class="width ? ['mx-auto w-full', width] : null">
            <div class="flex items-end justify-between gap-3 lg:contents">
                <div class="min-w-0 lg:mr-auto">
                    <p v-if="eyebrow" class="truncate text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3 lg:mb-1 lg:text-[12px]">{{ eyebrow }}</p>
                    <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink lg:text-[46px]">Plan</h1>
                </div>
                <div class="flex shrink-0 items-center gap-1 lg:order-3 lg:flex-row-reverse lg:gap-2.5">
                    <slot name="action" />
                    <Link :href="route('events.index')"
                        class="flex h-11 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97] lg:px-5">
                        Rennen
                    </Link>
                </div>
            </div>
            <PlanViewSwitch :active="active" bold class="lg:order-2 lg:w-[220px] lg:shrink-0" />
        </div>
        <div v-else>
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
    </div>
</template>
