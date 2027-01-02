<script setup>
import { computed } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { answerRunClash, useRunClashState } from '@/Composables/useRunClash';

/** „Tauschen oder zusätzlich?“, wenn am Zieltag schon ein Lauf steht (siehe useRunClash). */
const state = useRunClashState();

function localIso(offset = 0) {
    const d = new Date();
    d.setDate(d.getDate() + offset);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** Heute und morgen beim Namen, sonst Wochentag und Datum (Jan, 02.01.2027). */
function relative(iso) {
    const day = String(iso ?? '').slice(0, 10);
    if (day === localIso(0)) return 'heute';
    if (day === localIso(1)) return 'morgen';
    return null;
}

function dayName(iso) {
    if (!iso) return '';
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    const date = new Date(y, m - 1, d);
    const weekday = date.toLocaleDateString('de-DE', { weekday: 'long' });
    const month = date.toLocaleDateString('de-DE', { month: 'long' });
    // Tag und Monat brechen nicht getrennt um (geschütztes Leerzeichen).
    return `${weekday}, ${d}.\u00a0${month}`;
}

/** „am Samstag, 2. Januar“ bzw. „heute“ */
function at(iso) {
    return relative(iso) ?? `am ${dayName(iso)}`;
}

/** „auf den Samstag, 2. Januar“ bzw. „auf heute“ */
function onto(iso) {
    const rel = relative(iso);
    return rel ? `auf ${rel}` : `auf den ${dayName(iso)}`;
}

// Satzanfang: „Heute steht …“ bzw. „Am Samstag, 2. Januar, steht …“.
const toStart = computed(() => {
    const rel = relative(state.date);
    return rel ? rel[0].toUpperCase() + rel.slice(1) : `Am ${dayName(state.date)},`;
});
const toAt = computed(() => at(state.date));
const fromOnto = computed(() => onto(state.from));
</script>

<template>
    <AppSheet dialog :show="state.open" :title="state.clash?.race ? 'An dem Tag ist dein Rennen' : 'Tauschen oder zusätzlich?'" @close="answerRunClash(null)">
        <div data-run-clash>
            <p class="text-[15px] leading-relaxed text-ink-2">
                <template v-if="(state.clash?.runs ?? 1) > 1">{{ toStart }} stehen schon {{ state.clash.runs }} Läufe, darunter „{{ state.clash.title }}“.</template>
                <template v-else>{{ toStart }} steht schon „{{ state.clash?.title }}“.</template>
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
                    <span class="mt-0.5 block text-[13px] text-ink-3">„{{ state.clash?.title }}“ kommt {{ fromOnto }}.</span>
                </button>
                <button
                    v-if="!state.clash?.race"
                    type="button"
                    data-run-clash-extra
                    class="block w-full rounded-card bg-surface-2 p-4 text-left active:scale-[0.98]"
                    @click="answerRunClash('extra')"
                >
                    <span class="block text-[17px] font-semibold text-ink">Zusätzlich</span>
                    <span class="mt-0.5 block text-[13px] text-ink-3">{{ (state.clash?.runs ?? 1) > 1 ? 'Alle Läufe stehen' : 'Beide Läufe stehen' }} dann {{ toAt }}.</span>
                </button>
            </div>
        </div>
        <template #footer>
            <AppButton variant="secondary" block @click="answerRunClash(null)">Abbrechen</AppButton>
        </template>
    </AppSheet>
</template>
