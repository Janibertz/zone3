<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * Der Weg zu den Freunden auf Heute (Mockup „Heute“, 09.12.2026): zwei
 * Köpfe, mit der Zahl dessen, was seit dem letzten Blick dazukam.
 * `tone`: `photo` im Aufmacher (hell auf Foto), `plain` im Seitenkopf,
 * `label` am Desktop mit Wort.
 */
defineProps({
    unseen: { type: Number, default: 0 },
    tone:   { type: String, default: 'plain' },
});
</script>

<template>
    <Link :href="route('friends.index')" :aria-label="unseen ? `Freunde, ${unseen} neu` : 'Freunde'"
        class="relative inline-flex h-11 shrink-0 items-center justify-center gap-2 rounded-full transition active:scale-95"
        :class="{
            'w-11 bg-[#0B0B12]/60 text-white backdrop-blur-md': tone === 'photo',
            'w-11 bg-surface text-ink': tone === 'plain',
            'bg-surface px-[18px] text-[15px] font-semibold text-ink': tone === 'label',
        }">
        <svg class="h-[22px] w-[22px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="9" cy="8.5" r="3.25" /><path d="M2.75 19.25a6.25 6.25 0 0 1 12.5 0" />
            <path d="M15.75 5.6a3.25 3.25 0 0 1 0 5.8M17.5 14.2a6.25 6.25 0 0 1 3.75 5.05" />
        </svg>
        <template v-if="tone === 'label'">Freunde</template>
        <span v-if="unseen" class="absolute -right-0.5 -top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-sport-interval px-1 text-[11px] font-black leading-none text-[#0B0B12]">
            {{ unseen > 9 ? '9+' : unseen }}
        </span>
    </Link>
</template>
