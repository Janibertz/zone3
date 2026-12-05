<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    coach:       Object,
    voice:       { type: Object, default: () => ({ lines: [] }) },
    aiStats:     Object,
    recentUsers: Array,
});

const coachColors = {
    orange: { bg: 'bg-warn',  light: 'bg-warn-soft',  border: 'border-warn/25',  badge: 'bg-warn-soft text-warn-ink' },
    blue:   { bg: 'bg-info',    light: 'bg-info-soft',      border: 'border-info/25',      badge: 'bg-info-soft text-info-ink'         },
    green:  { bg: 'bg-success',   light: 'bg-success-soft',    border: 'border-success/25',    badge: 'bg-success-soft text-success-ink'     },
    purple: { bg: 'bg-accent',  light: 'bg-accent-soft',  border: 'border-accent/25',  badge: 'bg-accent-soft text-accent-ink'  },
};

const specialtyLabels = { motivator: 'Motivator', strategist: 'Strategin', companion: 'Begleiter', ultra: 'Ultra' };

const colors = computed(() => coachColors[props.coach.avatar_color] ?? {
    bg: 'bg-ink-3', light: 'bg-surface-2', border: 'border-line', badge: 'bg-surface-2 text-ink-2',
});

function formatCost(eur) {
    const val = parseFloat(eur);
    if (!val) return '0,00 ct';
    if (val < 0.001) return (val * 100).toFixed(4) + ' ct';
    return val.toFixed(4) + ' €';
}

function formatTokens(n) {
    if (!n) return '0';
    if (n >= 1_000_000) return (n / 1_000_000).toFixed(1) + 'M';
    if (n >= 1000) return (n / 1000).toFixed(1) + 'k';
    return String(n);
}

function formatDate(d) {
    if (!d) return '—';
    return new Date(d).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
}

</script>

<template>
    <Head :title="`Admin – Coach ${coach.name}`" />

    <AdminLayout>
        <template #header>
            <PageHeader :title="coach.name" :back="route('admin.coaches.index')" />
        </template>

        <div class="px-4 py-4 lg:px-8 lg:py-6 space-y-6">

            <!-- Coach header -->
            <div class="rounded-card overflow-hidden border" :class="colors.border">
                <div class="flex items-center gap-5 p-6" :class="colors.light">
                    <div class="h-16 w-16 rounded-card flex items-center justify-center text-xl font-bold text-white shadow-card shrink-0"
                        :class="colors.bg"
                    >
                        {{ coach.avatar_initials }}
                    </div>
                    <div>
                        <div class="flex items-center gap-2">
                            <h1 class="text-xl font-bold text-ink">{{ coach.name }}</h1>
                            <span class="text-xs px-2 py-0.5 rounded-full font-medium" :class="colors.badge">
                                {{ specialtyLabels[coach.specialty] ?? coach.specialty }}
                            </span>
                        </div>
                        <p class="text-sm text-ink-3 mt-0.5 italic">{{ coach.tagline }}</p>
                    </div>
                </div>

                <!-- Stats -->
                <div class="grid grid-cols-3 divide-x divide-line border-t" :class="colors.border">
                    <div v-for="stat in [
                        { label: 'Athleten',      value: coach.users_count },
                        { label: 'AI Calls',      value: aiStats.total_calls },
                        { label: 'Kosten gesamt', value: formatCost(aiStats.total_cost) },
                    ]" :key="stat.label" class="p-4 text-center">
                        <p class="text-xs text-ink-3">{{ stat.label }}</p>
                        <p class="text-xl font-bold text-ink mt-0.5">{{ stat.value }}</p>
                    </div>
                </div>
            </div>

            <!-- Texte: nur lesen, gepflegt im Code -->
            <div class="bg-surface rounded-card p-6 space-y-5 shadow-card">
                <div>
                    <h2 class="text-sm font-semibold text-ink-2">Wie {{ coach.name }} spricht</h2>
                    <p class="mt-1 text-xs leading-relaxed text-ink-3">
                        Diese Texte stehen im Code (<code>app/Services/Coach/CoachVoice.php</code>) und werden bei jedem
                        Deploy übernommen. Hier lassen sie sich nur lesen. Der Plan ist bei jedem Coach derselbe, der Coach
                        bestimmt Ton und Schwerpunkt.
                    </p>
                </div>

                <div>
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Beschreibung bei der Coach-Wahl</p>
                    <p class="text-sm leading-relaxed text-ink">{{ coach.description }}</p>
                </div>

                <div v-if="voice.personality">
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Persönlichkeit</p>
                    <p class="text-sm leading-relaxed text-ink whitespace-pre-line">{{ voice.personality }}</p>
                </div>
                <div v-else>
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Persönlichkeit</p>
                    <p class="text-sm leading-relaxed text-ink whitespace-pre-line">{{ coach.personality_prompt }}</p>
                </div>

                <div v-if="voice.stance">
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Eigene Haltung</p>
                    <p class="text-sm leading-relaxed text-ink">{{ voice.stance }}</p>
                </div>

                <div>
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Gilt für jeden Coach</p>
                    <p class="text-sm leading-relaxed text-ink-2">{{ voice.base }}</p>
                </div>

                <div v-if="voice.lines?.length">
                    <p class="text-xs font-medium text-ink-3 mb-1.5">Feste Sätze (ohne Modell)</p>
                    <dl class="divide-y divide-line">
                        <div v-for="line in voice.lines" :key="line.label" class="py-2.5">
                            <dt class="text-xs text-ink-3">{{ line.label }}</dt>
                            <dd class="mt-0.5 text-sm leading-relaxed text-ink">{{ line.text }}</dd>
                        </div>
                    </dl>
                </div>
            </div>

            <!-- Recent athletes -->
            <div v-if="recentUsers?.length" class="bg-surface rounded-card p-5 shadow-card">
                <h2 class="text-sm font-semibold text-ink-2 mb-4">Aktuelle Athleten (letzte 8)</h2>
                <div class="space-y-2">
                    <div v-for="u in recentUsers" :key="u.id" class="flex items-center justify-between py-2 border-b border-line last:border-0">
                        <div>
                            <Link :href="route('admin.users.show', u.id)" class="text-sm font-medium text-ink hover:text-danger transition-colors">
                                {{ u.name }}
                            </Link>
                            <p class="text-xs text-ink-3">{{ u.email }}</p>
                        </div>
                        <span class="text-xs text-ink-3">seit {{ formatDate(u.created_at) }}</span>
                    </div>
                </div>
            </div>

        </div>
    </AdminLayout>
</template>
