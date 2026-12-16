<script setup>
import { Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/UI/PageHeader.vue';

/**
 * Der Kopf der Freunde-Seite (Mockup „Timeline“): Titel, rechts die
 * Sichtbarkeit, darunter „Timeline | Freunde · 7 | Crew | Bestenliste“. Die vier
 * Ansichten sind Links (`?tab=`), kein gemeinsamer Zustand: jede lädt nur,
 * was sie zeigt.
 */
defineProps({
    active: { type: String, required: true },
    count:  { type: Number, default: 0 },
    /** Ungelesene Crew-Nachrichten (16.12.2026, Jan): rote Zahl am Reiter „Crew“. */
    crewUnread: { type: Number, default: 0 },
});

const tabs = [
    { key: 'timeline',    label: 'Timeline' },
    { key: 'freunde',     label: 'Freunde' },
    { key: 'crew',        label: 'Crew' },
    { key: 'bestenliste', label: 'Bestenliste' },
];
</script>

<template>
    <PageHeader width="max-w-2xl" title="Freunde" :back="route('dashboard')">
        <template #action>
            <Link :href="route('friends.settings')" class="rounded-field px-1 py-1 text-[17px] text-accent transition active:scale-[0.97]">
                Sichtbarkeit
            </Link>
        </template>
    </PageHeader>

    <div class="mx-auto max-w-2xl px-4 pb-1 pt-1 lg:px-8">
        <nav aria-label="Ansicht" class="flex gap-0.5 rounded-[10px] bg-surface-2 p-0.5">
            <Link v-for="t in tabs" :key="t.key"
                :href="route('friends.index', t.key === 'timeline' ? {} : { tab: t.key })"
                :aria-current="active === t.key ? 'page' : undefined"
                :aria-label="t.key === 'crew' && crewUnread ? `Crew, ${crewUnread} neu` : undefined"
                class="flex min-h-[36px] flex-1 items-center justify-center whitespace-nowrap rounded-[9px] px-1.5 text-[14px] font-semibold sm:px-2 sm:text-[15px] transition duration-200 ease-out-strong active:scale-[0.98]"
                :class="active === t.key
                    ? 'bg-surface text-ink shadow-[0_1px_3px_rgb(0_0_0/0.12),0_1px_1px_rgb(0_0_0/0.04)] dark:bg-surface-3'
                    : 'text-ink-2 hover:text-ink'">
                {{ t.label }}<template v-if="t.key === 'freunde' && count"> · {{ count }}</template>
                <span v-if="t.key === 'crew' && crewUnread" data-crew-unread
                    class="ml-1 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-danger px-1 text-[11px] font-bold leading-none text-white">
                    {{ crewUnread > 9 ? '9+' : crewUnread }}
                </span>
            </Link>
        </nav>
    </div>
</template>
