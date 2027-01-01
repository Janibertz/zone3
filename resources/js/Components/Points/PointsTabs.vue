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
    <!-- Die Punkte-Seiten sind immer Nacht, auch wenn das Gerät hell ist:
         `dark` am Rahmen lässt die Tokens hier ihre dunklen Werte nehmen. -->
    <div class="dark flex flex-col gap-2" data-points-tabs>
        <Link :href="route('more')" data-back-link
            class="-ml-1 flex h-11 w-fit items-center gap-1 pr-3 text-[17px] font-semibold text-accent transition active:opacity-60">
            <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
            Ich
        </Link>
        <div class="px-1">
            <div class="text-[13px] font-extrabold text-ink-2">ICH</div>
            <h1 class="text-[34px] font-black leading-[1.05] tracking-[-.035em] text-ink">Punkte</h1>
        </div>
        <!-- Alle fünf Reiter gleich breit und immer ganz zu sehen (auch bei 320 px), nichts scrollt versteckt. -->
        <nav class="grid grid-cols-5 gap-1.5 pb-1 max-[359px]:gap-1" aria-label="Punkte">
            <Link v-for="t in tabs" :key="t.key" :href="t.href" replace preserve-scroll
                :data-points-tab="t.key" :aria-current="t.key === active ? 'page' : undefined"
                class="flex h-9 min-w-0 items-center justify-center rounded-full px-1 text-[14px] font-extrabold max-[359px]:px-0 max-[359px]:text-[13px] max-[359px]:tracking-[-0.01em] transition active:scale-95"
                :class="t.key === active ? 'bg-accent text-on-accent' : 'bg-surface text-ink-2'">
                <span class="whitespace-nowrap" data-points-tab-label>{{ t.label }}</span>
            </Link>
        </nav>
    </div>
</template>
