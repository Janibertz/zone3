<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * „Liste | Statistik“ im Tab Aktivitäten (Navigation, Teil 1, nur mit
 * Vorschau, Jan 31.12.2026). Vorher lag die Statistik unter „Ich“, und wer
 * sie über „Heute“ öffnete, fand sich dort wieder. Jetzt gehört sie zu den
 * Aktivitäten, wie „Woche | Monat | Rennen“ zum Plan. Zwei Links, kein
 * gemeinsamer Zustand; die Adressen bleiben (`/activities`, `/statistics`).
 */
defineProps({
    /** `list` oder `stats`. */
    active: { type: String, required: true },
});

const views = [
    { key: 'list',  label: 'Liste',     routeName: 'activities.index' },
    { key: 'stats', label: 'Statistik', routeName: 'statistics.index' },
];
</script>

<template>
    <nav aria-label="Ansicht der Aktivitäten" data-testid="activities-switch" class="flex rounded-full bg-surface p-1">
        <Link v-for="view in views" :key="view.key"
            :href="route(view.routeName)"
            :aria-current="active === view.key ? 'page' : undefined"
            class="flex h-10 flex-1 items-center justify-center rounded-full text-[15px] transition duration-200 ease-out-strong active:scale-[0.98]"
            :class="active === view.key ? 'bg-ink font-black text-canvas' : 'font-extrabold text-ink-3'">
            {{ view.label }}
        </Link>
    </nav>
</template>
