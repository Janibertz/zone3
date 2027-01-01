<script setup>
/**
 * Der Körper-Block auf „Heute“: Readiness, Tagesform und die Werte der Uhr
 * als eine Kachelreihe. Er ist zugleich die Frage nach der Tagesform —
 * die große Karte „Wie geht's dir heute?“ gibt es seit 04.12.2026 nicht
 * mehr. Ohne Uhr und ohne Eintrag bleibt eine Zeile mit „Eintragen“.
 *
 * Die Tagesform-Kacheln öffnen den Check-in (`tagesform`), alle anderen
 * führen zum Verlauf in der Statistik. Die Rechnung steht in
 * useRecoveryGauges.js; die Daten kommen aus `AthleteInsights::body()`.
 */
import { computed } from 'vue';
import { useNewNav } from '@/Composables/useNewNav';
import { Link, router } from '@inertiajs/vue3';
import GaugeTile from '@/Components/UI/GaugeTile.vue';
import { garminGauges, wellbeingGauges, readinessTile, tagesformTile } from '@/Composables/useRecoveryGauges.js';

const props = defineProps({
    /** { readiness, wellbeing, metrics } */
    body: { type: Object, required: true },
});
const emit = defineEmits(['tagesform']);

const watch = computed(() => props.body.metrics?.latest ?? null);
const entered = computed(() => !!props.body.wellbeing);

const tiles = computed(() => {
    // Mit Uhr steht die Tagesform als eine Kachel hinter der Readiness,
    // ohne Uhr sind es ihre eigenen vier Kacheln (Jan, 04.12.2026).
    const list = watch.value
        ? [{ tile: tagesformTile(props.body.wellbeing), opens: 'tagesform' }, ...garminGauges(props.body.metrics).map((tile) => ({ tile, opens: 'history' }))]
        : wellbeingGauges(props.body.wellbeing).map((tile) => ({ tile, opens: 'tagesform' }));
    // Die Readiness steht vorn (Jan, 18.11.2026).
    const r = readinessTile(props.body.readiness);
    return r ? [{ tile: r, opens: 'history' }, ...list] : list;
});

const COLS = { 4: 'lg:grid-cols-4', 5: 'lg:grid-cols-5', 6: 'lg:grid-cols-6', 7: 'lg:grid-cols-7', 8: 'lg:grid-cols-8' };
const cols = computed(() => COLS[Math.min(8, Math.max(4, tiles.value.length))]);

// Navigation, Teil 1 (Vorschau): die Erholung gehört zu Heute (`von=heute`).
const preview = useNewNav();
const historyHref = computed(() => route('statistics.index', preview.value ? { tab: 'erholung', von: 'heute' } : { tab: 'erholung' }));

function open(entry) {
    if (entry.opens === 'tagesform') emit('tagesform');
    else router.visit(historyHref.value);
}
</script>

<template>
    <section v-if="tiles.length" aria-label="Körper" class="min-w-0">
        <div class="mx-1 mb-2.5 flex items-baseline justify-between gap-3 lg:mx-0 lg:mb-3">
            <h2 class="text-[20px] font-extrabold tracking-[-0.02em] text-ink lg:text-[22px]">Körper</h2>
            <button v-if="!entered" type="button" class="text-[15px] font-semibold text-accent active:opacity-60" @click="emit('tagesform')">
                Tagesform eintragen
            </button>
            <Link v-else-if="watch" :href="historyHref" class="text-[15px] font-semibold text-accent active:opacity-60">Verlauf</Link>
        </div>
        <!-- Eine Reihe (Jan): am iPhone wischbar, ab lg alle nebeneinander -->
        <div class="no-scrollbar -mx-4 flex snap-x snap-mandatory scroll-px-4 gap-2.5 overflow-x-auto px-4 lg:mx-0 lg:grid lg:overflow-visible lg:px-0" :class="cols">
            <GaugeTile v-for="t in tiles" :key="t.tile.key" v-bind="t.tile" tappable
                class="w-[28%] min-w-[104px] shrink-0 snap-start lg:w-auto lg:min-w-0" @click="open(t)" />
        </div>
    </section>

    <!-- Ohne Uhr und ohne Eintrag: eine Zeile, die fragt. -->
    <section v-else aria-label="Tagesform" class="flex items-center justify-between gap-4 rounded-[20px] bg-surface px-[18px] py-4 lg:rounded-[24px] lg:px-7">
        <p class="min-w-0 text-[17px] leading-[23px] text-ink-3">
            <span class="font-bold text-ink">Wie geht’s dir?</span> Tagesform, 30 s
        </p>
        <button type="button" aria-label="Tagesform eintragen" class="inline-flex h-10 shrink-0 items-center rounded-full bg-accent-soft px-4 text-[15px] font-bold text-accent-ink transition active:scale-95"
            @click="emit('tagesform')">Eintragen</button>
    </section>
</template>
