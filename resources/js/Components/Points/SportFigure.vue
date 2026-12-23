<script setup>
/**
 * Die Figur einer Sportart aus den Daten von `AvatarShop::figure()`.
 */
import AvatarFigure from '@/Components/Points/AvatarFigure.vue';
import RiderFigure from '@/Components/Points/RiderFigure.vue';
import SwimmerFigure from '@/Components/Points/SwimmerFigure.vue';

defineProps({
    sport: { type: String, required: true },
    figure: { type: Object, required: true },
    stage: { type: Boolean, default: true },
});
</script>

<template>
    <RiderFigure v-if="sport === 'bike'" v-bind="figure" :stage="stage" />
    <SwimmerFigure v-else-if="sport === 'swim'" v-bind="figure" />
    <AvatarFigure v-else v-bind="figure" :stage="stage" />
</template>
