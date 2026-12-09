<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import InviteCard from '@/Components/Friends/InviteCard.vue';
import { PLAN_LEVELS, planLevel } from '@/Composables/useFriends';

/**
 * Sichtbarkeit (Paket A, 09.12.2026, Mockup „Sichtbarkeit“): was Freunde
 * sehen, was nie jemand sieht, der eigene Link, blockierte Konten.
 * Jeder Schalter speichert sofort.
 */
const props = defineProps({
    settings: { type: Object, required: true },
    link:     { type: String, required: true },
    code:      { type: String, default: '' },
    friends:  { type: Array, default: () => [] },
    blocked:  { type: Array, default: () => [] },
    max:      { type: Number, default: 150 },
});

const flash = computed(() => usePage().props.flash ?? {});
const form = reactive({ ...props.settings });

function save(key, value) {
    form[key] = value;
    router.patch(route('friends.settings.update'), { [key]: value }, { preserveScroll: true, preserveState: true });
}

const switches = [
    { key: 'share_sessions', name: 'Erledigte Einheiten teilen', hint: 'Jede erledigte Einheit steht in der Timeline deiner Freunde. Einzelne kannst du dort abwählen. Gehen und kurze Wege werden nie geteilt.' },
    { key: 'show_numbers',   name: 'Zahlen zeigen',              hint: 'Strecke, Zeit und Tempo an deinen Einheiten und deine Bestzeiten. Aus: Freunde sehen nur, dass du trainiert hast.' },
    { key: 'in_leaderboard', name: 'Bei der Bestenliste mitmachen', hint: 'Aus: du stehst in keiner Liste, auch nicht bei Freunden.' },
];

const never = ['Tagesform, Schlaf, HRV, Ruhepuls und Readiness', 'Was du dem Coach schreibst und was er sich merkt', 'Warum du pausierst oder eine Einheit auslässt', 'Dein Ort und deine Strecken auf der Karte', 'Geplante Tempi'];

function renew() {
    router.post(route('friends.link.renew'), {}, { preserveScroll: true });
}

function unblock(person) {
    router.delete(route('friends.unblock', person.id), { preserveScroll: true });
}
</script>

<template>
    <Head title="Sichtbarkeit" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Sichtbarkeit" :back="route('friends.index')" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <section>
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Was Freunde sehen</h2>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <div v-for="s in switches" :key="s.key" class="flex items-center gap-3 px-4 py-3">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] text-ink">{{ s.name }}</span>
                                <span class="block text-[13px] text-ink-3">{{ s.hint }}</span>
                            </span>
                            <Toggle :model-value="form[s.key]" :label="s.name" @update:model-value="save(s.key, $event)" />
                        </div>
                    </div>
                </section>

                <section>
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Dein Plan für neue Freunde</h2>
                    <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <button v-for="l in PLAN_LEVELS" :key="l.value" type="button"
                            class="flex min-h-[52px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2"
                            :aria-pressed="form.plan_default === l.value" @click="save('plan_default', l.value)">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] text-ink">{{ l.label }}</span>
                                <span class="block text-[13px] text-ink-3">{{ l.hint }}</span>
                            </span>
                            <svg v-if="form.plan_default === l.value" class="h-5 w-5 shrink-0 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                        </button>
                    </div>
                    <p class="mx-4 mt-1.5 text-[13px] text-ink-3">
                        Gilt für Freunde, die neu dazukommen. Wer schon verbunden ist, behält seine Stufe; die änderst du je Freund. Nur wer deinen Plan sieht, kann dich vor einer Einheit anfeuern.
                    </p>
                </section>

                <section v-if="friends.length">
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Je Freund · {{ friends.length }} von {{ max }}</h2>
                    <nav class="divide-y divide-line overflow-hidden rounded-card bg-surface" aria-label="Stufe je Freund">
                        <Link v-for="f in friends" :key="f.id" :href="route('friends.show', f.id)"
                            class="flex min-h-[52px] items-center gap-3 px-4 py-2 transition-colors active:bg-surface-2">
                            <UserAvatar :user="f" size="sm" />
                            <span class="min-w-0 flex-1 truncate text-[17px] text-ink">{{ f.name }}</span>
                            <span class="shrink-0 text-[15px] text-ink-3">{{ planLevel(f.mine).label }}</span>
                            <svg class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </Link>
                    </nav>
                </section>

                <section>
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Nie sichtbar</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="n in never" :key="n" class="flex items-center gap-3 px-4 py-3 text-[15px] text-ink-2">
                            <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" /></svg>
                            {{ n }}
                        </li>
                    </ul>
                </section>

                <section class="space-y-2">
                    <InviteCard :link="link" :code="code" />
                    <button type="button" class="mx-4 text-[15px] text-accent" @click="renew">Neuen Code und Link erzeugen</button>
                    <p class="mx-4 text-[13px] text-ink-3">Der alte Code und der alte Link gelten dann nicht mehr. Wer schon verbunden ist, bleibt es.</p>
                </section>

                <section v-if="blocked.length">
                    <h2 class="mx-4 mb-1.5 text-[13px] text-ink-3">Blockiert</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="b in blocked" :key="b.id" class="flex min-h-[52px] items-center gap-3 px-4 py-2">
                            <UserAvatar :user="b" size="sm" />
                            <span class="min-w-0 flex-1 truncate text-[17px] text-ink">{{ b.name }}</span>
                            <button type="button" class="shrink-0 text-[15px] text-accent" @click="unblock(b)">Freigeben</button>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
