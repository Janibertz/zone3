<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import PointsTabs from '@/Components/Points/PointsTabs.vue';
import { useNewNav } from '@/Composables/useNewNav';
/**
 * Shop (Paket P2, Mockup „Shop“). Nur mit Vorschau. Gekauft wird mit
 * Punkten, die Stufe bleibt; was nur zu verdienen ist, steht unten.
 */
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SportFigure from '@/Components/Points/SportFigure.vue';
import { slotIcon } from '@/Components/Points/slotIcons';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    summary: { type: Object, required: true },
    level_name: { type: String, required: true },
    unlocks: { type: Array, default: () => [] },
    hero: { type: Object, required: true },
    sports: { type: Object, required: true },
    offers: { type: Object, required: true },
    earn: { type: Array, default: () => [] },
});

const sport = ref('run');
const all = ref(false);
const SHOWN = 6;
// Was dir noch nicht gehört zuerst, dann nach Preis (so liefert der Server).
const list = computed(() => {
    const items = [...(props.offers[sport.value] ?? [])].sort((a, b) => Number(a.owned) - Number(b.owned));
    return all.value ? items : items.slice(0, SHOWN);
});
const hidden = computed(() => Math.max(0, (props.offers[sport.value]?.length ?? 0) - SHOWN));
const label = (o) => {
    const l = o.slot_label ?? '';
    return `${l.charAt(0)}${l.slice(1).toLowerCase()} „${o.name}“`;
};
const pickSport = (key) => { sport.value = key; all.value = false; };
const busy = ref('');
const message = ref('');

const heroSlot = computed(() => {
    const l = props.hero.slot_label ?? '';
    return l.charAt(0) + l.slice(1).toLowerCase();
});
const unlockLine = computed(() => {
    if (!props.unlocks.length) return 'Stufen fallen nie, auch nach dem Einkaufen nicht.';
    const names = props.unlocks.slice(0, 3).map((n) => `„${n}“`).join(', ');
    return `Dann gibt es ${names}. Stufen fallen nie, auch nach dem Einkaufen nicht.`;
});

const button = (o) => {
    if (o.owned) return { text: 'Gehört dir', cls: 'bg-[#C6F432] text-[#0B0B12]' };
    if (o.locked) return { text: `Ab Stufe ${o.level}`, cls: 'bg-[#2A2A35] text-[#A8A8B8]' };
    if (o.affordable) return { text: `${fmtNum(o.price, 0)} · Holen`, cls: 'bg-[#FF7A1A] text-[#0B0B12]' };
    return { text: `Noch ${fmtNum(o.missing, 0)}`, cls: 'bg-[#2A2A35] text-[#A8A8B8]' };
};

const buy = async (o) => {
    if (!o.affordable || busy.value) return;
    busy.value = o.key;
    message.value = '';
    try {
        await axios.post(route('avatar.buy'), { item: o.key }, { headers: { Accept: 'application/json' } });
        message.value = `Gekauft: ${o.name}. Steht im Studio, schon angezogen.`;
        router.reload({ preserveScroll: true });
    } catch (e) {
        message.value = e.response?.data?.message ?? 'Das hat nicht geklappt.';
    } finally {
        busy.value = '';
    }
};

// Navigation, Teil 2: mit Vorschau Reiter statt Zurück-Kette.
const nav = useNewNav();
</script>

<template>
    <Head title="Shop" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-avatar-shop>
            <div class="mx-auto flex max-w-xl flex-col gap-3.5 px-4 pb-10 pt-4 lg:pt-10">
                <PointsTabs v-if="nav" active="shop" />
                <BackLink v-else :href="route('more.points')" label="Punkte" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more.points')" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Punkte
                    </Link>
                </BackLink>

                <div class="flex items-center justify-between px-1">
                    <div>
                        <div class="text-[13px] font-extrabold text-[#A8A8B8]">ICH · AVATAR</div>
                        <component :is="nav ? 'h2' : 'h1'" class="font-black leading-[1.05] tracking-[-.035em]" :class="nav ? 'text-[26px]' : 'text-[34px]'">Shop</component>
                    </div>
                    <div class="rounded-[18px] bg-[#C6F432] px-3.5 py-2 text-[15px] font-black text-[#0B0B12]" data-shop-balance>{{ fmtNum(summary.balance, 0) }} Punkte</div>
                </div>

                <div class="flex items-center gap-3.5 rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
                    <div class="flex h-[52px] w-[52px] shrink-0 flex-col items-center justify-center rounded-2xl bg-[#FFC21A] text-[#0B0B12]" style="transform: rotate(-4deg)">
                        <div class="text-[11px] font-extrabold leading-none">STUFE</div>
                        <div class="text-[24px] font-black leading-none">{{ summary.level }}</div>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[15px] font-extrabold">Noch {{ fmtNum(summary.missing, 0) }} Punkte bis <span class="whitespace-nowrap">Stufe {{ summary.next_level }}</span></div>
                        <div class="text-[13px] text-[#A8A8B8]">{{ unlockLine }}</div>
                        <div class="mt-2 h-2 rounded bg-[#2A2A35]"><div class="h-2 rounded bg-[#FFC21A]" :style="{ width: `${Math.round(summary.progress * 100)}%` }" /></div>
                    </div>
                </div>

                <div class="relative flex h-[220px] overflow-hidden rounded-[28px] bg-[#FF4D6D]" data-shop-hero>
                    <svg aria-hidden="true" viewBox="0 0 358 220" preserveAspectRatio="none" class="absolute inset-0 h-full w-full"><path d="M-10 170c60-40 110 20 170-20s120-60 200-20" stroke="#fff" stroke-opacity=".18" stroke-width="14" fill="none" /><path d="M-10 120c60-40 110 20 170-20s120-60 200-20" stroke="#fff" stroke-opacity=".12" stroke-width="14" fill="none" /></svg>
                    <div class="relative flex min-w-0 flex-1 flex-col justify-between py-[18px] pl-[18px]">
                        <div>
                            <div class="inline-block rounded-[10px] bg-[#0B0B12] px-[9px] py-1 text-[12px] font-black text-[#FFC21A]" style="transform: rotate(-3deg)">NEU DIESE WOCHE</div>
                            <div class="mt-2.5 text-[28px] font-black leading-[1.05] tracking-[-.03em]">{{ heroSlot }}<br>„{{ hero.name }}“</div>
                            <div class="mt-1 text-[13px] font-bold">{{ hero.rarity }} · {{ fmtNum(hero.price, 0) }} Punkte · {{ sports[hero.sport].label }}</div>
                        </div>
                        <button v-if="hero.affordable" type="button" class="self-start rounded-2xl bg-[#0B0B12] px-3 py-2 text-[13px] font-extrabold text-[#C6F432] transition active:scale-95" @click="buy(hero)">Holen</button>
                        <div v-else class="self-start rounded-2xl bg-[#0B0B12]/35 px-3 py-2 text-[13px] font-extrabold">{{ button(hero).text }}</div>
                    </div>
                    <div class="relative flex shrink-0 items-end justify-center" :class="hero.sport === 'run' ? 'w-[150px]' : 'w-[180px] items-center pr-2'">
                        <SportFigure :sport="hero.sport" :figure="hero.figure" :stage="false" :class="hero.sport === 'run' ? 'h-[210px] w-[150px]' : 'w-full'" />
                    </div>
                </div>

                <div v-if="message" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold" role="status">{{ message }}</div>

                <div class="flex items-center justify-between px-1 pt-1">
                    <h2 class="text-[22px] font-black tracking-[-.02em]">Kannst du dir holen</h2>
                </div>
                <div class="flex gap-1.5 rounded-[22px] bg-[#1C1C26] p-[5px]">
                    <button v-for="(s, key) in sports" :key="key" type="button"
                        class="h-10 min-w-0 flex-1 rounded-[18px] px-1 text-[14px] font-black transition min-[360px]:text-[15px]"
                        :style="sport === key ? { background: s.color, color: s.ink } : { color: '#A8A8B8' }"
                        :data-shop-sport="key" @click="pickSport(key)">{{ s.label }}</button>
                </div>
                <div class="grid grid-cols-2 gap-2.5">
                    <div v-for="o in list" :key="o.key" class="flex min-w-0 flex-col gap-2 rounded-[22px] bg-[#1C1C26] p-3" :data-offer="o.key">
                        <div class="flex h-[70px] items-center justify-center rounded-2xl bg-[#2A2A35]">
                            <svg aria-hidden="true" width="58" height="46" viewBox="0 0 60 48"><path :d="slotIcon(o.slot)" :fill="o.color" fill-rule="evenodd" /></svg>
                        </div>
                        <div class="min-w-0">
                            <div class="text-[15px] font-extrabold leading-tight [overflow-wrap:anywhere]">{{ label(o) }}</div>
                            <div class="text-[12px] font-extrabold" :style="{ color: o.rarity_color }">{{ o.rarity }}</div>
                        </div>
                        <button type="button" class="h-11 rounded-[22px] text-[14px] font-black transition active:scale-95 disabled:active:scale-100"
                            :class="button(o).cls" :disabled="!o.affordable || busy === o.key" @click="buy(o)">{{ button(o).text }}</button>
                    </div>
                </div>

                <button v-if="hidden && !all" type="button" class="h-11 rounded-[22px] bg-[#1C1C26] text-[15px] font-black text-[#C6F432] transition active:scale-[.98]"
                    data-shop-more @click="all = true">Alle {{ fmtNum(offers[sport].length, 0) }} zeigen</button>

                <h2 class="px-1 pt-1 text-[22px] font-black tracking-[-.02em]">Nur verdienen</h2>
                <div class="-mx-4 flex snap-x gap-2.5 overflow-x-auto px-4 pb-1 [scrollbar-width:none] lg:mx-0 lg:grid lg:grid-cols-3 lg:overflow-visible lg:px-0">
                    <div v-for="e in earn" :key="e.key" class="w-[31%] min-w-[108px] shrink-0 snap-start lg:w-auto rounded-[20px] bg-[#1C1C26] p-3"
                        :style="{ boxShadow: e.owned ? 'inset 0 0 0 2px #C6F432' : 'inset 0 0 0 2px #FFC21A55' }" :data-earn="e.key">
                        <div class="text-[26px] font-black leading-none" :class="e.owned ? 'text-[#C6F432]' : 'text-[#FFC21A]'">{{ e.badge }}</div>
                        <div class="mt-1.5 text-[14px] font-extrabold leading-tight">{{ e.name }}</div>
                        <div class="text-[12px] text-[#A8A8B8]">{{ e.owned ? 'Gehört dir' : e.text }}</div>
                    </div>
                </div>

                <Link :href="route('more.avatar')" class="mt-1 rounded-[22px] bg-[#FF7A1A] p-4 text-center text-[17px] font-black text-[#0B0B12] transition active:scale-[.98]">Zum Avatar-Studio</Link>

                <div class="px-3 pt-2 text-center text-[13px] text-[#A8A8B8]">Punkte gibt es nur fürs Trainieren, nie für Geld. Items sehen gut aus, machen aber niemanden schneller.</div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
