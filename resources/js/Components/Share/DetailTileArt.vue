<script setup>
/**
 * Kleines Bild auf der Kachel „Mit Details“: Farbfläche, Titel, Runden als
 * Balken und Zeit je Zone. Nur Andeutung, keine echten Zahlen.
 */
defineProps({
    color: { type: String, default: '#FF4D6D' },
});
const bars = [0.55, 0.5, 0.62, 0.95, 0.35, 1, 0.4, 0.92, 0.6];
const zones = ['#8E8E98', '#2BD67B', '#2BD67B', '#FF9F0A', '#FF453A'];
</script>

<template>
    <span class="flex flex-col gap-[3px] overflow-hidden p-[6px]" :style="{ background: color || '#FF4D6D' }" aria-hidden="true">
        <span class="flex items-center justify-between">
            <span class="h-[4px] w-[18px] rounded-full bg-[#0B0B12]/25" />
            <span class="text-[6px] font-black leading-none text-[#0B0B12]">Zone3<span class="text-[#0A84FF]">.</span></span>
        </span>
        <span class="mt-[2px] h-[5px] w-[30px] rounded-full bg-[#0B0B12]" />
        <span class="flex gap-[4px]">
            <span class="h-[7px] w-[10px] rounded-[2px] bg-[#0B0B12]" />
            <span class="h-[7px] w-[10px] rounded-[2px] bg-[#0B0B12]" />
            <span class="h-[7px] w-[10px] rounded-[2px] bg-[#0B0B12]" />
        </span>
        <span class="mt-[2px] flex flex-1 flex-col justify-center gap-[2px] rounded-[4px] bg-[#0B0B12] p-[3px]">
            <span v-for="(b, i) in bars" :key="i" class="h-[2px] rounded-full"
                :style="{ width: `${b * 100}%`, background: b > 0.85 ? '#FF453A' : (b > 0.58 ? '#2BD67B' : '#8E8E98') }" />
        </span>
        <span class="flex h-[5px] gap-px overflow-hidden rounded-full">
            <span v-for="(z, i) in zones" :key="i" class="flex-1" :style="{ background: z }" />
        </span>
    </span>
</template>
