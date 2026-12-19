<script setup>
import { Link } from '@inertiajs/vue3';
import UserAvatar from '@/Components/UserAvatar.vue';

/**
 * „Neu für dich“ oben auf Freunde (Jan, 19.12.2026): genau das, was die rote
 * Zahl am Freunde-Knopf zählt, Zeile für Zeile, jede mit ihrer eigenen Zahl.
 * Kommt fertig aus `FriendFeed::news()`. Ein Kommentar öffnet die Einheit hier
 * auf der Seite (`open`), alles andere führt per Link dorthin.
 */
defineProps({
    items: { type: Array, required: true },
});
const emit = defineEmits(['open']);

const total = (items) => items.reduce((n, i) => n + i.count, 0);

function sessionId(item) {
    return Number(new URL(item.href, window.location.origin).searchParams.get('einheit'));
}
</script>

<template>
    <section aria-label="Neu für dich" data-friends-news>
        <div class="mx-1 mb-2 flex items-baseline justify-between">
            <h2 class="text-[13px] font-semibold text-ink-3">Neu für dich</h2>
            <span class="text-[13px] text-ink-3">{{ total(items) }} am Freunde-Knopf</span>
        </div>
        <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
            <li v-for="(item, i) in items" :key="`${item.kind}-${i}`">
                <component :is="item.kind === 'comment' ? 'button' : Link"
                    v-bind="item.kind === 'comment' ? { type: 'button' } : { href: item.href }"
                    class="flex min-h-[60px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2"
                    @click="item.kind === 'comment' && emit('open', sessionId(item))">
                    <UserAvatar v-if="item.person" :user="item.person" />
                    <span v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-accent-soft text-accent" aria-hidden="true">
                        <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20.25 12c0 4.14-3.69 7.5-8.25 7.5a9 9 0 0 1-3.6-.74L3.75 20.25l1.4-3.73A7.07 7.07 0 0 1 3.75 12c0-4.14 3.69-7.5 8.25-7.5s8.25 3.36 8.25 7.5Z" />
                        </svg>
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[15px] font-semibold leading-snug text-ink">{{ item.line }}</span>
                        <span v-if="item.quote" class="block truncate text-[13px] text-ink-3">{{ item.quote }}</span>
                    </span>
                    <span class="flex h-[20px] min-w-[20px] shrink-0 items-center justify-center rounded-full bg-danger px-1.5 text-[12px] font-bold leading-none text-white">{{ item.count }}</span>
                </component>
            </li>
        </ul>
    </section>
</template>
