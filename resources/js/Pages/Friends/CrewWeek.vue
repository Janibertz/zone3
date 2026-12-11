<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { weekRange } from '@/Composables/useFriends';

/**
 * Die abgeschlossene Woche einer Crew als Vollbild (Paket C, Mockup
 * „Sonntagabend“). Die Nachricht vom Sonntag führt hierher, die Zeilen unter
 * „Letzte Wochen“ auch. Geschafft wird gefeiert, verfehlt steht sachlich da.
 */
const props = defineProps({
    crew: { type: Object, required: true },
    week: { type: Object, required: true },
    next: { type: Object, default: null },
});

function list(names) {
    if (names.length < 2) return names.join('');
    return `${names.slice(0, -1).join(', ')} und ${names[names.length - 1]}`;
}

const complete = computed(() => {
    const n = props.week.complete ?? [];
    if (!n.length) return null;
    return n.length === 1 ? `${n[0]} hat alles geschafft.` : `${list(n)} haben alles geschafft.`;
});

const nextLine = computed(() => {
    const n = props.next;
    if (!n) return null;
    const head = n.started ? 'Diese Woche' : 'Nächste Woche';
    const goal = n.set ? `${head}: euer Ziel ist ${n.target} %` : `${head}: Zone3 schlägt ${n.target === props.week.target ? 'wieder ' : ''}${n.target} % vor`;
    const plan = n.total === 0 ? 'Bisher steht bei euch nichts im Plan.' : (n.total === 1 ? 'Eine Einheit steht bei euch im Plan.' : `${n.total} Einheiten stehen bei euch im Plan.`);
    return { goal, plan };
});
</script>

<template>
    <Head :title="`${crew.name} · Woche`" />

    <AuthenticatedLayout>
        <div class="flex min-h-screen flex-col" :class="week.reached ? 'bg-ink text-canvas' : 'bg-canvas text-ink'">
            <div class="mx-auto flex w-full max-w-md flex-1 flex-col px-6 pb-10">
                <div class="flex items-center justify-between pt-4">
                    <Link :href="route('friends.crews.show', crew.id)" class="text-[17px] transition-opacity active:opacity-60" :class="week.reached ? 'text-canvas/70' : 'text-accent'">Schließen</Link>
                </div>

                <div class="flex flex-1 flex-col justify-center py-10">
                    <p class="text-[15px] font-semibold" :class="week.reached ? 'text-canvas/60' : 'text-ink-3'">{{ crew.name }} · {{ weekRange(week.from, week.until) }}</p>
                    <p class="mt-3 font-rounded text-[88px] font-extrabold leading-[88px] tracking-[-0.04em]">{{ week.pct }}&nbsp;%</p>
                    <h1 class="mt-4 text-[28px] font-extrabold leading-[34px] tracking-[-0.02em]">
                        {{ week.reached ? 'Ziel geschafft. Zusammen.' : 'Diesmal nicht ganz.' }}
                    </h1>
                    <p class="mt-3 text-[17px] leading-[24px]" :class="week.reached ? 'text-canvas/80' : 'text-ink-2'">
                        {{ week.done }} von {{ week.total }} Einheiten erledigt, euer Ziel war {{ week.target }}&nbsp;%.
                        <template v-if="complete"> {{ complete }}</template>
                    </p>

                    <div v-if="nextLine" class="mt-8 rounded-card px-4 py-3.5" :class="week.reached ? 'bg-canvas/10' : 'bg-surface'">
                        <p class="text-[17px] font-semibold">{{ nextLine.goal }}</p>
                        <p class="text-[15px]" :class="week.reached ? 'text-canvas/70' : 'text-ink-3'">{{ nextLine.plan }}</p>
                    </div>
                </div>

                <AppButton block size="lg" :href="route('friends.crews.show', crew.id)">Zur Crew</AppButton>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
