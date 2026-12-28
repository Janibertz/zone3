<script setup>
import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Hinweis auf eine Wartung (Mockup „Zone3 Wartung und Offline“, Board A und
 * Desktop): am Telefon ein schräger gelber Sticker unter dem Aufmacher, ab
 * `lg` ein Band über der Seite (`band`). Weggetippt bleibt weg, bis eine
 * neue Wartung angekündigt wird (`maintenance.id`). Während der Wartung
 * sehen ihn nur Admins (alle anderen sehen den Wartungsbildschirm).
 */
const props = defineProps({ band: { type: Boolean, default: false } });

const page = usePage();
const m = computed(() => page.props.maintenance);
const KEY = 'zone3-maintenance-dismissed';
const dismissed = ref(typeof localStorage !== 'undefined' ? localStorage.getItem(KEY) : null);

const show = computed(() => m.value && (m.value.phase === 'now' || dismissed.value !== m.value.id));
const title = computed(() => (m.value?.phase === 'now' ? 'Wartung läuft' : `Wartung ${m.value?.line?.split(',')[0] ?? ''}`.trim()));
const time = computed(() => {
    const s = m.value?.line ?? '';
    return m.value?.phase === 'now' ? s : s.split(', ').slice(1).join(', ').replace(' bis ', ' – ');
});
const body = computed(() => (m.value?.phase === 'now'
    ? 'Nur Admins sehen die App, alle anderen den Wartungsbildschirm.'
    : 'Zone3 ist kurz nicht erreichbar. Was du dann einträgst, bleibt auf dem Handy und kommt danach von selbst an.'));

function dismiss() {
    dismissed.value = m.value.id;
    try { localStorage.setItem(KEY, m.value.id); } catch { /* privat */ }
}
</script>

<template>
    <div v-if="show && band" class="flex items-center gap-4 bg-[#FFC21A] px-7 py-3 text-[#0B0B12]" data-maintenance-banner>
        <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z" /></svg>
        <p class="min-w-0 flex-1 text-[15px] font-semibold">
            <b class="font-black">{{ title }}, {{ time }}.</b> {{ body }}<template v-if="m.text"> {{ m.text }}</template>
        </p>
        <button v-if="m.phase !== 'now'" type="button" aria-label="Hinweis schließen" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#0B0B12]/10 text-lg font-black" @click="dismiss">×</button>
    </div>

    <div v-else-if="show" class="mx-4 -rotate-[1.5deg] rounded-[22px] bg-[#FFC21A] px-4 pb-3.5 pt-4 text-[#0B0B12]" data-maintenance-banner>
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 text-[12px] font-black uppercase tracking-[0.06em]">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z" /></svg>
                {{ title }}
            </div>
            <button v-if="m.phase !== 'now'" type="button" aria-label="Hinweis schließen" class="-my-1.5 -mr-1.5 flex h-11 w-11 items-center justify-center" @click="dismiss">
                <span class="flex h-8 w-8 items-center justify-center rounded-full bg-[#0B0B12]/10 text-base font-black">×</span>
            </button>
        </div>
        <div class="mt-1 text-[26px] font-black tracking-[-0.03em] tabular-nums">{{ time }}</div>
        <p class="mt-1 text-[14px] font-medium leading-snug">{{ body }}</p>
        <p v-if="m.text" class="mt-1.5 text-[14px] leading-snug">{{ m.text }}</p>
    </div>
</template>
