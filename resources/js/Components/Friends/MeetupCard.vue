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
    // Mutiges Design: Texte brechen um, statt abgeschnitten zu werden; unter
    // 360 px steht die Art des Laufs unten neben dem Stand, damit Zeit und
    // Titel die ganze Zeile haben.
    wrap: { type: Boolean, default: false },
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
                <template v-if="wrap">
                    <p class="text-[13px] font-semibold leading-snug text-ink-3">Zusammen laufen · <span class="whitespace-nowrap">{{ card.when }}</span></p>
                    <p class="text-[17px] font-semibold leading-snug text-ink hyphens-auto [overflow-wrap:anywhere]" lang="de">{{ card.title }}</p>
                </template>
                <template v-else>
                    <p class="truncate text-[13px] font-semibold text-ink-3">Zusammen laufen · {{ card.when }}</p>
                    <p class="truncate text-[17px] font-semibold text-ink">{{ card.title }}</p>
                </template>
            </div>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="[meta.pill, wrap ? 'max-[359px]:hidden' : '']">{{ meta.label }}</span>
        </div>
        <p v-if="wrap" class="mt-1.5 pl-12 text-[13px] leading-snug text-ink-3 hyphens-auto [overflow-wrap:anywhere]" lang="de">{{ card.place }} · {{ lead }}</p>
        <p v-else class="mt-1.5 truncate pl-12 text-[13px] text-ink-3">{{ card.place }} · {{ lead }}</p>
        <p v-if="state.text || wrap" class="mt-2.5 pl-12" :class="[wrap ? 'flex flex-wrap items-center gap-1.5' : '', wrap && !state.text ? 'min-[360px]:hidden' : '']">
            <span v-if="state.text" class="whitespace-nowrap rounded-full px-2.5 py-1 text-[13px] font-semibold" :class="state.cls">{{ state.text }}</span>
            <span v-if="wrap" class="whitespace-nowrap rounded-full px-2 py-0.5 text-[12px] font-semibold min-[360px]:hidden" :class="meta.pill">{{ meta.label }}</span>
        </p>
    </Link>
</template>
