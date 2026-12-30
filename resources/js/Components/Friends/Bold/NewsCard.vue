<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * „Neu für dich“ als orange Karte (Board „Freunde · Timeline“). Dieselben
 * Zeilen wie `NewsList`: ein Kommentar öffnet die Einheit auf der Seite,
 * alles andere führt per Link dorthin.
 */
defineProps({
    items: { type: Array, required: true },
});

const emit = defineEmits(['open']);

function sessionId(item) {
    return Number(new URL(item.href, window.location.origin).searchParams.get('einheit'));
}
</script>

<template>
    <section aria-label="Neu für dich" data-friends-news class="rounded-[24px] bg-accent px-4 py-3.5 text-on-accent">
        <h2 class="text-[11px] font-black uppercase tracking-[0.08em] opacity-70">Neu für dich</h2>
        <ul class="mt-1">
            <li v-for="(item, i) in items" :key="`${item.kind}-${i}`">
                <component :is="item.kind === 'comment' ? 'button' : Link"
                    v-bind="item.kind === 'comment' ? { type: 'button' } : { href: item.href }"
                    class="flex min-h-[44px] w-full items-center gap-3 py-1.5 text-left transition active:opacity-70"
                    @click="item.kind === 'comment' && emit('open', sessionId(item))">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[16px] font-black leading-snug">{{ item.line }}</span>
                        <span v-if="item.quote" class="line-clamp-2 text-[13px] font-bold leading-snug opacity-70 [overflow-wrap:anywhere]">{{ item.quote }}</span>
                    </span>
                    <span class="flex h-6 min-w-[24px] shrink-0 items-center justify-center rounded-full bg-[#0B0B12] px-1.5 text-[12px] font-black leading-none text-white">{{ item.count }}</span>
                </component>
            </li>
        </ul>
    </section>
</template>
