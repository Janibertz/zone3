<script setup>
/**
 * Triathlon: Wann hast du Zeit? (Mockup T1, Bildschirm „Zeit“, abgenommen
 * am 20.12.2026). Ein Tipp färbt den Tag: trainieren (weiß), Becken (blau),
 * Rad draußen (lila), wieder aus. Darunter „Meist“, der lange Tag, „Zwei am
 * Tag“ (Vorgabe aus, Jan), Bahnlänge und womit drinnen gefahren wird.
 *
 * Gespeichert wird wie im Lauf-Onboarding: das Wochenraster an
 * `onboarding.availability`, der Rest an `triathlon.settings`
 * ({@see triGrid()}, {@see triSettings()}).
 */
import { computed, watch } from 'vue';
import { TRI, TRI_DISTANCES, hoursText } from '@/Composables/useTriathlon';

const model = defineModel({ type: Object, required: true });
const props = defineProps({
    /** Die gewählte Distanz, für den Satz unten. */
    distance: { type: String, default: 'tri_sprint' },
    /** Mutiges Design (Vorschau, Telefon): Papier bzw. Nacht nach Gerät statt fest dunkel. */
    bold: { type: Boolean, default: false },
});

const DAYS = [
    { key: 'monday', label: 'Mo', full: 'Montag' }, { key: 'tuesday', label: 'Di', full: 'Dienstag' },
    { key: 'wednesday', label: 'Mi', full: 'Mittwoch' }, { key: 'thursday', label: 'Do', full: 'Donnerstag' },
    { key: 'friday', label: 'Fr', full: 'Freitag' }, { key: 'saturday', label: 'Sa', full: 'Samstag' },
    { key: 'sunday', label: 'So', full: 'Sonntag' },
];
const CYCLE = ['off', 'train', 'pool', 'outdoor'];
const STATE_LABEL = { off: 'frei', train: 'trainieren', pool: 'Becken', outdoor: 'Rad draußen' };
const PER_DAY = [30, 45, 60, 90];
const LONG = [60, 90, 120, 180, 240];
const TOOLS = [
    { value: 'zwift', label: 'Zwift' }, { value: 'rouvy', label: 'ROUVY' }, { value: 'mywhoosh', label: 'MyWhoosh' },
    { value: 'other', label: 'Andere' }, { value: 'none', label: 'Keine Rolle' },
];

function cycle(key) {
    const now = model.value.days[key] ?? 'off';
    model.value.days[key] = CYCLE[(CYCLE.indexOf(now) + 1) % CYCLE.length];
}
const open = computed(() => DAYS.filter(d => (model.value.days[d.key] ?? 'off') !== 'off'));

// Der lange Tag liegt an einem offenen Tag: Samstag, sonst Sonntag, sonst der letzte.
watch(open, (days) => {
    if (days.some(d => d.key === model.value.longDay)) return;
    model.value.longDay = ['saturday', 'sunday'].find(k => days.some(d => d.key === k)) ?? days.at(-1)?.key ?? 'saturday';
}, { immediate: true });
const longDayFull = computed(() => DAYS.find(d => d.key === model.value.longDay)?.full ?? 'Langer Tag');

function nextPerDay() {
    model.value.perDay = PER_DAY[(PER_DAY.indexOf(model.value.perDay) + 1) % PER_DAY.length];
}
const longOptions = computed(() => LONG.filter(m => m > model.value.perDay));
watch(() => model.value.perDay, (per) => {
    if (model.value.longMin <= per) model.value.longMin = longOptions.value[0];
});
function nextLong() {
    const list = longOptions.value;
    model.value.longMin = list[(list.indexOf(model.value.longMin) + 1) % list.length];
}
const longLabel = computed(() => {
    const m = model.value.longMin;
    return m % 60 === 0 ? { n: m / 60, unit: 'h' } : { n: (m / 60).toLocaleString('de-DE'), unit: 'h' };
});
function nextTool() {
    const i = TOOLS.findIndex(t => t.value === model.value.indoor_tool);
    model.value.indoor_tool = TOOLS[(i + 1) % TOOLS.length].value;
}
const toolLabel = computed(() => TOOLS.find(t => t.value === model.value.indoor_tool)?.label ?? 'Zwift');

// Der Satz unten verspricht nur, was das Gerüst tut: Zeit gegen die Spanne der
// Distanz, geschwommen wird an Beckentagen (ohne Beckentag an jedem Tag).
const reply = computed(() => {
    const n = open.value.length;
    if (!n) return 'Tipp die Tage an, an denen du trainieren kannst.';
    const minutes = open.value.reduce((s, d) => s + (d.key === model.value.longDay ? model.value.longMin : model.value.perDay), 0);
    const dist = TRI_DISTANCES.find(d => d.value === props.distance) ?? TRI_DISTANCES[1];
    const hours = minutes / 60;
    const pools = open.value.filter(d => model.value.days[d.key] === 'pool').length;
    const head = `${n} ${n === 1 ? 'Tag' : 'Tage'}, rund ${hoursText(minutes)}.`;
    const fit = hours >= dist.peak[0]
        ? ` Das trägt deinen ${dist.short === 'Volkstriathlon' ? 'Volkstriathlon' : dist.short}.`
        : ` Für ${dist.short === 'Olympisch' ? 'die olympische Distanz' : `einen ${dist.short}`} trainiert man in der Spitze ${dist.peak[0]} bis ${dist.peak[1]} Stunden. Es geht auch mit weniger, dann wird es knapper.`;
    const pool = pools
        ? ` Geschwommen wird an ${pools === 1 ? 'deinem Beckentag' : `deinen ${pools} Beckentagen`}.`
        : ' Ohne Beckentag kann jeder Tag ein Schwimmtag sein.';
    return head + fit + pool;
});

/** Dasselbe im mutigen Design, aus den Tokens. */
function circleClass(state) {
    if (state === 'train')   return 'bg-ink text-canvas';
    if (state === 'pool')    return 'bg-sport-swim text-[#0B0B12]';
    if (state === 'outdoor') return 'bg-sport-bike text-[#0B0B12]';
    return 'border-2 border-ink/20 text-ink-3';
}
function circleStyle(state) {
    if (state === 'train')   return { background: '#fff', color: TRI.bg };
    if (state === 'pool')    return { background: TRI.swim, color: TRI.bg };
    if (state === 'outdoor') return { background: TRI.bike, color: '#fff' };
    return { border: `1.5px solid ${TRI.line}`, color: TRI.mute };
}
</script>

<template>
    <div v-if="bold" class="flex flex-col gap-3.5 text-ink" data-tri-bold="time">
        <div class="flex justify-between gap-1" role="group" aria-label="Tage">
            <button v-for="d in DAYS" :key="d.key" type="button"
                :aria-label="`${d.full}: ${STATE_LABEL[model.days[d.key] ?? 'off']}`"
                class="flex aspect-square w-11 min-w-0 shrink items-center justify-center rounded-[16px] text-[15px] font-black transition active:scale-[0.92]"
                :class="circleClass(model.days[d.key] ?? 'off')" @click="cycle(d.key)">{{ d.label }}</button>
        </div>
        <div class="mx-1 flex flex-wrap gap-x-3.5 gap-y-1 text-[12px] font-bold text-ink-2">
            <span class="whitespace-nowrap"><i class="mr-1 inline-block h-2.5 w-2.5 rounded-full bg-ink" />trainieren</span>
            <span class="whitespace-nowrap"><i class="mr-1 inline-block h-2.5 w-2.5 rounded-full bg-sport-swim" />Becken</span>
            <span class="whitespace-nowrap"><i class="mr-1 inline-block h-2.5 w-2.5 rounded-full bg-sport-bike" />Rad draußen</span>
        </div>

        <div class="flex gap-2.5">
            <button type="button" class="flex min-w-0 flex-1 flex-col gap-2 rounded-[20px] bg-surface px-4 py-3.5 text-left transition active:scale-[0.98]"
                :aria-label="`Meist ${model.perDay} Minuten, tippen zum Ändern`" @click="nextPerDay">
                <span class="tri-k text-ink-3">Meist</span>
                <span class="whitespace-nowrap text-[32px] font-black leading-none tracking-[-0.03em]">{{ model.perDay }}<span class="text-[14px] text-ink-3"> min</span></span>
            </button>
            <div class="relative flex min-w-0 flex-1 -rotate-[1.5deg] flex-col gap-2 rounded-[20px] bg-sport-long px-4 py-3.5 text-[#0B0B12] motion-reduce:rotate-0">
                <label class="tri-k relative truncate">
                    {{ longDayFull }} ▾
                    <select v-model="model.longDay" aria-label="Langer Tag" class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                        <option v-for="d in open" :key="d.key" :value="d.key">{{ d.full }}</option>
                    </select>
                </label>
                <button type="button" class="whitespace-nowrap text-left text-[32px] font-black leading-none tracking-[-0.03em] transition active:scale-[0.96]"
                    :aria-label="`Am langen Tag ${model.longMin} Minuten, tippen zum Ändern`" @click="nextLong">
                    {{ longLabel.n }}<span class="text-[14px]"> {{ longLabel.unit }}</span>
                </button>
            </div>
        </div>

        <button type="button" role="switch" :aria-checked="model.doubles"
            class="flex items-center justify-between gap-2.5 rounded-[20px] bg-surface px-4 py-3.5 text-left"
            @click="model.doubles = !model.doubles">
            <span class="min-w-0">
                <span class="block text-[17px] font-black tracking-[-0.02em]">Zwei am Tag?</span>
                <span class="block text-[13px] font-bold text-ink-3">morgens Bahnen, abends laufen</span>
            </span>
            <span class="relative h-8 w-14 shrink-0 rounded-full transition-colors" :class="model.doubles ? 'bg-sport-easy' : 'bg-ink/20'">
                <span class="absolute top-[3px] h-[26px] w-[26px] rounded-full bg-white transition-[left]" :style="{ left: model.doubles ? '27px' : '3px' }" />
            </span>
        </button>

        <div class="flex gap-2.5">
            <button type="button" class="flex min-w-0 flex-1 flex-col gap-1.5 rounded-[20px] bg-sport-swim px-4 py-3 text-left text-[#0B0B12] transition active:scale-[0.98]"
                :aria-label="`Bahn im Becken ${model.pool_length} Meter, tippen zum Ändern`"
                @click="model.pool_length = model.pool_length === 50 ? 25 : 50">
                <span class="tri-k">Bahn</span>
                <span class="whitespace-nowrap text-[22px] font-black leading-none">{{ model.pool_length }} m</span>
            </button>
            <button type="button" class="flex min-w-0 flex-1 flex-col gap-1.5 rounded-[20px] bg-sport-bike px-4 py-3 text-left text-[#0B0B12] transition active:scale-[0.98]"
                :aria-label="`Rolle unter der Woche: ${toolLabel}, tippen zum Ändern`" @click="nextTool">
                <span class="tri-k">Rolle</span>
                <span class="truncate text-[22px] font-black leading-none">{{ toolLabel }}</span>
            </button>
        </div>

        <p class="rounded-[20px] bg-sport-easy px-4 py-3.5 text-[15px] font-extrabold leading-snug text-[#0B0B12]" aria-live="polite">{{ reply }}</p>
    </div>

    <div v-else class="flex flex-col gap-3.5 text-white">
        <div class="flex flex-col gap-3 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
            <div class="tri-k text-[#A1A1AA]">Deine Woche</div>
            <div class="flex justify-between gap-1" role="group" aria-label="Tage">
                <button v-for="d in DAYS" :key="d.key" type="button"
                    :aria-label="`${d.full}: ${STATE_LABEL[model.days[d.key] ?? 'off']}`"
                    class="flex aspect-square w-10 min-w-0 shrink items-center justify-center rounded-full text-[15px] font-black transition active:scale-[0.92]"
                    :style="circleStyle(model.days[d.key] ?? 'off')" @click="cycle(d.key)">{{ d.label }}</button>
            </div>
            <div class="flex flex-wrap gap-x-3.5 gap-y-1 text-[12px] text-[#A1A1AA]">
                <span><b :style="{ color: TRI.swim }">●</b> Becken</span>
                <span><b :style="{ color: TRI.bike }">●</b> Rad draußen</span>
                <span><b class="text-white">●</b> trainieren</span>
                <span>Tippen wechselt</span>
            </div>
        </div>

        <div class="flex gap-2.5">
            <button type="button" class="flex flex-1 flex-col gap-2 rounded-[22px] bg-[#1C1C26] px-4 py-3.5 text-left transition active:scale-[0.98]"
                :aria-label="`Meist ${model.perDay} Minuten, tippen zum Ändern`" @click="nextPerDay">
                <span class="tri-k text-[#A1A1AA]">Meist</span>
                <span class="text-[30px] font-black leading-none">{{ model.perDay }}<span class="text-[14px] text-[#A1A1AA]"> min</span></span>
            </button>
            <div class="relative flex flex-1 flex-col gap-2 rounded-[22px] px-4 py-3.5" :style="{ background: TRI.bike }">
                <label class="tri-k relative">
                    {{ longDayFull }} ▾
                    <select v-model="model.longDay" aria-label="Langer Tag" class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                        <option v-for="d in open" :key="d.key" :value="d.key">{{ d.full }}</option>
                    </select>
                </label>
                <button type="button" class="text-left text-[30px] font-black leading-none transition active:scale-[0.96]"
                    :aria-label="`Am langen Tag ${model.longMin} Minuten, tippen zum Ändern`" @click="nextLong">
                    {{ longLabel.n }}<span class="text-[14px]"> {{ longLabel.unit }}</span>
                </button>
            </div>
        </div>

        <button type="button" role="switch" :aria-checked="model.doubles"
            class="flex items-center justify-between gap-2.5 rounded-[22px] bg-[#1C1C26] px-4 py-3.5 text-left"
            @click="model.doubles = !model.doubles">
            <span>
                <span class="block text-[17px] font-extrabold">Zwei am Tag?</span>
                <span class="block text-[13px] text-[#A1A1AA]">morgens Bahnen, abends laufen</span>
            </span>
            <span class="relative h-8 w-14 shrink-0 rounded-full transition-colors" :style="{ background: model.doubles ? TRI.run : TRI.line }">
                <span class="absolute top-[3px] h-[26px] w-[26px] rounded-full bg-white transition-[left]" :style="{ left: model.doubles ? '27px' : '3px' }" />
            </span>
        </button>

        <div class="flex flex-col gap-2 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
            <button type="button" class="flex items-center justify-between gap-2.5 text-left active:opacity-60"
                @click="model.pool_length = model.pool_length === 50 ? 25 : 50">
                <span class="text-[#A1A1AA]">Bahn im Becken</span><span class="font-black">{{ model.pool_length }} m</span>
            </button>
            <button type="button" class="flex items-center justify-between gap-2.5 text-left active:opacity-60" @click="nextTool">
                <span class="text-[#A1A1AA]">Rolle unter der Woche</span><span class="font-black">{{ toolLabel }}</span>
            </button>
        </div>

        <div class="rounded-[22px_22px_22px_6px] px-[15px] py-[13px] text-[15px] font-semibold leading-[1.35] text-[#0B0B12]"
            :style="{ background: TRI.run }" aria-live="polite">{{ reply }}</div>
    </div>
</template>
