<script setup>
/**
 * Die kleine Karte einer geteilten Einheit (Mockup „Teilen-Blatt“, „An
 * Freunde senden“): Typ und Zone, Titel, Tag, Profil, Zahlen und der
 * Ablauf in einer Zeile.
 */
import { computed } from 'vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { typeLine, typeClass, numbers, compactLine } from '@/Composables/useShareCard';

const props = defineProps({
    card: { type: Object, required: true },
    meta: { type: String, default: null },
});

const nums = computed(() => numbers(props.card));
const line = computed(() => compactLine(props.card));
</script>

<template>
    <div class="space-y-2 rounded-card bg-surface p-3.5" data-testid="share-mini-card">
        <p class="text-[13px] font-semibold" :class="typeClass(card)">{{ typeLine(card) }}</p>
        <p class="text-[19px] font-bold leading-tight tracking-[-0.02em] text-ink">{{ card.title }}</p>
        <p v-if="meta" class="text-[14px] text-ink-2">{{ meta }}</p>
        <StepProfile v-if="card.steps?.length" :steps="card.steps" :height="34" />
        <div class="flex flex-wrap gap-x-3.5 gap-y-1 font-rounded text-[15px] font-semibold tabular-nums text-ink">
            <span v-for="n in nums" :key="n">{{ n }}</span>
            <span v-if="line" class="font-medium text-ink-2">{{ line }}</span>
        </div>
    </div>
</template>
