<script setup>
/**
 * Die Woche eines Triathlonplans (Mockup T1, Bildschirm 4, von Jan am
 * 20.12.2026 abgenommen): Ring mit den Stunden, daneben jede Sportart in ihrer
 * eigenen Einheit, darunter die Tage als Balken — die Länge ist die Dauer,
 * die Koppel ein geteilter Balken. Zahlen kommen fertig vom Server
 * (`TriathlonWeek`).
 */
import { computed } from 'vue';
import { TRI } from '@/Composables/useTriathlon';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    week: { type: Object, required: true },
});
const emit = defineEmits(['open']);

const ring = computed(() => {
    const s = props.week.shares;
    const a = s.swim * 100, b = a + s.bike * 100;
    if (!props.week.total_min) return '#1C1C26';
    // Schmale dunkle Fugen zwischen den Farben wie im Mockup.
    return `conic-gradient(${TRI.swim} 0 ${a}%, #0B0B12 ${a}% ${a + 1}%, ${TRI.bike} ${a + 1}% ${b}%, #0B0B12 ${b}% ${b + 1}%, ${TRI.run} ${b + 1}% 100%)`;
});

const COLORS = { swim: TRI.swim, bike: TRI.bike, run: TRI.run, brick: TRI.bike, other: '#3F3F4A' };
const INK = { swim: '#0B0B12', bike: '#fff', run: '#0B0B12', other: '#fff' };

/** 340 → „5:40“, wie eine Uhr. */
function hm(min) {
    return `${Math.floor(min / 60)}:${String(min % 60).padStart(2, '0')}`;
}

function width(min) {
    return `${Math.max(22, Math.round((min / props.week.max_min) * 100))}%`;
}

function label(item) {
    if (item.sport === 'brick') return `Koppel · Rad ${item.parts[0].minutes}′`;
    return item.title;
}
</script>

<template>
    <section class="rounded-[28px] bg-[#0B0B12] px-[18px] py-5 text-white">
        <p class="tri-k" :style="{ color: TRI.orange }">
            <template v-if="week.week">Woche {{ week.week }} von {{ week.weeks }} · </template>{{ week.phase }}<template v-if="week.days_left >= 0"> · noch {{ week.days_left }} {{ week.days_left === 1 ? 'Tag' : 'Tage' }}</template>
        </p>

        <div class="mt-4 flex items-center gap-4">
            <div class="flex h-[132px] w-[132px] shrink-0 items-center justify-center rounded-full" :style="{ background: ring }">
                <div class="flex h-[92px] w-[92px] flex-col items-center justify-center rounded-full bg-[#0B0B12]">
                    <div class="text-[30px] font-black tracking-[-0.04em]">{{ hm(week.total_min) }}</div>
                    <div class="text-[11px] text-[#A1A1AA]">Stunden</div>
                </div>
            </div>
            <div class="flex flex-col gap-[7px] text-[15px]">
                <div><b :style="{ color: TRI.swim }">{{ fmtNum(week.swim_m) }} m</b> <span class="text-[#A1A1AA]">schwimmen</span></div>
                <div><b :style="{ color: TRI.bikeLight }">{{ hm(week.bike_min) }} h</b> <span class="text-[#A1A1AA]">Rad</span></div>
                <div><b :style="{ color: TRI.run }">{{ fmtNum(Math.round(week.run_km)) }} km</b> <span class="text-[#A1A1AA]">laufen</span></div>
                <div class="text-xs text-[#A1A1AA]">{{ week.hard_pct }} % hart, über alle drei</div>
            </div>
        </div>

        <div class="mt-5 flex flex-col gap-[7px]">
            <div v-for="day in week.days" :key="day.date" class="flex items-center gap-2.5">
                <span class="w-[26px] shrink-0 font-black" :class="day.items.length ? '' : 'text-[#8B8B96]'">{{ day.dow }}</span>
                <div v-if="!day.items.length" class="flex-1 py-[9px] text-sm font-bold text-[#8B8B96]">Ruhe · Beine hoch</div>
                <div v-else class="flex min-w-0 flex-1 flex-col gap-1">
                    <button v-for="item in day.items" :key="item.id" type="button" class="flex min-w-0 text-left active:opacity-80"
                        :class="item.done ? 'opacity-55' : ''" @click="emit('open', item.id)">
                        <template v-if="item.sport === 'brick'">
                            <span class="flex min-w-0 gap-[3px]" :style="{ width: width(item.minutes) }">
                                <span class="min-w-0 truncate rounded-l-xl rounded-r py-[9px] pl-[11px] pr-1 text-sm font-extrabold"
                                    :style="{ background: TRI.bike, flex: item.parts[0].minutes }">{{ label(item) }}</span>
                                <span class="shrink-0 rounded-l rounded-r-xl px-1.5 py-[9px] text-sm font-extrabold text-[#0B0B12]"
                                    :style="{ background: TRI.run, flex: Math.max(item.parts[1].minutes, 14) }">{{ item.parts[1].minutes }}′</span>
                            </span>
                        </template>
                        <span v-else class="min-w-0 truncate rounded-xl px-[11px] py-[9px] text-sm font-extrabold"
                            :style="{ width: width(item.minutes), background: COLORS[item.sport], color: INK[item.sport] }">
                            {{ label(item) }}
                        </span>
                    </button>
                </div>
            </div>
        </div>

        <p class="mt-4 text-[13px] leading-snug text-[#A1A1AA]">Die Länge jedes Balkens ist seine Zeit.</p>
    </section>
</template>
