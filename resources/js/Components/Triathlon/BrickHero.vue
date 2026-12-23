<script setup>
/**
 * Die Koppel auf Heute (T1-Mockup, Bildschirm 5): Rad oben in Lila, Lauf
 * unten in Grün, der Wechsel als Sticker dazwischen. Zahlen aus den
 * Abschnitten der Einheit (`part` = bike | run), nichts geschätzt.
 */
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { TRI } from '@/Composables/useTriathlon';

const props = defineProps({
    session:   { type: Object, required: true },
    badge:     { type: String, default: null },
    context:   { type: String, default: null },
    immersive: { type: Boolean, default: false },
    /** Wie bei `TodayHero`; die Koppel reicht im Slider ohnehin bis an den Rand. */
    flush:     { type: Boolean, default: false },
});

const steps = computed(() => props.session.steps ?? []);
// Mit Garmin-Abgleich steht die Koppel als Multisport-Training auf der Uhr (T2).
const onGarmin = computed(() => !!usePage().props.auth?.garminSync && !!props.session.garmin_bike && props.session.status === 'planned');
const minutesOf = (part) => Math.round(steps.value
    .filter(s => s.part === part)
    .reduce((sum, s) => sum + Number(s.duration_min ?? 0) * Math.max(1, Number(s.repetitions ?? 1)), 0));

const bikeMin = computed(() => minutesOf('bike'));
const runMin  = computed(() => minutesOf('run'));
const outdoor = computed(() => steps.value.some(s => s.part === 'bike' && s.outdoor));

/** Watt des längsten Radabschnitts, nur mit FTP (sonst Puls, sonst nach Gefühl). */
const watts = computed(() => {
    const bike = steps.value.filter(s => s.part === 'bike' && s.watts);
    if (!bike.length) return null;
    const main = bike.reduce((a, b) => (Number(b.duration_min) > Number(a.duration_min) ? b : a));
    return String(main.watts).replace(/\s*W$/, '');
});

/** Ohne FTP: Pulsbereich des längsten Radabschnitts. */
const heartRate = computed(() => {
    if (watts.value) return null;
    const bike = steps.value.filter(s => s.part === 'bike' && s.hr_low);
    if (!bike.length) return null;
    const main = bike.reduce((a, b) => (Number(b.duration_min) > Number(a.duration_min) ? b : a));
    return `${main.hr_low}–${main.hr_high}`;
});

const pace = computed(() => steps.value.find(s => s.part === 'run')?.pace_target?.replace(/\s*(min\/km|\/km)$/, '') || null);
</script>

<template>
    <section class="relative isolate overflow-hidden bg-[#0B0B12] text-white lg:rounded-[28px]"
        :class="immersive ? 'max-lg:rounded-none rounded-[28px]' : 'rounded-[28px]'"
        :aria-label="`Heute: ${session.title}`">
        <!-- Rad -->
        <div class="flex flex-col gap-2.5 px-5 pb-10 sm:px-7"
            :class="immersive ? 'max-lg:pt-[calc(env(safe-area-inset-top)+16px)] pt-7' : 'pt-7'"
            :style="{ background: TRI.bike, clipPath: 'polygon(0 0,100% 0,100% 82%,0 100%)' }">
            <div v-if="immersive && $slots.top" class="mb-2 lg:hidden"><slot name="top" /></div>
            <div class="flex items-center justify-between gap-3">
                <span class="tri-k truncate">{{ context || 'Heute' }}</span>
                <span class="flex shrink-0 items-center gap-2">
                    <span v-if="badge" class="tri-k rounded-full bg-white/20 px-2.5 py-1.5">{{ badge }}</span>
                    <span class="tri-k rounded-full bg-[#0B0B12] px-2.5 py-1.5" :style="{ color: TRI.orange }">Koppel</span>
                </span>
            </div>
            <h2 class="text-[40px] font-black leading-[0.95] tracking-[-0.045em] lg:text-[52px]">Erst rollen,<br>dann rennen.</h2>
            <div class="mt-1.5 flex gap-[22px]">
                <div>
                    <p class="font-rounded text-[34px] font-black leading-tight">{{ bikeMin }}′</p>
                    <p class="tri-k !text-[10px]">{{ outdoor ? 'Rad draußen' : 'Rad' }}</p>
                </div>
                <div v-if="watts">
                    <p class="font-rounded text-[34px] font-black leading-tight">{{ watts }}</p>
                    <p class="tri-k !text-[10px]">Watt</p>
                </div>
                <div v-else-if="heartRate">
                    <p class="font-rounded text-[34px] font-black leading-tight">{{ heartRate }}</p>
                    <p class="tri-k !text-[10px]">Puls</p>
                </div>
            </div>
        </div>

        <!-- Wechsel -->
        <div class="relative z-[2] -mb-3.5 -mt-[26px] flex justify-center" aria-hidden="true">
            <span class="tri-sticker -rotate-6 rounded-full px-[18px] py-3 text-[16px] font-black text-[#0B0B12]" :style="{ background: TRI.orange }">Wechsel! So schnell es geht</span>
        </div>

        <!-- Lauf -->
        <div class="-mt-2.5 flex flex-col gap-1.5 px-5 pb-[22px] pt-9 text-[#0B0B12] sm:px-7"
            :style="{ background: TRI.run, clipPath: 'polygon(0 12%,100% 0,100% 100%,0 100%)' }">
            <div class="flex gap-[22px]">
                <div>
                    <p class="font-rounded text-[34px] font-black leading-tight">{{ runMin }}′</p>
                    <p class="tri-k !text-[10px]">Laufen</p>
                </div>
                <div v-if="pace">
                    <p class="font-rounded text-[34px] font-black leading-tight">{{ pace }}</p>
                    <p class="tri-k !text-[10px]">pro km</p>
                </div>
            </div>
            <p class="text-[14px] font-semibold leading-snug">Die ersten Minuten fühlen sich an wie Pudding. Genau das trainieren wir.</p>
        </div>

        <div class="flex flex-col gap-2.5 px-[18px] py-4 sm:px-7">
            <div class="flex flex-col gap-2 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
                <p class="tri-k text-[#A1A1AA]">Auf der Uhr</p>
                <p v-if="onGarmin" class="text-[14px] leading-snug">Die Koppel steht als ein Training auf deiner Garmin: Rad, Wechsel, Lauf. Mit der Rundentaste wechselst du.</p>
                <p v-else class="text-[14px] leading-snug">Starte erst ein Radtraining und direkt danach einen Lauf. Zone3 erkennt beides als Koppel.</p>
            </div>
            <div v-if="$slots.default"><slot /></div>
        </div>
    </section>
</template>
