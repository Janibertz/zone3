<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import ConfirmSheet from '@/Components/UI/ConfirmSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import TargetStepper from '@/Components/Friends/TargetStepper.vue';

/**
 * Crew verwalten (Paket C, Mockup „Verwalten“): nur für den Gründer.
 * Anfragen, Wochenziel, Mitglieder, einladen, auflösen.
 */
const props = defineProps({
    crew:      { type: Object, required: true },
    requests:  { type: Array, default: () => [] },
    members:   { type: Array, default: () => [] },
    invited:   { type: Array, default: () => [] },
    target:    { type: Object, required: true },
    seats:     { type: Number, default: 0 },
    invitable: { type: Array, default: () => [] },
    max:       { type: Number, default: 12 },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});
const errors = computed(() => page.props.errors ?? {});
const keep = { preserveScroll: true };

const approve = (p) => router.post(route('friends.crews.approve', [props.crew.id, p.id]), {}, keep);
const reject = (p) => router.delete(route('friends.crews.reject', [props.crew.id, p.id]), keep);
const uninvite = (p) => router.delete(route('friends.crews.uninvite', [props.crew.id, p.id]), keep);

// Wochenziel
const editing = ref(false);
const pct = ref(props.target.pct);
function saveTarget() {
    router.patch(route('friends.crews.update', props.crew.id), { target: pct.value }, { ...keep, onSuccess: () => { editing.value = false; } });
}
const targetHint = computed(() => {
    if (props.target.pct === props.target.suggested) return 'Vorschlag von Zone3 für diese Woche';
    return `Von dir gesetzt · Vorschlag von Zone3: ${props.target.suggested} %`;
});

// Mitglied entfernen
const removing = ref(null);
function remove() {
    router.delete(route('friends.crews.remove', [props.crew.id, removing.value.id]), { ...keep, onFinish: () => { removing.value = null; } });
}

// Einladen
const inviting = ref(false);
const chosen = ref([]);
const toggle = (f) => {
    if (chosen.value.includes(f.id)) chosen.value = chosen.value.filter((id) => id !== f.id);
    else if (chosen.value.length < props.seats) chosen.value = [...chosen.value, f.id];
};
function sendInvites() {
    router.post(route('friends.crews.invite', props.crew.id), { friends: chosen.value }, { ...keep, onSuccess: () => { inviting.value = false; chosen.value = []; } });
}

const dissolving = ref(false);
const dissolve = () => router.delete(route('friends.crews.destroy', props.crew.id));
</script>

<template>
    <Head :title="`${crew.name} verwalten`" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Verwalten" :subtitle="`${crew.name} · Nur für dich als Gründer`" :back="route('friends.crews.show', crew.id)" />

            <div class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>

                <section v-if="requests.length" aria-label="Anfragen">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Anfragen</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="p in requests" :key="p.id" class="px-4 py-3">
                            <div class="flex items-center gap-3">
                                <UserAvatar :user="p" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">{{ p.name }}</span>
                                    <span class="block text-[13px] text-ink-3">{{ p.friend ? 'Mit dir befreundet' : (p.via ? `Mit ${p.via} befreundet` : 'Möchte mitmachen') }}</span>
                                </span>
                            </div>
                            <div class="mt-2.5 flex gap-2">
                                <AppButton variant="secondary" size="sm" class="flex-1" @click="reject(p)">Ablehnen</AppButton>
                                <AppButton size="sm" class="flex-1" :disabled="seats < 1" @click="approve(p)">Annehmen</AppButton>
                            </div>
                        </li>
                    </ul>
                </section>

                <section aria-label="Wochenziel">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Wochenziel</h2>
                    <div class="rounded-card bg-surface px-4 py-3.5">
                        <div class="flex items-center gap-3">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] text-ink">Plantreue {{ target.pct }}&nbsp;%</span>
                                <span class="block text-[13px] text-ink-3">{{ targetHint }}</span>
                            </span>
                            <TargetStepper v-if="editing" v-model="pct" :min="target.min" :max="target.max" :step="target.step" />
                            <AppButton v-else-if="target.can_change" variant="plain" @click="pct = target.pct; editing = true">Ändern</AppButton>
                        </div>
                        <div v-if="editing" class="mt-3 flex gap-2">
                            <AppButton variant="secondary" size="sm" class="flex-1" @click="editing = false">Abbrechen</AppButton>
                            <AppButton size="sm" class="flex-1" @click="saveTarget">Sichern</AppButton>
                        </div>
                        <p v-if="errors.target" class="mt-2 text-[13px] text-danger">{{ errors.target }}</p>
                    </div>
                    <p class="mx-1 mt-2 text-[13px] text-ink-3">
                        <template v-if="target.can_change">Du kannst das Ziel bis Montagabend ändern. Danach steht es für die Woche.</template>
                        <template v-else>Das Ziel steht für diese Woche. Am Montag schlägt Zone3 ein neues vor, das du wieder ändern kannst.</template>
                    </p>
                </section>

                <section aria-label="Mitglieder">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Mitglieder · {{ members.length }} von {{ max }}</h2>
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="p in members" :key="p.id" class="flex min-h-[56px] items-center gap-3 px-4 py-2.5">
                            <UserAvatar :user="p" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink">{{ p.me ? 'Du' : p.name }}</span>
                                <span v-if="p.founder" class="block text-[13px] text-ink-3">Gründer</span>
                            </span>
                            <button v-if="!p.founder" type="button" class="shrink-0 text-[15px] text-danger transition-opacity active:opacity-60" @click="removing = p">Entfernen</button>
                        </li>
                        <li v-for="p in invited" :key="`i-${p.id}`" class="flex min-h-[56px] items-center gap-3 px-4 py-2.5">
                            <UserAvatar :user="p" class="opacity-50" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[17px] text-ink-2">{{ p.name }}</span>
                                <span class="block text-[13px] text-ink-3">Eingeladen, noch offen</span>
                            </span>
                            <button type="button" class="shrink-0 text-[15px] text-accent transition-opacity active:opacity-60" @click="uninvite(p)">Zurückziehen</button>
                        </li>
                    </ul>
                </section>

                <div class="space-y-3">
                    <AppButton block size="lg" variant="secondary" :disabled="seats < 1 || !invitable.length" @click="inviting = true">Freunde einladen</AppButton>
                    <p v-if="seats < 1" class="mx-1 text-[13px] text-ink-3">Die Crew ist voll: mit den offenen Einladungen sind alle {{ max }} Plätze vergeben.</p>
                    <p v-else-if="!invitable.length" class="mx-1 text-[13px] text-ink-3">Alle deine Freunde sind schon dabei oder eingeladen.</p>
                </div>

                <button type="button" class="mx-1 text-[17px] text-danger transition-opacity active:opacity-60" @click="dissolving = true">Crew auflösen</button>
            </div>
        </div>

        <AppSheet :show="inviting" dialog title="Freunde einladen" :subtitle="seats === 1 ? 'Noch ein Platz frei' : `Noch ${seats} Plätze frei`" @close="inviting = false">
            <div class="space-y-4 px-4 pb-safe-sheet pt-2">
                <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface-2">
                    <li v-for="f in invitable" :key="f.id">
                        <button type="button" class="flex min-h-[52px] w-full items-center gap-3 px-3 py-2 text-left disabled:opacity-40"
                            :aria-pressed="chosen.includes(f.id)" :disabled="chosen.length >= seats && !chosen.includes(f.id)" @click="toggle(f)">
                            <UserAvatar :user="f" size="sm" />
                            <span class="min-w-0 flex-1 truncate text-[17px] text-ink">{{ f.name }}</span>
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2"
                                :class="chosen.includes(f.id) ? 'border-accent bg-accent text-on-accent' : 'border-line text-transparent'">
                                <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" /></svg>
                            </span>
                        </button>
                    </li>
                </ul>
                <AppButton block size="lg" :disabled="!chosen.length" @click="sendInvites">Einladen</AppButton>
            </div>
        </AppSheet>

        <ConfirmSheet :show="!!removing" :title="removing ? `${removing.first} entfernen?` : ''"
            message="Die Einheiten zählen dann nicht mehr für das Wochenziel. Eine Nachricht dazu geht nicht raus."
            confirm-label="Entfernen" @confirm="remove" @close="removing = null" />
        <ConfirmSheet :show="dissolving" :title="`„${crew.name}“ auflösen?`"
            message="Die Crew, ihre Wochen und alle Einladungen sind dann weg. Eure Freundschaften bleiben."
            confirm-label="Auflösen" @confirm="dissolve" @close="dissolving = false" />
    </AuthenticatedLayout>
</template>
