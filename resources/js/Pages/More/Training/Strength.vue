<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SportHero from '@/Components/Training/SportHero.vue';
import ChoiceChips from '@/Components/Training/ChoiceChips.vue';
import SavedToast from '@/Components/Training/SavedToast.vue';
import { useAutosave, useFieldFocus } from '@/Composables/useTrainingSetup';

/**
 * „Kraft“ unter Ich (Konzept 3, wie die Rad-Karte). Sichert ohne Knopf; mit
 * laufendem Plan rechnet der Server gleich neu, die Einheit von heute bleibt.
 */
const props = defineProps({
    strength: { type: Object, required: true },
});

useFieldFocus();

const state = ref({ ...props.strength, strength_equipment: [...(props.strength.strength_equipment ?? [])] });
const { toast, undo } = useAutosave('onboarding.strength', state, {
    onSaved: () => router.reload({ only: ['strength'] }),
});

const LEVELS = { beginner: 'Anfänger', intermediate: 'Mittel', advanced: 'Fortgeschritten' };
const EQUIPMENT = [
    { value: 'bodyweight', label: 'Körpergewicht' },
    { value: 'band',       label: 'Band' },
    { value: 'kettlebell', label: 'Kettlebell' },
    { value: 'dumbbells',  label: 'Kurzhanteln' },
    { value: 'gym',        label: 'Fitnessstudio' },
];

const stats = computed(() => [
    { label: 'Pro Woche', value: state.value.strength_enabled ? `${state.value.strength_days_per_week}×` : '–' },
    { label: 'Stufe', value: LEVELS[state.value.strength_experience] ?? '–' },
    { label: 'Ausrüstung', value: String((state.value.strength_equipment ?? []).length || '–') },
]);
</script>

<template>
    <Head title="Kraft" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas pb-10">
            <div class="mx-auto max-w-2xl space-y-6 px-4 pt-3 lg:px-8 lg:pt-8">
                <SportHero name="Kraft" subtitle="Kraft und Rumpf · ergänzt das Laufen"
                    gradient="linear-gradient(135deg,#636366,#AEAEB2)" sport="strength" :back="route('more')"
                    v-model:on="state.strength_enabled" :stats="stats" />

                <p v-if="!state.strength_enabled" class="mx-1 text-[15px] text-ink-3">
                    Aus. Schalte Kraft oben ein, dann plant Zone3 Kraft und Rumpf zusätzlich zum Laufen, an Tagen, an denen es dem Laufen nicht im Weg steht.
                </p>

                <template v-else>
                    <ChoiceChips data-feld="kraft-tage" v-model="state.strength_days_per_week" label="Wie oft pro Woche"
                        :options="[1, 2, 3, 4].map(n => ({ value: n, label: `${n}×` }))" />
                    <ChoiceChips data-feld="kraft-stufe" v-model="state.strength_experience" label="Erfahrung"
                        :options="Object.entries(LEVELS).map(([value, label]) => ({ value, label }))" />
                    <ChoiceChips data-feld="kraft-ausruestung" v-model="state.strength_equipment" multiple label="Was du hast"
                        :options="EQUIPMENT" />
                    <p class="mx-1 text-[13px] text-ink-3">Zone3 wählt die Übungen passend zur Ausrüstung. Nie am Tag vor einem langen Lauf oder einer harten Einheit.</p>
                </template>
            </div>
        </div>

        <SavedToast :show="toast.show" :text="toast.text" :note="toast.note" :undo="toast.undo" :error="toast.error"
            @undo="undo" @hide="toast.show = false" />
    </AuthenticatedLayout>
</template>
