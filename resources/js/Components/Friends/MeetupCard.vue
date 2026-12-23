<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import UserAvatar from '@/Components/UserAvatar.vue';
import { sessionType } from '@/Composables/useSessionTypes';

/**
 * Ein kommender gemeinsamer Lauf (Freunde, Paket B) als Karte auf Heute und
 * in der Timeline. Kommt aus `Meetups::card()`; ein Tipp öffnet den Treffpunkt.
 */
const props = defineProps({
    card: { type: Object, required: true },
});

const meta = computed(() => sessionType(props.card.type, props.card.sport_type));

const state = computed(() => {
    if (props.card.is_host) return { text: 'Dein Lauf', cls: 'bg-accent-soft text-accent-ink' };
    return {
        invited: { text: 'Antwort offen', cls: 'bg-warn-soft text-warn-ink' },
        yes:     { text: 'Du bist dabei', cls: 'bg-success-soft text-success-ink' },
        maybe:   { text: 'Vielleicht', cls: 'bg-surface-2 text-ink-2' },
    }[props.card.answer] ?? { text: '', cls: '' };
});

const lead = computed(() => (props.card.is_host
    ? (props.card.with ? `Mit ${props.card.with}` : 'Noch keine Zusage')
    : `${props.card.host.first} lädt ein${props.card.with ? ` · mit ${props.card.with}` : ''}`));
</script>

<template>
    <Link :href="card.href" class="block min-w-0 rounded-card bg-surface px-4 py-3.5 transition active:scale-[0.99]">
        <div class="flex items-center gap-3">
            <UserAvatar :user="{ name: card.host.first, initials: card.host.initials, avatar: card.host.avatar }" />
            <div class="min-w-0 flex-1">
                <p class="truncate text-[13px] font-semibold text-ink-3">Zusammen laufen · {{ card.when }}</p>
                <p class="truncate text-[17px] font-semibold text-ink">{{ card.title }}</p>
            </div>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>
        </div>
        <p class="mt-1.5 truncate pl-12 text-[13px] text-ink-3">{{ card.place }} · {{ lead }}</p>
        <p v-if="state.text" class="mt-2.5 pl-12">
            <span class="rounded-full px-2.5 py-1 text-[13px] font-semibold" :class="state.cls">{{ state.text }}</span>
        </p>
    </Link>
</template>
