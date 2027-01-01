<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import PointsTabs from '@/Components/Points/PointsTabs.vue';
import { useNewNav } from '@/Composables/useNewNav';
/**
 * Trainingsplatz (Paket P3, Board „Trainingsplatz“). Nur mit Vorschau. Der
 * Platz steht hinter dem Avatar; Plätze aus Rennen gibt es nur zu verdienen.
 */
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PlaceScene from '@/Components/Points/PlaceScene.vue';
import SportFigure from '@/Components/Points/SportFigure.vue';
import { useSpaceShop } from '@/Composables/useSpaceShop';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    summary: { type: Object, required: true },
    level_name: { type: String, required: true },
    sports: { type: Object, required: true },
    sport: { type: String, default: 'run' },
});

const current = ref(props.sports[props.sport] ? props.sport : 'run');
const data = computed(() => props.sports[current.value]);
const { busy, error, last, tap } = useSpaceShop();

const pick = (key) => {
    current.value = key;
    last.value = '';
    error.value = '';
    window.history.replaceState(window.history.state, '', route('more.place', { sport: key }));
};

const placeTag = (item) => {
    if (item.active) return { text: 'Aktiv', color: '#C6F432' };
    if (item.owned) return { text: 'Hast du', color: '#C6F432' };
    if (item.earn) return { text: 'Nur verdienen', color: '#FFC21A' };
    if (item.locked) return { text: `ab Stufe ${item.level}`, color: '#8A8A9A' };
    return { text: `${fmtNum(item.price, 0)} P`, color: item.affordable ? '#FF7A1A' : '#8A8A9A' };
};

const figureClass = computed(() => ({
    run: 'bottom-0 h-[176px] w-[126px]',
    bike: 'bottom-[6px] w-[210px]',
    swim: 'bottom-[14px] w-[230px]',
})[current.value]);

// Navigation, Teil 2: mit Vorschau Reiter statt Zurück-Kette.
const nav = useNewNav();
</script>

<template>
    <Head title="Trainingsplatz" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-place-page>
            <div class="mx-auto flex max-w-xl flex-col gap-4 px-4 pb-10 pt-4 lg:pt-10">
                <PointsTabs v-if="nav" active="place" :sport="current" />
                <BackLink v-else :href="route('more.room', { sport: current })" label="Raum" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more.room', { sport: current })" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Raum
                    </Link>
                </BackLink>

                <div class="flex items-end justify-between gap-2 px-1">
                    <div class="min-w-0">
                        <div class="text-[13px] font-extrabold uppercase text-[#A8A8B8]">Dein Trainingsplatz</div>
                        <component :is="nav ? 'h2' : 'h1'" class="font-black leading-[1.05] tracking-[-.035em]" :class="nav ? 'text-[26px]' : 'text-[34px]'" data-place-title>{{ data.place.title }}</component>
                    </div>
                    <Link :href="route('more.points')" class="shrink-0 rounded-2xl bg-[#C6F432] px-3 py-1.5 text-[15px] font-black text-[#0B0B12] transition active:scale-95">
                        {{ fmtNum(summary.balance, 0) }} P
                    </Link>
                </div>

                <div class="relative h-[260px] overflow-hidden rounded-[28px]" data-place-current>
                    <PlaceScene :scene="data.place.scene" />
                    <SportFigure :key="current" :sport="current" :figure="data.figure" :stage="false"
                        class="absolute left-1/2 -translate-x-1/2" :class="figureClass" />
                    <div class="absolute left-3 top-3 max-w-[70%] truncate rounded-xl bg-[#0B0B12]/80 px-2.5 py-1.5 text-[13px] font-black">{{ data.place.caption }}</div>
                    <div v-if="last" class="absolute right-3 top-3 max-w-[50%] truncate rounded-xl bg-[#FF4D6D] px-2.5 py-1.5 text-[13px] font-black" style="transform: rotate(4deg)">{{ last }}</div>
                </div>

                <div class="flex gap-1.5 rounded-[22px] bg-[#1C1C26] p-[5px]">
                    <button v-for="(s, key) in sports" :key="key" type="button"
                        class="h-11 min-w-0 flex-1 rounded-[18px] px-1 text-[14px] font-black transition min-[360px]:text-[15px]"
                        :style="current === key ? { background: '#FF7A1A', color: '#0B0B12' } : { color: '#A8A8B8' }"
                        :data-sport="key" @click="pick(key)">{{ s.label }}</button>
                </div>

                <div v-if="error" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold" role="status">{{ error }}</div>

                <div class="grid grid-cols-2 gap-2.5">
                    <button v-for="item in data.items" :key="item.key" type="button" :disabled="busy"
                        class="flex flex-col gap-2 rounded-[22px] bg-[#1C1C26] p-2.5 text-left transition active:scale-[.98]"
                        :style="{ boxShadow: item.active ? 'inset 0 0 0 3px #C6F432' : 'none', opacity: !item.owned && !item.affordable && !item.earn ? 0.7 : 1 }"
                        :data-item="item.key" :data-active="item.active ? '' : null" @click="tap(item)">
                        <div class="h-16 w-full rounded-2xl" :style="{ background: item.color, opacity: item.earn && !item.owned ? 0.6 : 1 }" />
                        <div class="px-1">
                            <div class="text-[15px] font-black leading-tight" :class="item.earn && !item.owned ? 'text-[#8A8A9A]' : ''">{{ item.name }}</div>
                            <div class="text-[13px] font-extrabold" :style="{ color: placeTag(item).color }">{{ placeTag(item).text }}</div>
                        </div>
                    </button>
                </div>

                <div class="rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
                    <div class="text-[15px] font-black">Der Platz steht hinter deinem Avatar</div>
                    <div class="mt-1 text-[15px] text-[#A8A8B8]">Auf deiner Seite für Freunde, in der Crew und auf dem Bild nach der Einheit. Plätze aus Rennen gibt es nur zu verdienen, etwa die Strecke deines ersten Halbmarathons.</div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
