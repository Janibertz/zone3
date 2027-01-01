<script setup>
import { computed, ref, watch } from 'vue';
import { STOPS, stopsFor, indexIn, dayLabel } from '@/Composables/useDaySliders';

/**
 * Ein Tag als Reglerzeile (seit 01.01.2027, nur in der Vorschau): Name mit
 * Marke „Lang“ bzw. „Termin“, Regler über die Stufen aus `useDaySliders.js`,
 * Wert. Ganz links heißt frei.
 *
 * Eine Zahl, die keine Stufe ist (75 aus dem Profil, ±15 im Tagesblatt),
 * bleibt als eigene Stufe bestehen, solange die Zeile lebt — wer sie neu
 * anlegen will (nach dem Sichern, beim Schließen), gibt ihr einen neuen `key`.
 */
const props = defineProps({
    /** Schlüssel des Tages (monday …) bzw. Datum, für die Marken im DOM. */
    dayKey:    { type: String, required: true },
    name:      { type: String, required: true },
    short:     { type: String, required: true },
    minutes:   { type: Number, default: 0 },
    available: { type: Boolean, default: false },
    long:      { type: Boolean, default: false },
    fixed:     { type: Boolean, default: false },
    /** Eine Zeile unter der ganzen Reihe („fällt diese Woche aus“). */
    note:      { type: String, default: '' },
    /** Der Name öffnet den Tag (`open`). */
    tappable:  { type: Boolean, default: false },
    /** Kleine Punkte: was der Plan dort setzt (Klassen der Farben). */
    dots:      { type: Array, default: () => [] },
});

const emit = defineEmits(['update:minutes', 'open']);

const shown = computed(() => (props.available ? props.minutes : 0));

// Die eigene Zahl des Tages, solange die Zeile lebt.
const extra = ref(STOPS.includes(Math.round(shown.value)) ? 0 : Math.round(shown.value));
watch(shown, (m) => {
    const r = Math.round(Number(m) || 0);
    if (r > 0 && !STOPS.includes(r)) extra.value = r;
});

const stops = computed(() => stopsFor(extra.value));
const index = computed(() => indexIn(stops.value, shown.value));
const fill  = computed(() => `${(index.value / (stops.value.length - 1)) * 100}%`);

function slide(value) {
    emit('update:minutes', stops.value[Number(value)] ?? 0);
}
</script>

<template>
    <div class="z-day-row grid items-center gap-3 border-b border-line py-3.5 last:border-b-0" :data-day-row="dayKey">
        <span class="min-w-0">
            <component :is="tappable ? 'button' : 'span'" :type="tappable ? 'button' : undefined"
                class="block max-w-full truncate text-left text-[17px] font-black leading-tight"
                :class="[available ? 'text-ink' : 'text-ink-3', tappable ? 'active:opacity-60' : '']"
                :data-day-name="dayKey"
                @click="tappable && emit('open')">
                <span class="max-[360px]:hidden">{{ name }}</span><span class="hidden max-[360px]:inline">{{ short }}</span>
            </component>
            <span class="mt-0.5 flex flex-wrap items-center gap-1">
                <!-- Unter 360 px ist die Namensspalte 34 px breit, die Marke 55 px:
                     dort ein Punkt in ihrer Farbe statt des Worts (Prüfer, 01.01.2027). -->
                <template v-if="long">
                    <span class="inline-block rounded-md bg-sport-long px-1.5 text-[10px] font-black uppercase tracking-[0.06em] text-on-accent max-[360px]:hidden" data-day-mark="lang">Lang</span>
                    <span class="hidden h-2.5 w-2.5 rounded-full bg-sport-long max-[360px]:inline-block" role="img" aria-label="Langer Lauf" data-day-mark="lang"></span>
                </template>
                <template v-else-if="fixed">
                    <span class="inline-block rounded-md bg-surface-2 px-1.5 text-[10px] font-black uppercase tracking-[0.06em] text-ink-2 max-[360px]:hidden" data-day-mark="termin">Termin</span>
                    <span class="hidden h-2.5 w-2.5 rounded-full border-2 border-ink-3 max-[360px]:inline-block" role="img" aria-label="Fester Termin" data-day-mark="termin"></span>
                </template>
                <span v-for="(d, n) in dots" :key="n" class="h-1.5 w-1.5 rounded-full" :class="d" aria-hidden="true" />
            </span>
        </span>
        <input type="range" min="0" :max="stops.length - 1" step="1" :value="index"
            :aria-label="name" :aria-valuetext="dayLabel(shown)"
            class="z-day-range" :class="long ? 'z-day-range-long' : ''"
            :style="{ '--fill': fill }"
            :data-day-slider="dayKey"
            @input="slide($event.target.value)" />
        <span class="whitespace-nowrap text-right text-[17px] font-black tabular-nums max-[360px]:text-[15px]"
            :class="available ? 'text-ink' : 'text-ink-3'" :data-day-value="dayKey">{{ dayLabel(shown) }}</span>
        <!-- Eigene Zeile in voller Breite: in der schmalen Namensspalte (34 px bei
             320 px) brach ein Terminname in acht Zeilen und lief unter den Regler. -->
        <span v-if="note" class="col-span-3 -mt-1.5 block min-w-0 break-words text-[12px] font-semibold leading-tight text-warn" :data-day-note="dayKey">{{ note }}</span>
    </div>
</template>
