<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * Eine Gruppe von Zeilen auf „Ich“, „Einstellungen“ und „Hilfe“ (Mockup
 * „Ich“, Dezember 2026): Name links, grau der Stand rechts, Pfeil. Ohne die
 * farbigen Symbole der alten „Mehr“-Liste — bei wenigen Zeilen je Seite
 * sucht niemand mehr.
 */
defineProps({
    title: { type: String, default: null },
    /** Mutiges Design am Desktop: der Titel steht als Versalzeile in der Karte. */
    inset: { type: Boolean, default: false },
    /**
     * `name`, `href`, dazu wahlweise `value` (Stand rechts), `foot` (zweite
     * Zeile), `external` (echtes `<a>`: Blade-Seiten und fremde Adressen),
     * `newTab`.
     */
    rows:  { type: Array, required: true },
});
</script>

<template>
    <section :class="inset ? 'h-full' : ''">
        <h2 v-if="title && !inset" class="mx-4 mb-1.5 text-[13px] text-ink-3">{{ title }}</h2>
        <nav class="divide-y divide-line overflow-hidden bg-surface" :class="inset ? 'h-full rounded-[30px] px-2 pb-2' : 'rounded-card'" :aria-label="title ?? undefined">
            <h2 v-if="title && inset" class="px-4 pb-3 pt-5 text-[11px] font-extrabold uppercase tracking-[0.1em] text-ink-3">{{ title }}</h2>
            <component :is="r.external ? 'a' : Link" v-for="r in rows" :key="r.name" :href="r.href"
                :target="r.newTab ? '_blank' : undefined" :rel="r.newTab ? 'noopener noreferrer' : undefined"
                class="flex min-h-[48px] items-center gap-2.5 px-4 py-2.5 transition-colors active:bg-surface-2">
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-[17px] text-ink" :class="inset ? 'font-extrabold' : ''">{{ r.name }}</span>
                    <span v-if="r.foot" class="block truncate text-[13px] text-ink-3">{{ r.foot }}</span>
                </span>
                <span v-if="r.value" class="shrink-0 text-[15px] text-ink-3">{{ r.value }}</span>
                <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
            </component>
        </nav>
    </section>
</template>
