<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import PointsTabs from '@/Components/Points/PointsTabs.vue';
import { useNewNav } from '@/Composables/useNewNav';
/**
 * Trainingsraum (Paket P3, Board „Raum“). Nur mit Vorschau. Je Sportart ein
 * Raum; je Fach eine Reihe Teile, Tipp auf ein eigenes wählt es, auf ein
 * bezahlbares kauft es. Dieselben Punkte wie im Shop.
 */
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import RoomScene from '@/Components/Points/RoomScene.vue';
import { useSpaceShop } from '@/Composables/useSpaceShop';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    summary: { type: Object, required: true },
    level_name: { type: String, required: true },
    sports: { type: Object, required: true },
    poster: { type: Object, required: true },
    trophies: { type: Number, default: 0 },
    sport: { type: String, default: 'run' },
});

const current = ref(props.sports[props.sport] ? props.sport : 'run');
const data = computed(() => props.sports[current.value]);
const { busy, error, last, tag, tap } = useSpaceShop();

const pick = (key) => {
    current.value = key;
    last.value = '';
    error.value = '';
    window.history.replaceState(window.history.state, '', route('more.room', { sport: key }));
};


// Navigation, Teil 2: mit Vorschau Reiter statt Zurück-Kette.
const nav = useNewNav();
</script>

<template>
    <Head title="Trainingsraum" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-room-page>
            <div class="mx-auto flex max-w-xl flex-col gap-4 px-4 pb-10 pt-4 lg:pt-10">
                <PointsTabs v-if="nav" active="room" :sport="current" />
                <BackLink v-else :href="route('more.avatar', { sport: current })" label="Studio" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more.avatar', { sport: current })" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Studio
                    </Link>
                </BackLink>

                <div class="flex items-end justify-between gap-2 px-1">
                    <div class="min-w-0">
                        <div class="text-[13px] font-extrabold uppercase text-[#A8A8B8]">Dein Trainingsraum</div>
                        <component :is="nav ? 'h2' : 'h1'" class="font-black leading-[1.05] tracking-[-.035em]" :class="nav ? 'text-[26px]' : 'text-[34px]'">{{ data.name }}</component>
                    </div>
                    <Link :href="route('more.points')" class="shrink-0 rounded-2xl bg-[#C6F432] px-3 py-1.5 text-[15px] font-black text-[#0B0B12] transition active:scale-95" data-room-balance>
                        {{ fmtNum(summary.balance, 0) }} P
                    </Link>
                </div>

                <div class="flex gap-1.5 rounded-[22px] bg-[#1C1C26] p-[5px]">
                    <button v-for="(s, key) in sports" :key="key" type="button"
                        class="h-11 min-w-0 flex-1 rounded-[18px] px-1 text-[14px] font-black transition min-[360px]:text-[15px]"
                        :style="current === key ? { background: '#FF7A1A', color: '#0B0B12' } : { color: '#A8A8B8' }"
                        :data-sport="key" @click="pick(key)">{{ s.label }}</button>
                </div>

                <div class="relative overflow-hidden rounded-[28px] bg-[#1C1C26]">
                    <RoomScene :key="current" :sport="current" :scene="data.scene" :poster="poster" />
                    <div v-if="!last" class="pointer-events-none absolute bottom-3 left-3 rounded-xl bg-[#0B0B12]/85 px-2.5 py-1.5 text-[13px] font-black">Tipp auf ein Teil</div>
                    <div v-if="last" class="absolute right-3 top-3 max-w-[60%] truncate rounded-xl bg-[#FF4D6D] px-2.5 py-1.5 text-[13px] font-black" style="transform: rotate(4deg)">{{ last }}</div>
                </div>

                <div class="grid grid-cols-3 gap-2.5">
                    <div class="rounded-[22px] bg-[#1C1C26] px-3.5 py-3">
                        <div class="text-[28px] font-black leading-none" data-room-pieces>{{ data.pieces }}</div>
                        <div class="mt-1.5 text-[11px] font-extrabold uppercase leading-tight text-[#A8A8B8]">Teile im Raum</div>
                    </div>
                    <div class="rounded-[22px] bg-[#1C1C26] px-3.5 py-3">
                        <div class="text-[28px] font-black leading-none" data-room-trophies>{{ trophies }}</div>
                        <div class="mt-1.5 text-[11px] font-extrabold uppercase leading-tight text-[#A8A8B8]">Pokale verdient</div>
                    </div>
                    <div class="rounded-[22px] bg-[#FF7A1A] px-3.5 py-3 text-[#0B0B12]" style="transform: rotate(-2deg)">
                        <div class="truncate text-[19px] font-black leading-none min-[360px]:text-[24px]">{{ data.rarest }}</div>
                        <div class="mt-1.5 text-[10px] font-extrabold uppercase leading-tight min-[360px]:text-[11px]">Raum-Stufe</div>
                    </div>
                </div>

                <div v-if="error" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold" role="status">{{ error }}</div>

                <div v-for="slot in data.slots" :key="`${current}.${slot.key}`" class="flex flex-col gap-2.5 rounded-[22px] bg-[#1C1C26] px-3 pb-3.5 pt-3" :data-room-slot="slot.key">
                    <div class="flex items-baseline justify-between gap-2 px-1">
                        <span class="text-[13px] font-extrabold tracking-[.04em] text-[#A8A8B8]">{{ slot.label }}</span>
                        <span class="truncate text-[13px] text-[#8A8A9A]">{{ slot.hint }}</span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="item in slot.items" :key="item.key" type="button" :disabled="busy"
                            class="flex h-[38px] shrink-0 items-center gap-2 rounded-[19px] pl-3 pr-3.5 text-[14px] font-extrabold transition active:scale-95"
                            :style="{
                                background: item.active ? '#2A2A35' : '#15151D',
                                boxShadow: item.active ? 'inset 0 0 0 2px #C6F432' : `inset 0 0 0 1px ${item.rarity_color}40`,
                                opacity: !item.owned && !item.affordable ? 0.6 : 1,
                            }"
                            :data-item="item.key" :data-active="item.active ? '' : null" @click="tap(item)">
                            <span class="h-[14px] w-[14px] shrink-0 rounded-full" :style="{ background: item.color, boxShadow: 'inset 0 0 0 2px rgba(255,255,255,.18)' }" />
                            <span class="whitespace-nowrap">{{ item.name }}</span>
                            <span v-if="!item.owned" class="whitespace-nowrap" :style="{ color: tag(item).color }">{{ tag(item).text }}</span>
                        </button>
                    </div>
                </div>

                <Link :href="route('more.place', { sport: current })" class="rounded-[22px] bg-[#FF7A1A] p-4 text-center text-[17px] font-black text-[#0B0B12] transition active:scale-[.98]" data-to-place>Draußen: dein Trainingsplatz</Link>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
