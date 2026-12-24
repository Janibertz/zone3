<script setup>
/**
 * Mutiges Design, Paket 6: eine Zeile unter „Danach“ und „Gelaufen“.
 * Datum als Quadrat (kommend in der Rennfarbe, gelaufen grau), rechts die Tage
 * bis dahin bzw. das Ergebnis gegen das Ziel als Sticker.
 */
defineProps({
    day:    { type: [Number, String], required: true },
    month:  { type: String, required: true },
    name:   { type: String, required: true },
    foot:   { type: String, default: '' },
    past:   { type: Boolean, default: false },
    /** Rechts: `{ text, tone }` mit tone plain · faster · slower. */
    right:  { type: Object, default: null },
});
</script>

<template>
    <button type="button" data-testid="bold-race-row" class="flex w-full items-center gap-3 rounded-[22px] bg-surface p-3 text-left text-ink transition-transform active:scale-[0.98]">
        <span class="flex h-14 w-14 flex-none flex-col items-center justify-center rounded-2xl" :class="past ? 'bg-surface-3 text-ink' : 'bg-sport-race text-white'">
            <span class="font-rounded text-[22px] font-black leading-none">{{ day }}</span>
            <span class="mt-0.5 text-[10px] font-black uppercase">{{ month }}</span>
        </span>
        <span class="min-w-0 flex-1">
            <span lang="de" class="block hyphens-auto text-[17px] font-black leading-[1.15] [overflow-wrap:anywhere]">{{ name }}</span>
            <span class="mt-0.5 block text-[13px] font-bold leading-snug text-ink-3">{{ foot }}</span>
        </span>
        <span v-if="right && right.tone === 'faster'" class="flex-none -rotate-6 whitespace-nowrap rounded-xl bg-sport-long px-2.5 py-2 text-[13px] font-black text-[#0B0B12] max-[359px]:px-2 max-[359px]:text-[12px]">{{ right.text }}</span>
        <span v-else-if="right && right.tone === 'slower'" class="flex-none whitespace-nowrap rounded-xl bg-surface-3 px-2.5 py-2 text-[13px] font-black text-ink max-[359px]:px-2 max-[359px]:text-[12px]">{{ right.text }}</span>
        <span v-else-if="right" class="flex-none whitespace-nowrap text-[13px] font-extrabold text-ink-3">{{ right.text }}</span>
    </button>
</template>
