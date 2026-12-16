<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import CrewBar from '@/Components/Friends/CrewBar.vue';
import { crewLine, memberCount } from '@/Composables/useFriends';

/**
 * Eine eigene Crew als Karte (Mockup „Reiter Crew“ und „Heute“): Name,
 * Plantreue der Woche gegen das Ziel, was noch offen ist. `compact` ist die
 * Zeile auf Heute. Die Zahlen kommen aus `Crews::cards()`.
 */
const props = defineProps({
    card:    { type: Object, required: true },
    compact: { type: Boolean, default: false },
});

const sub = computed(() => `${memberCount(props.card.members)}${props.card.founder ? ' · du hast sie gegründet' : ''}`);

const facts = computed(() => {
    const c = props.card;
    if (c.pct === null) return crewLine(c);
    const parts = [`Ziel ${c.target} %`, `${c.done} von ${c.total} Einheiten`];
    if (c.open) parts.push(`noch ${c.open} offen`);
    return parts.join(' · ');
});

const unread = computed(() => props.card.chat?.unread || 0);

const today = computed(() => {
    const c = props.card;
    if (c.reached) return null;
    const open = c.open === 1 ? 'Noch eine Einheit offen.' : `Noch ${c.open} Einheiten offen.`;
    if (!c.open) return crewLine(c);
    return c.mine_today ? `${open} Deine heute zählt mit.` : open;
});
</script>

<template>
    <Link :href="route('friends.crews.show', unread ? { crew: card.id, tab: 'chat' } : card.id)" class="block rounded-card bg-surface px-4 py-3.5 transition active:scale-[0.99]">
        <div class="flex items-start gap-3">
            <div class="min-w-0 flex-1">
                <p v-if="compact" class="text-[13px] font-semibold text-ink-3">Crew</p>
                <p class="flex items-center gap-2 text-[17px] font-semibold text-ink">
                    <span class="truncate">{{ card.name }}</span>
                    <!-- Liste unter „Crew“: rote Zahl wie am Freunde-Knopf (Jan, 16.12.2026). -->
                    <span v-if="!compact && unread" data-crew-card-unread :aria-label="`${unread} neu im Chat`"
                        class="flex h-[20px] min-w-[20px] shrink-0 items-center justify-center rounded-full bg-danger px-1.5 text-[12px] font-bold leading-none text-white">
                        {{ unread > 9 ? '9+' : unread }}
                    </span>
                </p>
                <p v-if="!compact" class="truncate text-[13px] text-ink-3">{{ sub }}</p>
            </div>
            <span v-if="card.reached" class="shrink-0 rounded-full bg-success-soft px-2.5 py-1 text-[13px] font-semibold text-success-ink">Ziel geschafft</span>
            <p v-else-if="card.pct !== null" class="shrink-0 font-rounded font-bold text-ink" :class="compact ? 'text-[17px]' : 'text-[28px] leading-8'">
                {{ card.pct }}&nbsp;<span :class="compact ? '' : 'text-[15px] font-semibold text-ink-3'">%</span><template v-if="compact"><span class="ml-1.5 font-sans text-[15px] font-normal text-ink-3">von {{ card.target }}&nbsp;%</span></template>
            </p>
        </div>

        <CrewBar v-if="card.pct !== null" class="mt-3" :pct="card.pct" :target="card.target" :reached="card.reached" />

        <!-- Heute: die neueste Nachricht aus dem Chat geht vor dem Stand der Woche. -->
        <p v-if="compact && card.chat?.last && card.chat.unread" class="mt-2.5 flex items-center gap-2 text-[13px] text-ink-2">
            <span class="h-2 w-2 shrink-0 rounded-full bg-accent" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate"><span class="font-semibold text-ink">{{ card.chat.last.author.first }}:</span> {{ card.chat.last.text }}</span>
            <span class="shrink-0 font-semibold text-accent">{{ card.chat.unread }} neu</span>
        </p>
        <p v-else-if="compact && today" class="mt-2.5 text-[13px] text-ink-3">{{ today }}</p>
        <template v-else-if="!compact">
            <p class="text-[13px] text-ink-3" :class="card.pct !== null ? 'mt-2.5' : 'mt-1.5'">{{ facts }}</p>
            <!-- Mit Ungelesenem die letzte Nachricht, ein Tipp öffnet den Chat. -->
            <p v-if="unread && card.chat.last" class="mt-2 truncate text-[15px] text-ink-2">
                <span class="font-semibold text-ink">{{ card.chat.last.author.first }}:</span> {{ card.chat.last.text }}
            </p>
        </template>
    </Link>
</template>
