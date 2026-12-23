<script setup>
/**
 * Runden oder Abschnitte als Balken (Board „Aktivität“): Name, Balken in
 * Zonenfarbe (Länge = Tempo), rechts der Wert. Ein Tipp wählt die Zeile;
 * was darunter steht, liefert die Seite (`detail`).
 */
defineProps({
    title:  { type: String, default: 'Runden' },
    note:   { type: String, default: null },
    // [{ key, label, width, bar, value, detail, aria }]
    rows:   { type: Array, required: true },
    active: { type: Number, default: null },
    // Schmale Spalte für Rundennummern, breite für Namen („Einlaufen“).
    named:  { type: Boolean, default: false },
});
defineEmits(['pick']);
</script>

<template>
    <section data-testid="bold-laps" class="rounded-[26px] bg-surface p-4">
        <div class="flex items-baseline justify-between gap-3">
            <h2 class="text-[20px] font-black tracking-[-0.03em] text-ink">{{ title }}</h2>
            <p v-if="note" class="min-w-0 truncate text-[13px] font-bold text-ink-3">{{ note }}</p>
        </div>
        <ul class="mt-2.5 space-y-[5px]">
            <li v-for="(r, i) in rows" :key="r.key ?? i">
                <button type="button" class="grid min-h-[30px] w-full items-center gap-2.5 text-left text-[14px] font-bold text-ink"
                    :class="named ? 'grid-cols-[74px_minmax(0,1fr)_auto]' : 'grid-cols-[22px_minmax(0,1fr)_auto]'"
                    :aria-label="r.aria" :aria-pressed="active === i" @click="$emit('pick', i)">
                    <span class="truncate" :class="named ? '' : 'tabular-nums text-ink-3'">{{ r.label }}</span>
                    <span class="block h-[22px] overflow-hidden rounded-[8px] bg-surface-2">
                        <span class="block h-full rounded-[8px] transition-opacity" :class="[r.bar, active !== null && active !== i ? 'opacity-35' : '']" :style="{ width: r.width + '%' }" />
                    </span>
                    <span class="min-w-[38px] whitespace-nowrap text-right font-black tabular-nums">{{ r.value }}</span>
                </button>
                <p v-if="active === i && r.detail" class="pb-1 pt-0.5 text-[13px] font-semibold tabular-nums leading-snug text-ink-3">{{ r.detail }}</p>
            </li>
        </ul>
    </section>
</template>
