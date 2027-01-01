<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useNewNav } from '@/Composables/useNewNav';

/**
 * „Woche | Monat“ im Plan-Tab (Design-Prüfung Dezember 2026, Mockup „Plan
 * Woche und Monat“). Vorher waren Plan und Kalender zwei Tabs, die dieselben
 * Einheiten zeigten. Jetzt ist der Kalender die Monatsansicht des Plans.
 *
 * Zwei Seiten, kein gemeinsamer Zustand: „Woche“ ist die Planseite (ohne
 * Plan der Einstieg), „Monat“ der Kalender. Der Schalter ist deshalb ein
 * Paar Links, keine Auswahl. Die Adressen bleiben (`/plan`, `/calendar`),
 * weil Telegram, Mitteilungen und Lesezeichen dorthin zeigen.
 */
defineProps({
    /** Welche Ansicht gerade offen ist: `week`, `month` oder `races`. */
    active: { type: String, required: true },
    /** Mutiges Design (Vorschau, Telefon): Pille, die aktive Ansicht dunkel. */
    bold:   { type: Boolean, default: false },
});

/**
 * Navigation, Teil 1 (Vorschau, Jan 31.12.2026): die Rennen gehören zum
 * Plan, also „Woche | Monat | Rennen“ statt einer Pille „Rennen“ daneben.
 */
const preview = useNewNav();
const views = computed(() => [
    { key: 'week',  label: 'Woche', routeName: 'plan.home' },
    { key: 'month', label: 'Monat', routeName: 'calendar' },
    ...(preview.value ? [{ key: 'races', label: 'Rennen', routeName: 'events.index' }] : []),
]);
</script>

<template>
    <nav v-if="bold" aria-label="Ansicht des Plans" data-testid="bold-plan-switch" class="flex rounded-full bg-surface p-1">
        <Link v-for="view in views" :key="view.key"
            :href="route(view.routeName)"
            :aria-current="active === view.key ? 'page' : undefined"
            class="flex h-10 flex-1 items-center justify-center rounded-full text-[15px] transition duration-200 ease-out-strong active:scale-[0.98]"
            :class="active === view.key ? 'bg-ink font-black text-canvas' : 'font-extrabold text-ink-3'">
            {{ view.label }}
        </Link>
    </nav>
    <nav v-else aria-label="Ansicht des Plans" class="flex gap-0.5 rounded-[10px] bg-surface-2 p-0.5">
        <Link v-for="view in views" :key="view.key"
            :href="route(view.routeName)"
            :aria-current="active === view.key ? 'page' : undefined"
            class="flex min-h-[36px] flex-1 items-center justify-center rounded-[9px] text-[15px] font-semibold transition duration-200 ease-out-strong active:scale-[0.98]"
            :class="active === view.key
                ? 'bg-surface text-ink shadow-[0_1px_3px_rgb(0_0_0/0.12),0_1px_1px_rgb(0_0_0/0.04)] dark:bg-surface-3'
                : 'text-ink-2 hover:text-ink'">
            {{ view.label }}
        </Link>
    </nav>
</template>
