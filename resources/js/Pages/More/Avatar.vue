<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import PointsTabs from '@/Components/Points/PointsTabs.vue';
import { useNewNav } from '@/Composables/useNewNav';
/**
 * Avatar-Studio (Paket P2, Mockup „Studio“). Nur mit Vorschau. Je Sportart
 * eine Figur und die Fächer; Tipp auf ein eigenes Teil zieht es an, Tipp auf
 * ein bezahlbares kauft es (und zieht es an).
 */
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SportFigure from '@/Components/Points/SportFigure.vue';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    summary: { type: Object, required: true },
    level_name: { type: String, required: true },
    sports: { type: Object, required: true },
    sport: { type: String, default: 'run' },
});

const current = ref(props.sports[props.sport] ? props.sport : 'run');
const data = computed(() => props.sports[current.value]);
const last = ref('');
const busy = ref(false);
const error = ref('');

// P3: das eine verbesserbare Hauptteil je Sportart (ItemUpgrades::SLOTS).
const UPGRADE_SLOT = { run: 'shoes', bike: 'wheels', swim: 'suit' };
const upgradable = (slot) => UPGRADE_SLOT[current.value] === slot.key && !!slot.worn;

const lastLabel = computed(() => last.value || `${data.value.label} · Stufe ${props.summary.level}`);

const pick = (key) => {
    current.value = key;
    last.value = `${props.sports[key].label} gewählt`;
    error.value = '';
    window.history.replaceState(window.history.state, '', route('more.avatar', { sport: key }));
};

const tag = (slot, item) => {
    if (slot.worn === item.key) return { text: 'an', color: '#C6F432' };
    if (item.owned) return { text: item.rarity, color: item.rarity_color };
    if (item.earn) return { text: 'verdienen', color: '#FFC21A' };
    if (item.locked) return { text: `ab Stufe ${item.level}`, color: '#6E6E80' };
    if (item.price) return { text: fmtNum(item.price, 0), color: item.affordable ? '#FF7A1A' : '#6E6E80' };
    return { text: item.rarity, color: '#6E6E80' };
};

const nowOf = (slot) => slot.items.find((i) => i.key === slot.worn) ?? slot.items[0];

const reload = () => router.reload({ only: ['summary', 'sports', 'level_name'], preserveScroll: true });

const tap = async (slot, item) => {
    if (busy.value || slot.worn === item.key) return;
    error.value = '';
    if (!item.owned && !item.affordable) {
        if (item.earn) error.value = `„${item.name}“ gibt es nur zu verdienen: ${item.earn}.`;
        else if (item.locked) error.value = `„${item.name}“ gibt es ab Stufe ${item.level}.`;
        else if (item.price) error.value = `Für „${item.name}“ fehlen noch ${fmtNum(item.missing, 0)} Punkte.`;
        return;
    }
    busy.value = true;
    try {
        if (item.owned) {
            await axios.post(route('avatar.wear'), { item: item.key }, { headers: { Accept: 'application/json' } });
            last.value = `An: ${item.name}`;
        } else {
            await axios.post(route('avatar.buy'), { item: item.key }, { headers: { Accept: 'application/json' } });
            last.value = `Gekauft: ${item.name}`;
        }
        reload();
    } catch (e) {
        error.value = e.response?.data?.message ?? 'Das hat nicht geklappt.';
    } finally {
        busy.value = false;
    }
};

// Navigation, Teil 2: mit Vorschau Reiter statt Zurück-Kette.
const nav = useNewNav();
</script>

<template>
    <Head title="Avatar-Studio" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-avatar-studio>
            <div class="mx-auto flex max-w-xl flex-col gap-4 px-4 pb-10 pt-4 lg:pt-10">
                <PointsTabs v-if="nav" active="studio" :sport="current" />
                <BackLink v-else :href="route('more.points')" label="Punkte" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more.points')" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Punkte
                    </Link>
                </BackLink>

                <div class="flex items-end justify-between gap-2 px-1">
                    <div class="min-w-0">
                        <div class="text-[13px] font-extrabold uppercase text-[#A8A8B8]">Stufe {{ summary.level }} · {{ level_name }}</div>
                        <component :is="nav ? 'h2' : 'h1'" class="font-black leading-[1.05] tracking-[-.035em]" :class="nav ? 'text-[26px]' : 'text-[34px]'">Avatar-Studio</component>
                    </div>
                    <Link :href="route('more.shop')" class="shrink-0 rounded-2xl bg-[#C6F432] px-3 py-1.5 text-[15px] font-black text-[#0B0B12] transition active:scale-95" data-avatar-balance>
                        {{ fmtNum(summary.balance, 0) }} P
                    </Link>
                </div>

                <div class="flex gap-1.5 rounded-[22px] bg-[#1C1C26] p-[5px]">
                    <button v-for="(s, key) in sports" :key="key" type="button"
                        class="h-11 min-w-0 flex-1 rounded-[18px] px-1 text-[14px] font-black transition min-[360px]:text-[15px]"
                        :style="current === key ? { background: s.color, color: s.ink } : { color: '#A8A8B8' }"
                        :data-sport="key" @click="pick(key)">{{ s.label }}</button>
                </div>

                <div class="relative flex min-h-[270px] items-center justify-center">
                    <SportFigure :key="current" :sport="current" :figure="data.figure"
                        :class="current === 'run' ? 'h-[266px] w-[190px]' : 'w-full max-w-[358px]'" />
                    <div class="absolute right-1 top-2 max-w-[60%] truncate rounded-xl bg-[#FF4D6D] px-2.5 py-1.5 text-[13px] font-black" style="transform: rotate(4deg)">{{ lastLabel }}</div>
                </div>

                <div v-if="error" class="rounded-2xl bg-[#2A2A35] px-4 py-3 text-[15px] font-semibold" role="status">{{ error }}</div>

                <div class="flex items-baseline justify-between px-1">
                    <h2 class="text-[22px] font-black">Ausrüstung</h2>
                    <div class="text-[13px] text-[#A8A8B8]">{{ data.owned }} von {{ data.total }} Teilen</div>
                </div>

                <div v-for="slot in data.slots" :key="`${current}.${slot.key}`" class="flex flex-col gap-2.5 rounded-[22px] bg-[#1C1C26] px-3 pb-3.5 pt-3" :data-slot="slot.key">
                    <div class="flex items-baseline justify-between gap-2 px-1">
                        <div class="text-[13px] font-extrabold tracking-[.04em] text-[#A8A8B8]">{{ slot.label }}</div>
                        <div class="min-w-0 truncate text-right text-[15px] font-extrabold" :style="{ color: nowOf(slot).rarity_color }">{{ nowOf(slot).name }} · {{ nowOf(slot).rarity }}</div>
                    </div>
                    <Link v-if="upgradable(slot)" :href="route('more.item', { item: slot.worn })"
                        class="flex items-center justify-between gap-2 rounded-2xl bg-[#2A2A35] px-3 py-2.5 transition active:scale-[.98]" data-upgrade-link>
                        <span class="min-w-0 text-[14px] font-extrabold min-[360px]:text-[15px]">Verbessern: Einsteiger bis Profi</span>
                        <span class="shrink-0 text-[15px] font-black text-[#C6F432]">›</span>
                    </Link>
                    <div class="grid grid-cols-4 gap-2">
                        <button v-for="item in slot.items" :key="item.key" type="button" :aria-label="item.name"
                            class="flex min-w-0 flex-col items-center gap-1 rounded-2xl px-1 py-2 transition active:scale-95"
                            :style="{
                                background: slot.worn === item.key ? '#2A2A35' : '#15151D',
                                boxShadow: slot.worn === item.key ? 'inset 0 0 0 3px #C6F432' : `inset 0 0 0 1px ${item.rarity_color}40`,
                            }"
                            :data-item="item.key" :data-worn="slot.worn === item.key ? '' : null" @click="tap(slot, item)">
                            <div class="h-[34px] w-[34px] rounded-xl" :style="{ background: item.color, boxShadow: 'inset 0 0 0 2px rgba(255,255,255,.18)', opacity: item.owned ? 1 : 0.5 }" />
                            <div class="max-w-full truncate text-[11px] font-extrabold leading-[1.15]">{{ item.name }}</div>
                            <div class="whitespace-nowrap text-[10px] font-extrabold" :style="{ color: tag(slot, item).color }">{{ tag(slot, item).text }}</div>
                        </button>
                    </div>
                </div>

                <Link :href="route('more.room', { sport: current })" class="rounded-[22px] bg-[#FF7A1A] p-4 text-center text-[17px] font-black text-[#0B0B12] transition active:scale-[.98]" data-to-room>Zum Trainingsraum</Link>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
