<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import PointsTabs from '@/Components/Points/PointsTabs.vue';
import { useNewNav } from '@/Composables/useNewNav';
/**
 * „So gibt es Punkte“ (Paket P1, Mockup Board 4). Nur mit Vorschau. Dunkel
 * wie im Mockup, unabhängig von der Darstellung: die Punkte-Welt (Karte,
 * später Shop und Avatar) ist eine Bühne für sich.
 */
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AvatarFigure from '@/Components/Points/AvatarFigure.vue';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    summary: { type: Object, required: true },
    rules: { type: Array, required: true },
    recent: { type: Array, default: () => [] },
    avatar: { type: Object, default: () => ({}) },
});

const dayLabel = (iso) => new Date(`${iso}T12:00:00`).toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' });

// Navigation, Teil 2: mit Vorschau Reiter statt Zurück-Kette.
const nav = useNewNav();
</script>

<template>
    <Head :title="nav ? 'Punkte' : 'So gibt es Punkte'" />
    <AuthenticatedLayout dark>
        <div class="min-h-screen bg-[#0B0B12] text-white" data-points-page>
            <div class="mx-auto flex max-w-xl flex-col gap-3.5 px-4 pb-10 pt-4 lg:pt-10">
                <PointsTabs v-if="nav" active="points" />
                <BackLink v-else :href="route('more')" label="Ich" tone="inherit" class="text-[#FF7A1A]">
                    <Link :href="route('more')" class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
                        <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>
                        Ich
                    </Link>
                </BackLink>

                <div class="px-1">
                    <!-- Mit den Reitern steht „Punkte“ schon darüber: keine zweite Überschrift. -->
                    <template v-if="!nav">
                        <div class="text-[13px] font-extrabold text-[#A8A8B8]">ICH · PUNKTE</div>
                        <h1 class="text-[34px] font-black leading-[1.05] tracking-[-.035em]">So gibt es Punkte</h1>
                    </template>
                    <p class="mt-1.5 text-[15px] text-[#A8A8B8]">Für Dranbleiben, nicht für Kilometer. Wer mehr läuft als geplant, bekommt nicht mehr.</p>
                </div>

                <div class="flex items-center gap-3 overflow-hidden rounded-3xl bg-[#7B5CFF] py-3 pl-[18px] pr-2">
                    <div class="min-w-0 flex-1">
                        <div class="text-[13px] font-semibold opacity-85">Stufe {{ summary.level }}</div>
                        <div class="font-rounded text-[40px] font-black leading-none tracking-[-.04em]" data-points-lifetime>{{ fmtNum(summary.lifetime, 0) }}</div>
                        <div class="text-[13px] font-semibold">Punkte · diese Woche +{{ fmtNum(summary.week, 0) }}</div>
                        <div class="mt-2.5 h-2 rounded bg-[#0B0B12]/30">
                            <div class="h-2 rounded bg-[#C6F432]" :style="{ width: `${Math.round(summary.progress * 100)}%` }" />
                        </div>
                        <div class="mt-1.5 text-[13px] font-semibold">Noch {{ fmtNum(summary.missing, 0) }} bis Stufe {{ summary.next_level }}</div>
                    </div>
                    <Link :href="route('more.avatar')" class="shrink-0 transition active:scale-95" aria-label="Avatar-Studio"><AvatarFigure class="h-[140px] w-[100px]" v-bind="avatar" :stage="false" /></Link>
                </div>

                <div class="rounded-3xl bg-[#1C1C26] px-4 py-1">
                    <div v-for="(r, i) in rules" :key="i" class="flex items-center gap-3 py-[11px]"
                        :class="i < rules.length - 1 ? 'border-b border-[#2A2A35]' : ''">
                        <div class="h-[34px] w-2.5 shrink-0 rounded-[5px]" :style="{ background: r.color }" />
                        <div class="min-w-0 flex-1">
                            <div class="text-[15px] font-extrabold">{{ r.title }}</div>
                            <div class="text-[13px] text-[#A8A8B8]">{{ r.detail }}</div>
                        </div>
                        <div class="font-rounded whitespace-nowrap text-[17px] font-black text-[#C6F432]">+{{ r.points }}</div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-2.5 py-1">
                    <div class="rounded-[22px] bg-[#2BD67B] p-3.5 text-[#0B0B12]" style="transform: rotate(-1.5deg)">
                        <div class="text-[17px] font-black leading-[1.15]">Krank oder Pause?</div>
                        <div class="mt-1 text-[13px] font-semibold">Kostet nichts. Keine Serie reißt, nichts verfällt.</div>
                    </div>
                    <div class="rounded-[22px] bg-[#7B5CFF] p-3.5" style="transform: rotate(1.5deg)">
                        <div class="text-[17px] font-black leading-[1.15]">Kein Abzug</div>
                        <div class="mt-1 text-[13px] font-semibold">Eine verpasste Einheit bringt nichts, nimmt aber auch nichts.</div>
                    </div>
                </div>

                <div class="rounded-[22px] bg-[#1C1C26] px-4 py-3.5">
                    <div class="text-[15px] font-extrabold">Etwa 150 bis 250 Punkte die Woche</div>
                    <div class="mt-1 text-[13px] text-[#A8A8B8]">bei vier Einheiten. Ausgeben kannst du sie im Shop, die Stufe bleibt.</div>
                </div>

                <div class="grid grid-cols-2 gap-2.5">
                    <Link :href="route('more.shop')" class="rounded-[22px] bg-[#FF7A1A] px-4 py-3.5 text-[#0B0B12] transition active:scale-[.98]" data-points-shop>
                        <div class="text-[17px] font-black">Shop</div>
                        <div class="text-[13px] font-semibold">{{ fmtNum(summary.balance, 0) }} Punkte zum Ausgeben</div>
                    </Link>
                    <Link :href="route('more.avatar')" class="rounded-[22px] bg-[#C6F432] px-4 py-3.5 text-[#0B0B12] transition active:scale-[.98]" data-points-studio>
                        <div class="text-[17px] font-black">Avatar-Studio</div>
                        <div class="text-[13px] font-semibold">Laufen, Rad, Schwimmen</div>
                    </Link>
                    <Link :href="route('more.room')" class="rounded-[22px] bg-[#1C1C26] px-4 py-3.5 text-white transition active:scale-[.98]" data-points-room>
                        <div class="text-[15px] font-black hyphens-auto min-[360px]:text-[17px]" lang="de">Trainingsraum</div>
                        <div class="text-[13px] font-semibold text-[#A8A8B8]">Keller, Höhle, Beckenrand</div>
                    </Link>
                    <Link :href="route('more.place')" class="rounded-[22px] bg-[#1C1C26] px-4 py-3.5 text-white transition active:scale-[.98]" data-points-place>
                        <div class="text-[15px] font-black hyphens-auto min-[360px]:text-[17px]" lang="de">Trainingsplatz</div>
                        <div class="text-[13px] font-semibold text-[#A8A8B8]">Hinter deinem Avatar</div>
                    </Link>
                </div>

                <template v-if="recent.length">
                    <h2 class="mt-3 px-1 text-[22px] font-black tracking-[-.02em]">Zuletzt bekommen</h2>
                    <div class="rounded-3xl bg-[#1C1C26] px-4 py-1">
                        <div v-for="(e, i) in recent" :key="i" class="flex items-center gap-3 py-[11px]"
                            :class="i < recent.length - 1 ? 'border-b border-[#2A2A35]' : ''">
                            <div class="h-[34px] w-2.5 shrink-0 rounded-[5px]" :style="{ background: e.color }" />
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-[15px] font-extrabold">{{ e.title }}</div>
                                <div class="truncate text-[13px] text-[#A8A8B8]">{{ dayLabel(e.date) }}<template v-if="e.detail"> · {{ e.detail }}</template></div>
                            </div>
                            <div class="font-rounded whitespace-nowrap text-[17px] font-black text-[#C6F432]">+{{ fmtNum(e.points, 0) }}</div>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
