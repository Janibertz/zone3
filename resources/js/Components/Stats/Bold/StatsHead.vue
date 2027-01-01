<script setup>
/**
 * Mutiges Design, Paket 6: der Kopf der Statistik am Telefon.
 * Zurück, „Statistik“ groß, rechts der Rückblick, darunter die Reiter als Pille.
 */
import { Link } from '@inertiajs/vue3';
import ActivitiesViewSwitch from '@/Components/Activities/ActivitiesViewSwitch.vue';
import BackLink from '@/Components/UI/BackLink.vue';

/*
 * Navigation, Teil 1 (Vorschau): `mode` „tab“ = Statistik als Ansicht des
 * Tabs Aktivitäten (Titel „Aktivitäten“, „Liste | Statistik“, kein Zurück);
 * „erholung“ = die Werte der Uhr, geöffnet über „Körper“ auf Heute
 * („‹ Heute“, Titel „Erholung“, keine Reiter). Ohne `mode` der alte Kopf.
 */
defineProps({
    tab:  { type: String, required: true },
    tabs: { type: Array, default: () => [] },
    mode: { type: String, default: null },
});
defineEmits(['open']);
</script>

<template>
    <div v-if="mode === 'erholung'" data-testid="bold-stats-head" data-recovery-head class="flex flex-col gap-1">
        <BackLink :href="route('dashboard')" label="Heute" />
        <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink">Erholung</h1>
    </div>
    <div v-else-if="mode === 'tab'" data-testid="bold-stats-head" class="flex flex-col gap-4">
        <div class="flex items-end justify-between gap-3">
            <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink">Aktivitäten</h1>
            <Link :href="route('wrapped.index')"
                class="flex h-11 shrink-0 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97]">
                Rückblick
            </Link>
        </div>
        <ActivitiesViewSwitch active="stats" class="lg:max-w-[320px]" />
        <div v-if="tabs.length > 1" class="flex rounded-full bg-surface-2 p-1" role="tablist" aria-label="Bereiche der Statistik">
            <button v-for="t in tabs" :key="t.value" type="button" role="tab" :aria-selected="tab === t.value"
                class="flex h-9 flex-1 items-center justify-center rounded-full text-[14px] transition duration-200 ease-out-strong active:scale-[0.98]"
                :class="tab === t.value ? 'bg-surface font-black text-ink shadow-[0_1px_3px_rgb(0_0_0/0.12)]' : 'font-extrabold text-ink-3'"
                @click="$emit('open', t.value)">{{ t.label }}</button>
        </div>
    </div>
    <div v-else data-testid="bold-stats-head" class="flex flex-col gap-4">
        <Link :href="route('more')" aria-label="Zurück" class="-mb-3.5 -ml-2.5 flex h-11 w-11 items-center justify-center text-ink transition-transform active:scale-90">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
        </Link>
        <div class="flex items-end justify-between gap-3">
            <h1 class="text-[38px] font-black leading-none tracking-[-0.045em] text-ink">Statistik</h1>
            <Link :href="route('wrapped.index')"
                class="flex h-11 shrink-0 items-center rounded-full bg-surface px-4 text-[14px] font-extrabold text-ink transition-transform duration-150 ease-out-strong active:scale-[0.97]">
                Rückblick
            </Link>
        </div>
        <div v-if="tabs.length > 1" class="flex rounded-full bg-surface p-1" role="tablist" aria-label="Bereiche der Statistik">
            <button v-for="t in tabs" :key="t.value" type="button" role="tab" :aria-selected="tab === t.value"
                class="flex h-10 flex-1 items-center justify-center rounded-full text-[15px] transition duration-200 ease-out-strong active:scale-[0.98]"
                :class="tab === t.value ? 'bg-ink font-black text-canvas' : 'font-extrabold text-ink-3'"
                @click="$emit('open', t.value)">{{ t.label }}</button>
        </div>
    </div>
</template>
