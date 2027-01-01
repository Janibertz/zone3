<script setup>
// Navigation, Teil 2 (nur in der Vorschau): die Punkte-Seiten sind eine
// Seite „Punkte“ mit Reitern. Jeder Reiter behält seine Adresse, Zurück
// führt von jedem nach „Ich“. Ein Reiterwechsel ersetzt den Verlaufseintrag,
// damit Zurück nicht erst durch die Reiter läuft.
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    active: { type: String, required: true },
    sport: { type: String, default: null },
});

const tabs = computed(() => {
    const params = props.sport ? { sport: props.sport } : {};
    return [
        { key: 'points', label: 'Punkte', href: route('more.points') },
        { key: 'studio', label: 'Studio', href: route('more.avatar', params) },
        { key: 'shop', label: 'Shop', href: route('more.shop') },
        { key: 'room', label: 'Raum', href: route('more.room', params) },
        { key: 'place', label: 'Platz', href: route('more.place', params) },
    ];
});
</script>

<template>
    <div class="flex flex-col gap-2" data-points-tabs>
        <Link :href="route('more')" data-back-link
            class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-[#FF7A1A] transition active:opacity-60">
            <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
            Ich
        </Link>
        <div class="px-1">
            <div class="text-[13px] font-extrabold text-[#A8A8B8]">ICH</div>
            <h1 class="text-[34px] font-black leading-[1.05] tracking-[-.035em]">Punkte</h1>
        </div>
        <nav class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none]" aria-label="Punkte">
            <Link v-for="t in tabs" :key="t.key" :href="t.href" replace preserve-scroll
                :data-points-tab="t.key" :aria-current="t.key === active ? 'page' : undefined"
                class="shrink-0 rounded-full px-3.5 py-2 text-[15px] font-extrabold transition active:scale-95"
                :class="t.key === active ? 'bg-[#FF7A1A] text-[#0B0B12]' : 'bg-[#1C1C26] text-[#A8A8B8]'">
                {{ t.label }}
            </Link>
        </nav>
    </div>
</template>
