<script setup>
import { computed } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { answerRunClash, useRunClashState } from '@/Composables/useRunClash';

/** „Tauschen oder zusätzlich?“, wenn am Zieltag schon ein Lauf steht (siehe useRunClash). */
const state = useRunClashState();

function dayName(iso) {
    if (!iso) return '';
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    const date = new Date(y, m - 1, d);
    const weekday = date.toLocaleDateString('de-DE', { weekday: 'long' });
    const month = date.toLocaleDateString('de-DE', { month: 'long' });
    // Tag und Monat brechen nicht getrennt um (geschütztes Leerzeichen).
    return `${weekday}, ${d}.\u00a0${month}`;
}

const to = computed(() => dayName(state.date));
const from = computed(() => dayName(state.from));
</script>

<template>
    <AppSheet dialog :show="state.open" :title="state.clash?.race ? 'An dem Tag ist dein Rennen' : 'Tauschen oder zusätzlich?'" @close="answerRunClash(null)">
        <div data-run-clash>
            <p class="text-[15px] leading-relaxed text-ink-2">
                <template v-if="(state.clash?.runs ?? 1) > 1">Am {{ to }}, stehen schon {{ state.clash.runs }} Läufe, darunter „{{ state.clash.title }}“.</template>
                <template v-else>Am {{ to }}, steht schon „{{ state.clash?.title }}“.</template>
                <template v-if="state.clash?.race"> Am Renntag kommt kein Lauf dazu. Wähl einen anderen Tag.</template>
                <template v-else-if="!state.clash?.swap"> Tauschen geht hier nicht, die Einheit kann nur dazukommen.</template>
            </p>
            <div class="mt-4 space-y-3">
                <button
                    v-if="state.clash?.swap"
                    type="button"
                    data-run-clash-swap
                    class="block w-full rounded-card bg-surface-2 p-4 text-left active:scale-[0.98]"
                    @click="answerRunClash('swap')"
                >
                    <span class="block text-[17px] font-semibold text-ink">Tauschen</span>
                    <span class="mt-0.5 block text-[13px] text-ink-3">„{{ state.clash?.title }}“ kommt auf den {{ from }}.</span>
                </button>
                <button
                    v-if="!state.clash?.race"
                    type="button"
                    data-run-clash-extra
                    class="block w-full rounded-card bg-surface-2 p-4 text-left active:scale-[0.98]"
                    @click="answerRunClash('extra')"
                >
                    <span class="block text-[17px] font-semibold text-ink">Zusätzlich</span>
                    <span class="mt-0.5 block text-[13px] text-ink-3">{{ (state.clash?.runs ?? 1) > 1 ? 'Alle Läufe stehen' : 'Beide Läufe stehen' }} dann am {{ to }}.</span>
                </button>
            </div>
        </div>
        <template #footer>
            <AppButton variant="secondary" block @click="answerRunClash(null)">Abbrechen</AppButton>
        </template>
    </AppSheet>
</template>
