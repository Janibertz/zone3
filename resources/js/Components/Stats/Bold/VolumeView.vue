<script setup>
/**
 * Mutiges Design, Paket 6: „Umfang“ der Statistik am Telefon.
 * Zeitraum und Sportart als Pillen, die Hauptzahl auf einer Farbfläche,
 * drei Kacheln, die Säulen nach Laufart gestapelt, Locker und hart als Band,
 * die Bestzeiten als Karten.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { fmtNum, clock, hours } from '@/Composables/useFormat';

const props = defineProps({
    period:       { type: String, required: true },
    periods:      { type: Array, required: true },
    sport:        { type: String, required: true },
    sportOptions: { type: Array, default: () => [] },
    buckets:      { type: Array, default: () => [] },
    current:      { type: Object, default: () => ({}) },
    intensity:    { type: Object, default: null },
    bests:        { type: Array, default: () => [] },
    speed:        { type: Object, default: null },
    hasData:      { type: Boolean, default: false },
});
const emit = defineEmits(['visit']);

/** Die Farbfläche trägt die Farbe der Sportart; „Alle“ und Laufen sind grün. */
const FILL = { ride: 'bg-sport-bike', swim: 'bg-sport-swim' };
const INK  = { ride: 'text-sport-bike', swim: 'text-sport-swim' };
const fill = computed(() => FILL[props.sport] ?? 'bg-sport-easy');
const ink  = computed(() => INK[props.sport] ?? 'text-sport-easy');

const sportLabel = computed(() => props.sportOptions.find(o => o.value === props.sport)?.label ?? 'Alle');

const time = computed(() => hours(props.current.seconds));
const UNITS = { run: ['Lauf', 'Läufe'], ride: ['Fahrt', 'Fahrten'] };
const countUnit = computed(() => (UNITS[props.sport] ?? ['Einheit', 'Einheiten'])[props.current.count === 1 ? 0 : 1]);

/**
 * „18 km mehr als im November bis zum 24.“ — der vorige Zeitraum bis zum
 * selben Tag. Ohne Vergleichswert steht nichts da.
 */
const compare = computed(() => {
    const { km, prev_km: prev, prev_label: label } = props.current;
    if (!prev) return null;

    const now = new Date();
    const than = {
        week:  `in der Vorwoche bis ${now.toLocaleDateString('de-DE', { weekday: 'long' })}`,
        month: `im ${label} bis zum ${now.getDate()}.`,
        year:  `${label} bis zum ${now.toLocaleDateString('de-DE', { day: 'numeric', month: 'long' })}`,
    }[props.period];

    const diff = Math.round(km - prev);
    if (diff === 0) return `So viel wie ${than}`;

    return `${fmtNum(Math.abs(diff), 0)} km ${diff > 0 ? 'mehr' : 'weniger'} als ${than}`;
});

/* ── Säulen ─────────────────────────────────────────────────────── */

const TONE = {
    easy: 'bg-sport-easy', tempo: 'bg-sport-tempo', interval: 'bg-sport-interval', long: 'bg-sport-long',
    race: 'bg-sport-race', bike: 'bg-sport-bike', swim: 'bg-sport-swim', strength: 'bg-sport-strength',
};
const BARS_TITLE = { week: 'Wochen', month: 'Monate', year: 'Jahre' };
const BAR_SPACE = 142; // px für die höchste Säule, darüber Zahl, darunter Beschriftung

const maxKm = computed(() => Math.max(...props.buckets.map(b => b.km), 1));

/** Von oben nach unten gezeichnet, der lockere Anteil steht unten. */
const bars = computed(() => props.buckets.map(b => ({
    label: b.label,
    km: b.km,
    parts: [...(b.parts ?? [])].reverse().map(p => ({
        tone: TONE[p.tone] ?? 'bg-ink-3/50',
        height: Math.max(p.km / maxKm.value * BAR_SPACE, 3),
    })),
})));

/** Bei zwölf Säulen passt nicht jede Beschriftung: jede zweite, die letzte immer. */
const showLabel = (i) => props.buckets.length <= 6 || (props.buckets.length - 1 - i) % 2 === 0;

/* ── Bestzeiten ─────────────────────────────────────────────────── */

const shortDate = (iso) => new Date(iso + 'T00:00:00').toLocaleDateString('de-DE', { day: 'numeric', month: 'short', year: '2-digit' });
</script>

<template>
    <div data-testid="bold-stats-volume" class="flex flex-col gap-4">
        <div class="flex items-center gap-2">
            <button v-for="p in periods" :key="p.value" type="button" :aria-pressed="period === p.value"
                class="flex h-11 items-center rounded-full px-4 text-[14px] font-extrabold transition-transform duration-150 ease-out-strong active:scale-[0.97] max-[359px]:px-3"
                :class="period === p.value ? 'bg-accent text-on-accent' : 'bg-surface text-ink'"
                @click="emit('visit', { period: p.value })">{{ p.label }}</button>
            <span class="flex-1" />
            <label class="relative flex h-11 items-center gap-1 rounded-full bg-surface pl-4 pr-3 text-[14px] font-extrabold text-ink max-[359px]:pl-3">
                <span>{{ sportLabel }}</span>
                <svg class="h-3.5 w-3.5 text-ink-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
                <select :value="sport" aria-label="Sportart" class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                    @change="emit('visit', { sport: $event.target.value })">
                    <option v-for="o in sportOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </label>
        </div>

        <template v-if="hasData">
            <section class="rounded-[28px] px-5 py-[18px] text-[#0B0B12]" :class="fill">
                <p class="text-[12px] font-extrabold uppercase tracking-[0.08em]">{{ current.label }} · bis heute</p>
                <p class="mt-1.5 flex items-end gap-2">
                    <span class="font-rounded text-[88px] font-black leading-[0.9] tracking-[-0.05em] max-[359px]:text-[72px]">{{ fmtNum(current.km, current.km >= 100 ? 0 : 1) }}</span>
                    <span class="pb-2.5 text-[20px] font-black">km</span>
                </p>
                <p v-if="compare" class="mt-2 inline-block rounded-full bg-[#0B0B12] px-2.5 py-1.5 text-[13px] font-black leading-tight" :class="ink">{{ compare }}</p>
            </section>

            <div class="grid grid-cols-3 gap-2.5">
                <div class="min-w-0 rounded-[22px] bg-surface p-3.5 max-[359px]:px-2.5">
                    <p class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Zeit</p>
                    <p class="mt-1.5 whitespace-nowrap font-rounded text-[30px] font-black leading-none tracking-[-0.04em] text-ink max-[359px]:text-[24px]">{{ time.value }}</p>
                    <p class="mt-1 text-[12px] font-extrabold text-ink-3">{{ time.unit === 'h' ? 'Stunden' : 'Minuten' }}</p>
                </div>
                <div class="min-w-0 rounded-[22px] bg-surface p-3.5 max-[359px]:px-2.5">
                    <p class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Einheiten</p>
                    <p class="mt-1.5 whitespace-nowrap font-rounded text-[30px] font-black leading-none tracking-[-0.04em] text-ink max-[359px]:text-[24px]">{{ fmtNum(current.count, 0) }}</p>
                    <p class="mt-1 text-[12px] font-extrabold leading-tight text-ink-3 hyphens-auto" lang="de">{{ countUnit }}</p>
                </div>
                <div class="min-w-0 rounded-[22px] bg-surface p-3.5 max-[359px]:px-2.5">
                    <p class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">{{ sport === 'ride' ? 'Ø Tempo' : 'Ø Pace' }}</p>
                    <p class="mt-1.5 whitespace-nowrap font-rounded text-[30px] font-black leading-none tracking-[-0.04em] text-ink max-[359px]:text-[24px]">{{ speed?.value ?? '–' }}</p>
                    <p class="mt-1 text-[12px] font-extrabold leading-tight text-ink-3">{{ speed ? speed.unit : ' ' }}<template v-if="speed && sport === 'all'"> · Läufe</template></p>
                </div>
            </div>

            <p class="-mt-1 flex items-baseline justify-between rounded-[22px] bg-surface px-4 py-3">
                <span class="text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Höhenmeter</span>
                <span class="font-rounded text-[17px] font-black tracking-[-0.02em] text-ink">{{ fmtNum(current.elevation, 0) }} m</span>
            </p>

            <section class="rounded-[26px] bg-surface p-4">
                <h2 class="text-[18px] font-black tracking-[-0.03em] text-ink">{{ BARS_TITLE[period] }}</h2>
                <div class="mt-2 flex h-[190px]" :class="buckets.length > 6 ? 'gap-1.5' : 'gap-2.5'" role="img"
                    :aria-label="`Kilometer je Zeitraum: ${buckets.map(b => `${b.label} ${fmtNum(b.km)} km`).join(', ')}`">
                    <div v-for="(b, i) in bars" :key="b.label + i" class="flex min-w-0 flex-1 flex-col justify-end gap-0.5">
                        <span class="block text-center font-black text-ink" :class="buckets.length > 6 ? 'text-[10px]' : 'text-[12px]'">{{ b.km ? fmtNum(b.km, 0) : '' }}</span>
                        <i v-for="(p, j) in b.parts" :key="j" class="block rounded-md" :class="p.tone" :style="{ height: p.height + 'px' }" />
                        <i v-if="!b.parts.length" class="block h-[3px] rounded-md bg-surface-2" />
                        <span class="mt-1 block h-3 whitespace-nowrap text-center text-[10px] font-extrabold leading-3 text-ink-3">{{ showLabel(i) ? b.label : '' }}</span>
                    </div>
                </div>
            </section>

            <section v-if="intensity" class="rounded-[26px] bg-surface p-4">
                <div class="flex items-baseline justify-between">
                    <h2 class="text-[18px] font-black tracking-[-0.03em] text-ink">Locker und hart</h2>
                    <span class="text-[13px] font-extrabold text-ink-3">4 Wochen</span>
                </div>
                <div class="mt-2.5 flex h-[38px] gap-[3px] text-[14px] font-black text-[#0B0B12]"
                    role="img" :aria-label="`${100 - intensity.hard_pct} Prozent locker, ${intensity.hard_pct} Prozent hart`">
                    <span class="flex min-w-0 items-center whitespace-nowrap rounded-[10px] bg-sport-easy pl-3" :style="{ flex: Math.max(100 - intensity.hard_pct, 1) }">{{ 100 - intensity.hard_pct }} % locker</span>
                    <span v-if="intensity.hard_pct > 0" class="flex min-w-[34px] items-center justify-center rounded-[10px] bg-sport-interval" :style="{ flex: intensity.hard_pct }">{{ intensity.hard_pct }}</span>
                </div>
            </section>

            <template v-if="bests.length">
                <h2 class="text-[22px] font-black tracking-[-0.03em] text-ink">Bestzeiten</h2>
                <div class="grid grid-cols-3 gap-2.5">
                    <component :is="b.activity_id ? Link : 'div'" v-for="(b, i) in bests" :key="b.label"
                        :href="b.activity_id ? route('activities.show', b.activity_id) : undefined"
                        class="block min-w-0 rounded-[22px] p-3.5 transition-transform active:scale-[0.97]"
                        :class="i === 0 ? '-rotate-[1.5deg] bg-sport-tempo text-[#0B0B12]' : 'bg-surface text-ink'">
                        <span class="block truncate text-[11px] font-extrabold uppercase tracking-[0.08em]" :class="i === 0 ? '' : 'text-ink-3'">{{ b.label }}</span>
                        <span class="mt-1.5 block whitespace-nowrap font-rounded font-black leading-none tracking-[-0.04em]"
                            :class="clock(b.seconds).length > 5 ? 'text-[22px] max-[359px]:text-[18px]' : 'text-[30px] max-[359px]:text-[24px]'">{{ clock(b.seconds) }}</span>
                        <span class="mt-1 block whitespace-nowrap text-[12px] font-extrabold" :class="i === 0 ? '' : 'text-ink-3'">{{ shortDate(b.date) }}</span>
                    </component>
                </div>
            </template>
        </template>

        <section v-else class="rounded-[26px] bg-surface p-5">
            <h2 class="text-[18px] font-black tracking-[-0.03em] text-ink">Noch keine Aktivitäten</h2>
            <p class="mt-1 text-[15px] text-ink-2">Sobald deine ersten Aktivitäten da sind, entsteht hier deine Auswertung.</p>
            <Link :href="route('activities.index')" class="mt-4 inline-flex h-11 items-center rounded-full bg-accent px-5 text-[15px] font-extrabold text-on-accent transition-transform active:scale-[0.97]">Aktivitäten ansehen</Link>
        </section>
    </div>
</template>
