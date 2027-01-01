<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useNewNav } from '@/Composables/useNewNav';
import UserAvatar from '@/Components/UserAvatar.vue';
import SettingsSearch from '@/Components/Training/SettingsSearch.vue';
import { fmtNum } from '@/Composables/useFormat';
import { sessionType } from '@/Composables/useSessionTypes';
import { hoursClock } from '@/Composables/useTrainingSetup';

/**
 * „Ich“ ab `lg` im mutigen Design (Runde 2, Board „Ich · Desktop“): Titel mit
 * Suche und „Einstellungen“, die blaue Karte neben Rennen und Statistik, die
 * Sportarten als Kacheln nebeneinander und die Woche als kleiner Ring.
 * Eine ausgeschaltete Sportart ist eine gestrichelte Kachel.
 */
const props = defineProps({
    user:      { type: Object, required: true },
    summary:   { type: Object, required: true },
    sports:    { type: Object, required: true },
    overview:  { type: Object, required: true },
    search:    { type: Object, default: () => ({}) },
    formLines: { type: Array, default: () => [] },
    badge:     { type: String, default: null },
});

const SPORTS = [
    { key: 'run',      name: 'Laufen',    route: 'more.run',      tone: sessionType('easy_run') },
    { key: 'strength', name: 'Kraft',     route: 'more.strength', tone: sessionType('strength') },
    { key: 'bike',     name: 'Rad',       route: 'more.bike',     tone: sessionType('cross_training', 'Ride') },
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
const monthLine = computed(() => {
    const n = month.value.runs;
    return n === 1 ? '1 Lauf in diesem Monat' : `${fmtNum(n ?? 0)} Läufe in diesem Monat`;
});

// Der Ring zeigt, wie viele der sieben Tage Training tragen.
const trainDays = computed(() => (props.overview.days ?? []).filter(d => d.available).length);
const R = 36;
const C = 2 * Math.PI * R;
const dash = computed(() => `${(C * trainDays.value) / 7} ${C}`);

// Navigation, Teil 2 (Vorschau): die Pille „Einstellungen“ fällt weg, die Zeile
// unten bleibt — ein Weg statt zwei.
const nav = useNewNav();
</script>

<template>
    <div data-testid="bold-me-desk" class="flex flex-col gap-6">
        <div class="flex items-center gap-3">
            <h1 class="mr-auto text-[52px] font-black leading-none tracking-[-0.05em] text-ink">Ich</h1>
            <div class="w-[340px] max-w-[40%]"><SettingsSearch :values="search" bold /></div>
            <Link v-if="!nav" :href="route('more.settings')"
                class="flex h-12 shrink-0 items-center rounded-full bg-surface px-5 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97]">
                Einstellungen
            </Link>
        </div>

        <div class="grid grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)_minmax(0,1fr)] gap-4">
            <!-- Wer ich bin: das Bild führt zum Profilbild, der Rest zu Laufen. -->
            <div class="flex min-h-[220px] -rotate-1 items-center gap-6 rounded-[36px] bg-brand p-7 text-white">
                <Link :href="route('profile.edit', { section: 'personal' })" class="relative shrink-0 active:opacity-80" aria-label="Profilbild ändern">
                    <UserAvatar :user="user" size="lg" class="!h-[112px] !w-[112px] !bg-white !text-[40px] !shadow-none [&>span]:!text-brand xl:!h-[120px] xl:!w-[120px]" />
                </Link>
                <Link :href="route('more.run')" class="min-w-0 flex-1 active:opacity-80">
                    <span class="block text-[32px] font-black leading-[1.05] tracking-[-0.04em] hyphens-auto xl:text-[40px]" lang="de">{{ user.name }}</span>
                    <span v-for="(line, i) in formLines" :key="line" class="block font-bold leading-[1.35]"
                        :class="i === 0 ? 'mt-2 text-[17px]' : 'text-[14px]'">{{ line }}<template v-if="badge && i === formLines.length - 1"> · {{ badge }}</template></span>
                </Link>
            </div>

            <Link :href="route('events.index')" data-testid="bold-me-race"
                class="min-w-0 rotate-1 rounded-[36px] bg-sport-tempo p-7 text-[#0B0B12] transition-transform duration-150 ease-out-strong active:scale-[0.98]">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.1em]">{{ goal?.open ? 'Ziel' : 'Rennen' }}</span>
                <span class="mt-3 block text-[72px] font-black leading-[0.9] tracking-[-0.06em] xl:text-[96px]">
                    <template v-if="!goal">–</template>
                    <template v-else-if="goal.days === 0">Heute</template>
                    <template v-else>{{ fmtNum(goal.days) }}</template>
                </span>
                <span class="mt-2 block text-[16px] font-extrabold leading-[1.25] hyphens-auto" lang="de">{{ goalLine }}</span>
            </Link>

            <Link :href="route('statistics.index')" data-testid="bold-me-stats"
                class="min-w-0 rounded-[36px] bg-surface p-7 text-ink transition-transform duration-150 ease-out-strong active:scale-[0.98]">
                <span class="block text-[11px] font-extrabold uppercase tracking-[0.1em] text-ink-3">Statistik · {{ month.label }}</span>
                <span class="mt-3 block whitespace-nowrap text-[72px] font-black leading-[0.9] tracking-[-0.06em] xl:text-[96px]">{{ fmtNum(Math.round(month.km)) }}<span class="ml-1.5 text-[18px] font-extrabold tracking-normal text-ink-3">km</span></span>
                <span class="mt-2 block text-[14px] font-extrabold leading-[1.25] text-sport-easy-ink">{{ monthLine }}</span>
            </Link>
        </div>

        <section>
            <h2 class="mb-4 text-[22px] font-black tracking-[-0.03em] text-ink">Deine Sportarten</h2>
            <div data-testid="bold-sports-desk" class="flex flex-wrap gap-4">
                <Link v-for="(c, i) in on" :key="c.key" :href="route(c.route)"
                    class="flex min-h-[190px] min-w-[150px] flex-1 flex-col justify-between rounded-[30px] p-5 transition-transform duration-150 ease-out-strong active:scale-[0.98]"
                    :class="[c.tone.dot, c.tone.on, TILT[i % TILT.length]]">
                    <span class="text-[26px] font-black leading-none tracking-[-0.04em]">{{ c.name }}</span>
                    <span class="text-[14px] font-extrabold leading-[1.3] hyphens-auto" lang="de">{{ c.title }}<template v-if="c.line"><br><span class="font-bold opacity-80">{{ c.line }}</span></template></span>
                </Link>
                <Link v-for="o in off" :key="o.key" :href="route(o.route)"
                    class="flex min-h-[190px] w-[176px] shrink-0 items-center justify-center rounded-[30px] border-2 border-dashed border-ink-3/50 px-3 text-center text-[15px] font-extrabold text-ink-3 transition-colors hover:text-ink active:opacity-60">
                    {{ o.name }}: aus
                </Link>
                <Link :href="route('more.week')" data-testid="bold-week-ring-desk" aria-label="Deine Woche gestalten"
                    class="flex min-h-[190px] w-[290px] shrink-0 items-center gap-4 rounded-[30px] bg-surface p-6 transition-transform duration-150 ease-out-strong active:scale-[0.98] max-xl:w-[220px] max-xl:flex-col max-xl:justify-center max-xl:gap-2 max-xl:text-center">
                    <span class="relative h-[88px] w-[88px] shrink-0">
                        <svg viewBox="0 0 88 88" class="h-full w-full -rotate-90" aria-hidden="true">
                            <circle cx="44" cy="44" :r="R" fill="none" stroke="rgb(var(--z-surface-2))" stroke-width="12" />
                            <circle cx="44" cy="44" :r="R" fill="none" stroke="currentColor" class="text-accent" stroke-width="12" stroke-linecap="round" :stroke-dasharray="dash" />
                        </svg>
                        <span class="absolute inset-0 flex items-center justify-center text-[28px] font-black text-ink">{{ trainDays }}</span>
                    </span>
                    <span class="min-w-0">
                        <span class="block text-[11px] font-extrabold uppercase tracking-[0.1em] text-ink-3">Deine Woche</span>
                        <span class="block whitespace-nowrap text-[18px] font-black tracking-[-0.02em] text-ink">{{ trainDays }} {{ trainDays === 1 ? 'Tag' : 'Tage' }} · {{ hoursClock(overview.total_min) }} h</span>
                        <span class="block text-[13px] font-extrabold text-accent">Gestalten ›</span>
                    </span>
                </Link>
            </div>
        </section>
    </div>
</template>
