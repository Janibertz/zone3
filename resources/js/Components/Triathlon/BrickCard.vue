<script setup>
/**
 * „Koppel erkannt.“ (T1-Mockup, Bildschirm 6): Rad und Lauf einer Koppel
 * als ein Strang, der Wechsel als orangener Punkt dazwischen, Soll und Ist
 * darunter. Daten fertig aus `BrickSummary`.
 */
import { Link } from '@inertiajs/vue3';
import { TRI } from '@/Composables/useTriathlon';
import { fmtNum } from '@/Composables/useFormat';

defineProps({ brick: { type: Object, required: true }, current: { type: Number, default: null } });
</script>

<template>
    <section class="relative overflow-hidden rounded-[28px] bg-[#0B0B12] p-5 text-white sm:p-6">
        <p class="tri-k text-[#A1A1AA]">Triathlon · {{ brick.date }}</p>
        <h2 class="mt-1.5 text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Koppel<br>erkannt.</h2>
        <span class="tri-sticker absolute right-[18px] top-[70px] rounded-full px-3 py-[7px] text-[15px] font-black text-[#0B0B12]"
            :style="{ background: TRI.orange }">T2 gemeistert!</span>

        <div class="mt-4 flex flex-col gap-3 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
            <div class="flex items-end justify-between gap-3">
                <div>
                    <p class="font-rounded text-[44px] font-black leading-none tracking-[-0.05em]">{{ brick.total }}</p>
                    <p class="tri-k mt-1 !text-[10px] text-[#A1A1AA]">gesamt</p>
                </div>
                <div class="text-right">
                    <p class="font-rounded text-[44px] font-black leading-none tracking-[-0.05em]" :style="{ color: TRI.orange }">{{ brick.transition }}</p>
                    <p class="tri-k mt-1 !text-[10px] text-[#A1A1AA]">Wechsel</p>
                </div>
            </div>
            <div class="flex h-11 items-center gap-1">
                <component :is="brick.ride.id === current ? 'div' : Link" :href="brick.ride.id === current ? undefined : route('activities.show', brick.ride.id)"
                    class="flex h-full items-center rounded-xl pl-2.5 text-[14px] font-black"
                    :style="{ flex: brick.ride.share, background: TRI.bike }">
                    {{ brick.ride.km ? `${fmtNum(brick.ride.km)} km` : 'Rad' }}
                </component>
                <span class="h-3.5 w-3.5 shrink-0 rounded-full" :style="{ background: TRI.orange }" aria-label="Wechsel" />
                <component :is="brick.run.id === current ? 'div' : Link" :href="brick.run.id === current ? undefined : route('activities.show', brick.run.id)"
                    class="flex h-full min-w-[44px] items-center justify-center rounded-xl text-[14px] font-black text-[#0B0B12]"
                    :style="{ flex: brick.run.share, background: TRI.run }">
                    {{ brick.run.km ? fmtNum(brick.run.km) : 'Lauf' }}
                </component>
            </div>
            <div class="flex justify-between gap-3 text-[13px] text-[#A1A1AA]">
                <span>Rad {{ brick.ride.time }}</span>
                <span>Lauf {{ brick.run.time }}<template v-if="brick.run.pace"> · {{ brick.run.pace }} /km</template></span>
            </div>
        </div>

        <div v-if="brick.rows.length" class="mt-2.5 flex flex-col gap-2 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
            <p class="tri-k text-[#A1A1AA]">Soll und Ist</p>
            <div v-for="r in brick.rows" :key="r.label" class="flex items-center justify-between gap-3 text-[15px]">
                <span>{{ r.label }}</span>
                <span class="shrink-0 rounded-full px-2.5 py-1 text-[13px] font-black text-[#0B0B12]"
                    :style="{ background: r.status === 'wie geplant' ? TRI.run : '#FFD60A' }">{{ r.status }}</span>
            </div>
        </div>

        <p class="mt-3 text-[13px] leading-snug text-[#A1A1AA]">Zwei Aufzeichnungen verschiedener Sportarten, höchstens 15 Minuten auseinander, sind eine Koppel. Klappt auch mit einer Uhr ohne Mehrsport.</p>
    </section>
</template>
