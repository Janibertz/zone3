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
    return new Date(y, m - 1, d).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' });
}

const to = computed(() => dayName(state.date));
const from = computed(() => dayName(state.from));
</script>

<template>
    <AppSheet dialog :show="state.open" title="Dort steht schon ein Lauf" @close="answerRunClash(null)">
        <div data-run-clash>
            <p class="text-[15px] leading-relaxed text-ink-2">
                Am {{ to }} steht „{{ state.clash?.title }}“. Was soll mit den beiden Läufen passieren?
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
                    <span class="mt-0.5 block text-[13px] text-ink-3">„{{ state.clash?.title }}“ kommt auf {{ from }}.</span>
                </button>
                <button
                    type="button"
                    data-run-clash-extra
                    class="block w-full rounded-card bg-surface-2 p-4 text-left active:scale-[0.98]"
                    @click="answerRunClash('extra')"
                >
                    <span class="block text-[17px] font-semibold text-ink">Zusätzlich</span>
                    <span class="mt-0.5 block text-[13px] text-ink-3">Beide Läufe stehen am {{ to }}.</span>
                </button>
            </div>
        </div>
        <template #footer>
            <AppButton variant="secondary" block @click="answerRunClash(null)">Abbrechen</AppButton>
        </template>
    </AppSheet>
</template>
