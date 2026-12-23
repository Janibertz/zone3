<script setup>
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import TargetStepper from '@/Components/Friends/TargetStepper.vue';

/**
 * Crew gründen (Paket C, Mockup „Crew gründen“): Name, wer dabei ist, das
 * erste Wochenziel. Die Freunde bekommen eine Einladung; die Woche zählt,
 * sobald drei dabei sind.
 */
const props = defineProps({
    friends:   { type: Array, default: () => [] },
    suggested: { type: Number, required: true },
    target:    { type: Object, required: true },
    min:       { type: Number, default: 3 },
    max:       { type: Number, default: 12 },
    name_max:  { type: Number, default: 40 },
});

const form = useForm({ name: '', friends: [], target: props.suggested });

const picked = (f) => form.friends.includes(f.id);
const full = computed(() => form.friends.length >= props.max - 1);
function toggle(f) {
    if (picked(f)) form.friends = form.friends.filter((id) => id !== f.id);
    else if (!full.value) form.friends = [...form.friends, f.id];
}

function weekLine(f) {
    if (f.week === null) return null;
    if (f.week === 0) return 'Diese Woche keine Planeinheit';
    return f.week === 1 ? '1 Einheit diese Woche' : `${f.week} Einheiten diese Woche`;
}

const ready = computed(() => form.name.trim().length >= 2 && form.friends.length >= props.min - 1);
const submit = () => form.post(route('friends.crews.store'));
</script>

<template>
    <Head title="Crew gründen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Crew gründen" :back="route('friends.index', { tab: 'crew' })" />

            <form class="mx-auto max-w-2xl space-y-7 px-4 pb-10 pt-3 lg:px-8" @submit.prevent="submit">
                <section>
                    <label for="crew-name" class="mx-1 mb-2 block text-[13px] font-semibold text-ink-3">Name</label>
                    <input id="crew-name" v-model="form.name" type="text" :maxlength="name_max" autocomplete="off" placeholder="Morgenläufer"
                        class="w-full rounded-card border-0 bg-surface px-4 py-3 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                    <p v-if="form.errors.name" class="mx-1 mt-1.5 text-[13px] text-danger">{{ form.errors.name }}</p>
                </section>

                <section aria-label="Wer ist dabei?">
                    <h2 class="mx-1 text-[13px] font-semibold text-ink-3">Wer ist dabei?</h2>
                    <p class="mx-1 mb-2 text-[13px] text-ink-3">Aus deinen Freunden. Mit dir {{ min }} bis {{ max }} Leute. Sie bekommen eine Einladung.</p>
                    <ul v-if="friends.length" class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="f in friends" :key="f.id">
                            <button type="button" class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2 disabled:opacity-40"
                                :aria-pressed="picked(f)" :disabled="full && !picked(f)" @click="toggle(f)">
                                <UserAvatar :user="f" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] text-ink">{{ f.name }}</span>
                                    <span v-if="weekLine(f)" class="block text-[13px] text-ink-3">{{ weekLine(f) }}</span>
                                </span>
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 transition"
                                    :class="picked(f) ? 'border-accent bg-accent text-on-accent' : 'border-line text-transparent'">
                                    <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" /></svg>
                                </span>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="rounded-card bg-surface px-4 py-4 text-[15px] text-ink-2">Du hast noch keine Freunde in Zone3.</p>
                    <p v-if="form.errors.friends" class="mx-1 mt-1.5 text-[13px] text-danger">{{ form.errors.friends }}</p>
                </section>

                <section aria-label="Wochenziel">
                    <h2 class="mx-1 mb-2 text-[13px] font-semibold text-ink-3">Wochenziel</h2>
                    <div class="rounded-card bg-surface px-4 py-3.5">
                        <div class="flex items-center gap-3">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[17px] text-ink">Plantreue</span>
                                <span class="block text-[13px] text-ink-3">Vorschlag von Zone3: {{ suggested }}&nbsp;%</span>
                            </span>
                            <TargetStepper v-model="form.target" :min="target.min" :max="target.max" :step="target.step" />
                        </div>
                    </div>
                    <p class="mx-1 mt-2 text-[13px] text-ink-3">
                        So viel von dem, was bei euch allen im Plan steht, wollt ihr zusammen erledigen.
                        Zone3 schlägt jede Woche ein Ziel vor, aus euren letzten Wochen. Du kannst es bis Montagabend ändern.
                    </p>
                </section>

                <AppButton type="submit" block size="lg" :disabled="!ready" :loading="form.processing">Crew gründen und einladen</AppButton>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
