<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
/**
 * Ein Teil verbessern (Paket P3, Mockup „Upgrade“). Nur mit Vorschau. Vier
 * Stufen vom Einsteiger zum Profi, darunter, was mit der Stufe des Athleten
 * an der Figur dazukommt. Regeln in `ItemUpgrades`.
 */
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AvatarFigure from '@/Components/Points/AvatarFigure.vue';
import SportFigure from '@/Components/Points/SportFigure.vue';
import ItemPicture from '@/Components/Points/ItemPicture.vue';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    item: { type: Object, required: true },
    owned: { type: Boolean, default: false },
    worn: { type: Boolean, default: false },
    tier: { type: Number, default: 0 },
    tier_name: { type: String, required: true },
    stages: { type: Array, required: true },
    perks: { type: Array, required: true },
    figure: { type: Object, required: true },
    summary: { type: Object, required: true },
    level_name: { type: String, required: true },
    growth: { type: Array, required: true },
});

const CARD = { run: '#FF4D6D', bike: '#7B5CFF', swim: '#00B4D8' };
const LETTER = ['E', 'A', 'L', 'P'];
const busy = ref(false);
const error = ref('');

const tag = (s) => ({
    owned: { text: 'hast du', color: '#C6F432' },
    buyable: { text: `${fmtNum(s.price, 0)} P`, color: '#FF7A1A' },
    locked: { text: `ab Stufe ${s.level}`, color: '#6E6E80' },
    short: { text: `${fmtNum(s.price, 0)} P`, color: '#6E6E80' },
    later: { text: s.level ? `ab Stufe ${s.level}` : `${fmtNum(s.price, 0)} P`, color: '#6E6E80' },
}[s.state]);
const badge = (s) => (s.state === 'owned' ? '#C6F432' : s.state === 'buyable' ? '#FF7A1A' : '#2A2A35');

// Die vier Bilder „Dein Athlet wächst mit“ (wie im Mockup, feste Farben).
const SHOWCASE = {
    1: { jersey: '#2A2A35', accent: '#A8A8B8', shoes: '#A8A8B8', cap: '', glasses: '', watch: '#2A2A35', bg: '#2A2A35', stage: false, card: '#15151D' },
    5: { jersey: '#FF7A1A', accent: '#C6F432', shoes: '#2BD67B', cap: '#0B0B12', glasses: '', watch: '#0B0B12', bg: '#7B5CFF', stage: true, card: '#1C1C26' },
    10: { jersey: '#0A84FF', accent: '#fff', shoes: '#FF4D6D', cap: '', glasses: '#FFC21A', watch: '#C6F432', bg: '#00B4D8', stage: true, card: '#1C1C26' },
    20: { jersey: '#FFC21A', accent: '#0B0B12', shoes: '#0A84FF', cap: '#FF4D6D', glasses: '#0B0B12', watch: '#FFC21A', bg: '#FFC21A', stage: true, card: '#3A2E0A' },
};
const growthCards = computed(() => props.growth.map((g) => {
    const { card, ...look } = SHOWCASE[g.level];
    return { ...g, card, look: { ...look, bib: g.level >= 5 ? String(g.level) : '', medal: g.level >= 10, cheer: g.level >= 10 } };
}));

const upgrade = async (s) => {
    if (s.state !== 'buyable' || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await axios.post(route('avatar.upgrade'), { item: props.item.key }, { headers: { Accept: 'application/json' } });
        router.reload({ preserveScroll: true });
    } catch (e) {
        error.value = e.response?.data?.message ?? 'Das hat nicht geklappt.';
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <Head :title="item.name" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-item-page>
            <div class="mx-auto flex max-w-xl flex-col gap-4 px-4 pb-10 pt-4 lg:pt-10">
                <BackLink :href="route('more.avatar', { sport: item.sport })" label="Studio" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more.avatar', { sport: item.sport })" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Avatar-Studio
                    </Link>
                </BackLink>

                <div class="flex items-end justify-between gap-2 px-1">
                    <div class="min-w-0">
                        <div class="text-[13px] font-extrabold uppercase text-[#A8A8B8]">{{ item.slot_label }} · {{ item.rarity_label }}</div>
                        <h1 class="text-[34px] font-black leading-[1.05] tracking-[-.035em] [overflow-wrap:anywhere]" data-item-title>„{{ item.name }}“ · {{ tier_name }}</h1>
                    </div>
                    <div class="shrink-0 rounded-2xl bg-[#C6F432] px-3 py-1.5 text-[15px] font-black text-[#0B0B12]" data-item-balance>{{ fmtNum(summary.balance, 0) }} P</div>
                </div>

                <div class="relative overflow-hidden rounded-[28px] px-2 pb-3.5 pt-2" :style="{ background: CARD[item.sport] }">
                    <ItemPicture :part="item.slot" :color="item.color" :tier="Math.max(1, tier)" :name="item.name" class="w-full" />
                    <div class="flex flex-wrap gap-1.5 px-2">
                        <div v-for="s in stages" :key="s.tier" class="rounded-xl px-2.5 py-1.5 text-[12px] font-black"
                            :style="s.tier <= tier ? { background: '#0B0B12', color: '#C6F432' } : { background: 'rgba(0,0,0,.18)', color: 'rgba(255,255,255,.6)' }">{{ s.name }}</div>
                    </div>
                </div>

                <div v-if="!owned" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold">Das Teil gehört dir noch nicht. Hol es im Shop, dann kannst du es verbessern.</div>
                <div v-if="error" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold" role="status">{{ error }}</div>

                <h2 class="px-1 text-[22px] font-black">Vom Einsteiger zum Profi</h2>
                <p class="-mt-2.5 px-1 text-[13px] text-[#A8A8B8]">Jedes Hauptteil wächst in vier Stufen: Schuhe beim Laufen, Laufräder auf dem Rad, der Anzug beim Schwimmen.</p>
                <div class="flex flex-col gap-2">
                    <button v-for="s in stages" :key="s.tier" type="button" :disabled="s.state !== 'buyable' || busy"
                        class="flex items-center gap-3 rounded-[20px] bg-[#1C1C26] p-3 text-left transition enabled:active:scale-[.98]"
                        :style="s.state === 'buyable' ? { boxShadow: 'inset 0 0 0 2px #FF7A1A' } : null"
                        :data-stage="s.tier" :data-state="s.state" @click="upgrade(s)">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[14px] text-[17px] font-black text-[#0B0B12]" :style="{ background: badge(s) }">{{ LETTER[s.tier - 1] }}</div>
                        <div class="min-w-0 flex-1">
                            <div class="text-[15px] font-black">{{ s.name }}</div>
                            <div class="text-[13px] text-[#A8A8B8]">{{ s.text }}</div>
                            <div v-if="s.state === 'short'" class="text-[12px] font-bold text-[#6E6E80]">noch {{ fmtNum(s.missing, 0) }} P</div>
                        </div>
                        <div class="whitespace-nowrap text-[13px] font-black" :style="{ color: tag(s).color }">{{ tag(s).text }}</div>
                    </button>
                </div>

                <div class="flex justify-center rounded-[22px] bg-[#1C1C26] py-2">
                    <SportFigure :sport="item.sport" :figure="figure" :class="item.sport === 'run' ? 'h-[220px] w-[160px]' : 'w-full max-w-[320px]'" />
                </div>

                <h2 class="px-1 text-[22px] font-black">Dein Athlet wächst mit</h2>
                <div class="flex gap-2">
                    <div v-for="g in growthCards" :key="g.level" class="flex min-w-0 flex-1 flex-col items-center gap-1 rounded-[20px] px-1 pb-2.5 pt-2"
                        :style="{ background: g.card, opacity: g.reached ? 1 : 0.55 }" :data-growth="g.level" :data-reached="g.reached ? '' : null">
                        <AvatarFigure v-bind="g.look" :gold="g.level >= 20" class="h-[78px] w-[56px]" />
                        <div class="text-[13px] font-black">Stufe {{ g.level }}</div>
                        <div class="text-center text-[10px] font-bold leading-[1.25] text-[#A8A8B8]">{{ g.name }}</div>
                    </div>
                </div>
                <div class="rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
                    <div class="text-[15px] font-extrabold">Mit jeder Stufe kommt etwas dazu</div>
                    <div class="mt-1 text-[13px] text-[#A8A8B8]">Startnummer, Uhr, Medaillen, eigene Jubel-Pose, Spur hinter dem Avatar. Stufen kommen nur vom Trainieren und fallen nie.</div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
