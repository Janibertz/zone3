<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import { Link } from '@inertiajs/vue3';

/**
 * Kopf der Freunde-Seite im mutigen Design (Board „Freunde · Timeline“):
 * Zurück, großer Titel, „Einladen“ als Pille, darunter die vier Reiter als
 * Pillenleiste. Die rote Zahl am Reiter „Crew“ ist dieselbe wie im alten Kopf.
 */
defineProps({
    active:     { type: String, required: true },
    count:      { type: Number, default: 0 },
    crewUnread: { type: Number, default: 0 },
});

const TABS = [
    { key: 'timeline',    label: 'Timeline' },
    { key: 'freunde',     label: 'Freunde' },
    { key: 'bestenliste', label: 'Besten' },
    { key: 'crew',        label: 'Crew' },
];
</script>

<template>
    <header class="px-4 pt-2" data-testid="bold-friends-head">
        <BackLink :href="route('dashboard')" label="Heute" tone="accent" class="-mb-2">
            <Link :href="route('dashboard')" class="-mb-3.5 -ml-2.5 flex h-11 w-11 items-center justify-center text-ink active:opacity-60" aria-label="Zurück zu Heute">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 5l-7 7 7 7" /></svg>
            </Link>
        </BackLink>
        <div class="mt-3 flex items-end justify-between gap-3">
            <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink">Freunde</h1>
            <Link :href="route('friends.index', { tab: 'freunde' })"
                class="flex h-11 shrink-0 items-center rounded-full bg-accent px-4 text-[14px] font-extrabold text-on-accent transition active:scale-[0.97]">
                Einladen
            </Link>
        </div>

        <nav class="mt-4 flex rounded-full bg-surface p-1" aria-label="Freunde">
            <Link v-for="t in TABS" :key="t.key"
                :href="route('friends.index', t.key === 'timeline' ? {} : { tab: t.key })"
                class="flex h-10 min-w-0 flex-1 items-center justify-center gap-1.5 rounded-full text-[13px] font-extrabold transition max-[359px]:text-[12px]"
                :class="active === t.key ? 'bg-ink text-canvas' : 'text-ink-2'"
                :aria-current="active === t.key ? 'page' : undefined">
                <span class="truncate">{{ t.label }}</span>
                <span v-if="t.key === 'crew' && crewUnread" data-crew-unread
                    class="flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-danger px-1 text-[11px] font-black leading-none text-white">{{ crewUnread }}</span>
            </Link>
        </nav>
    </header>
</template>
