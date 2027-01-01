<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useNewNav } from '@/Composables/useNewNav';
import UserAvatar from '@/Components/UserAvatar.vue';
import SettingsSearch from '@/Components/Training/SettingsSearch.vue';
import { fmtNum } from '@/Composables/useFormat';
import { sessionType } from '@/Composables/useSessionTypes';

/**
 * „Ich“ am Telefon im mutigen Design (Paket 5, Board „Ich“): Titel mit
 * „Einstellungen“, die blaue Karte mit Bild und Form, Rennen und Statistik
 * als Kacheln, die Suche und die Sportarten als Stapel in ihrer Farbe.
 * Eine ausgeschaltete Sportart ist keine Karte, sondern eine gestrichelte
 * Marke in der untersten.
 */
const props = defineProps({
    user:     { type: Object, required: true },
    summary:  { type: Object, required: true },
    sports:   { type: Object, required: true },
    search:   { type: Object, default: () => ({}) },
    formLines: { type: Array, default: () => [] },
    badge:    { type: String, default: null },
});

const SPORTS = [
    { key: 'run',      name: 'Laufen',    route: 'more.run',      tone: sessionType('easy_run') },
    { key: 'bike',     name: 'Rad',       route: 'more.bike',     tone: sessionType('cross_training', 'Ride') },
    { key: 'strength', name: 'Kraft',     route: 'more.strength', tone: sessionType('strength') },
    { key: 'swim',     name: 'Schwimmen', route: 'more.swim',     tone: sessionType('cross_training', 'Swim') },
];
const TILT = ['-rotate-1', 'rotate-1', '-rotate-[0.6deg]', 'rotate-[0.6deg]'];

const all = computed(() => SPORTS.map(c => ({ ...c, ...(props.sports[c.key] ?? {}) })));
const on = computed(() => all.value.filter(c => c.on));
const off = computed(() => all.value.filter(c => !c.on));

const goal = computed(() => props.summary.goal);
const goalLine = computed(() => {
    const g = goal.value;
    if (!g) return 'Ziel eintragen';
    const days = g.days === 1 ? 'Tag' : 'Tage';
    if (g.days === 0) return g.name ?? g.line;
    return g.open || !g.name ? `${days} · ${g.line}` : `${days} bis ${g.name}`;
});
const month = computed(() => props.summary.month);

// Navigation, Teil 2 (Vorschau): die Pille „Einstellungen“ fällt weg, die Zeile
// unten bleibt — ein Weg statt zwei.
const nav = useNewNav();
</script>

<template>
    <div data-testid="bold-me" class="flex flex-col gap-3.5">
        <div class="flex items-end justify-between gap-3">
            <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink">Ich</h1>
            <Link v-if="!nav" :href="route('more.settings')"
                class="flex h-11 shrink-0 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97]">
                Einstellungen
            </Link>
        </div>

        <!-- Wer ich bin: das Bild führt zum Profilbild, der Rest zu Laufen (Schwelle, Puls, Modell). -->
        <div class="flex -rotate-[1.5deg] items-center gap-3.5 rounded-[28px] bg-brand p-[18px] text-white">
            <Link :href="route('profile.edit', { section: 'personal' })" class="relative shrink-0 active:opacity-80" aria-label="Profilbild ändern">
                <UserAvatar :user="user" size="lg" class="!h-16 !w-16 !bg-[#0B0B12] !text-[22px] !shadow-none [&>span]:!text-white" />
                <span class="absolute -bottom-0.5 -right-0.5 flex h-6 w-6 items-center justify-center rounded-full bg-white text-[#0B0B12]" aria-hidden="true">
                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 0 1 5.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 0 0-1.134-.175 2.31 2.31 0 0 1-1.64-1.055l-.822-1.316a2.192 2.192 0 0 0-1.736-1.039 48.774 48.774 0 0 0-5.232 0 2.192 2.192 0 0 0-1.736 1.039l-.821 1.316Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 1 1-9 0 4.5 4.5 0 0 1 9 0Z" /></svg>
                </span>
            </Link>
            <Link :href="route('more.run')" class="min-w-0 flex-1 active:opacity-80">
                <span class="flex items-center gap-2">
                    <span class="truncate text-[22px] font-black leading-7 tracking-[-0.03em]">{{ user.name }}</span>
                    <span v-if="badge" class="shrink-0 rounded-full bg-[#0B0B12] px-2 py-0.5 text-[11px] font-extrabold text-white">{{ badge }}</span>
                </span>
                <span v-for="line in formLines" :key="line" class="block text-[14px] font-bold leading-[1.3]">{{ line }}</span>
            </Link>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
            <Link :href="route('events.index')"
                class="min-w-0 rotate-[1.2deg] rounded-3xl bg-sport-tempo p-4 text-[#0B0B12] transition-transform duration-150 ease-out-strong active:scale-[0.98]">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ goal?.open ? 'Ziel' : 'Rennen' }}</span>
                <span class="mt-1.5 block text-[44px] font-black leading-none tracking-[-0.05em] max-[359px]:text-[36px]">
                    <template v-if="!goal">–</template>
                    <template v-else-if="goal.days === 0">Heute</template>
                    <template v-else>{{ fmtNum(goal.days) }}</template>
                </span>
                <span class="mt-0.5 block text-[13px] font-extrabold leading-[1.25] hyphens-auto" lang="de">{{ goalLine }}</span>
            </Link>
            <Link :href="route('statistics.index')"
                class="min-w-0 rounded-3xl bg-surface p-4 text-ink transition-transform duration-150 ease-out-strong active:scale-[0.98]">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.08em] text-ink-3">Statistik</span>
                <span class="mt-1.5 block text-[44px] font-black leading-none tracking-[-0.05em] max-[359px]:text-[36px]">{{ fmtNum(Math.round(month.km)) }}</span>
                <span class="mt-0.5 block text-[13px] font-extrabold leading-[1.25] text-ink-3">km im {{ month.label }}</span>
            </Link>
        </div>

        <SettingsSearch :values="search" bold />

        <section>
            <h2 class="mb-3 mt-0.5 text-[22px] font-black tracking-[-0.03em] text-ink">Deine Sportarten</h2>
            <div data-testid="bold-sports" class="flex flex-col">
                <div v-for="(c, i) in on" :key="c.key"
                    class="relative rounded-[26px] px-[18px] pt-4"
                    :class="[c.tone.dot, c.tone.on, TILT[i % TILT.length], i > 0 ? '-mt-16' : '', i === on.length - 1 ? 'pb-4' : 'min-h-[120px]']">
                    <Link :href="route(c.route)" class="flex items-baseline justify-between gap-3 active:opacity-70">
                        <span class="text-[20px] font-black">{{ c.name }}</span>
                        <span class="min-w-0 truncate text-[14px] font-extrabold">{{ c.title }}</span>
                    </Link>
                    <template v-if="i === on.length - 1">
                        <Link :href="route(c.route)" class="mt-0.5 block truncate text-[13px] font-bold opacity-80 active:opacity-60">{{ c.line }}</Link>
                        <div v-if="off.length" class="mt-3.5 flex flex-wrap items-center gap-2 text-[14px] font-extrabold">
                            <Link v-for="o in off" :key="o.key" :href="route(o.route)"
                                class="flex min-h-[36px] items-center whitespace-nowrap rounded-full border-2 border-dashed border-current px-2.5 active:opacity-60">{{ o.name }}: aus</Link>
                            <span class="opacity-80">Tippen schaltet ein</span>
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </div>
</template>
