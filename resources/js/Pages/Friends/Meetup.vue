<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import PointMap from '@/Components/Map/PointMap.vue';
import { sessionType } from '@/Composables/useSessionTypes';

/**
 * Der Treffpunkt (Freunde, Paket B, Mockup „Treffpunkt“): Karte mit Punkt,
 * wann und wo, wer dabei ist, die eigene Antwort. Vom Tempo steht nur der
 * gemeinsame Bereich da, Namen sind Vornamen.
 *
 * Die Zusage trägt den Lauf in den eigenen Plan ein („Statt …“ oder
 * „Zusätzlich“), eine Absage nimmt ihn wieder heraus.
 */
const props = defineProps({
    /** `Meetups::present()` */
    meetup: { type: Object, required: true },
});

const flash = computed(() => usePage().props.flash ?? {});
const m = computed(() => props.meetup);
const meta = computed(() => sessionType(m.value.type));
const busy = ref(null);

const facts = computed(() => [
    `Von ${m.value.is_host ? 'dir' : m.value.host.first}`,
    m.value.duration ? `${m.value.duration} min` : null,
    m.value.pace ? `gemeinsam ${m.value.pace} /km` : null,
].filter(Boolean).join(' · '));

const closed = computed(() => m.value.cancelled || m.value.over);
const answer = computed(() => m.value.mine?.answer ?? null);

// ── Antworten ───────────────────────────────────────────────────────────
const choosing = ref(false);

function reply(value, how = null) {
    busy.value = value;
    router.post(route('friends.meetups.answer', m.value.id), { answer: value, how }, {
        preserveScroll: true,
        onFinish: () => { busy.value = null; choosing.value = false; },
    });
}

function yes() {
    if (answer.value === 'yes') return;
    // Steht an dem Tag schon ein Lauf, fragt die Seite: statt oder zusätzlich?
    if (m.value.fit?.can && m.value.fit.instead) {
        choosing.value = true;
        return;
    }
    reply('yes', m.value.fit?.can ? 'extra' : null);
}

const ANSWER_LABEL = { yes: 'Dabei', maybe: 'Vielleicht', no: 'Abgesagt', invited: 'Offen' };
const ANSWER_CLASS = { yes: 'text-success-ink', maybe: 'text-ink-2', no: 'text-ink-3', invited: 'text-ink-3' };

function arrive() {
    busy.value = 'arrive';
    router.post(route('friends.meetups.arrive', m.value.id), {}, { preserveScroll: true, onFinish: () => { busy.value = null; } });
}

// ── Gastgeber ───────────────────────────────────────────────────────────
const inviting = ref(false);
const picked = ref([]);

function togglePick(id) {
    picked.value = picked.value.includes(id) ? picked.value.filter((p) => p !== id) : [...picked.value, id];
}

function invite() {
    busy.value = 'invite';
    router.post(route('friends.meetups.invite', m.value.id), { friends: picked.value }, {
        preserveScroll: true,
        onSuccess: () => { inviting.value = false; picked.value = []; },
        onFinish: () => { busy.value = null; },
    });
}

function setOpen(value) {
    router.patch(route('friends.meetups.open', m.value.id), { is_open: value }, { preserveScroll: true });
}

const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';
const copied = ref(false);

async function shareLink() {
    const text = `${m.value.title}, ${m.value.when}, ${m.value.place}. Lauf mit:`;
    if (canShare) {
        try {
            await navigator.share({ title: m.value.title, text, url: m.value.open_url });
            return;
        } catch { /* abgebrochen: dann kopieren */ }
    }
    try {
        await navigator.clipboard.writeText(m.value.open_url);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch { /* kein Zugriff auf die Zwischenablage */ }
}

const confirmCancel = ref(false);

function cancel() {
    busy.value = 'cancel';
    router.delete(route('friends.meetups.destroy', m.value.id), { onFinish: () => { busy.value = null; confirmCancel.value = false; } });
}

function removeGuest(guest) {
    router.delete(route('friends.meetups.guest.remove', [m.value.id, guest.id]), { preserveScroll: true });
}
</script>

<template>
    <Head :title="m.title" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <div class="mx-auto max-w-2xl pb-10 lg:px-8 lg:pt-6">
                <!-- Karte mit Punkt -->
                <div class="relative">
                    <PointMap v-if="m.point" :point="m.point" :label="m.place" class="h-[300px] lg:rounded-card" />
                    <div v-else class="flex h-28 items-end bg-surface-2 px-4 pb-3 lg:rounded-card">
                        <p class="text-[15px] text-ink-2">Treffpunkt: <span class="font-semibold text-ink">{{ m.place }}</span></p>
                    </div>
                    <BackLink :href="route('friends.index')" label="Freunde" tone="inherit" class="absolute left-5 top-3 bg-surface/90 pr-3 text-ink shadow-card backdrop-blur">
                        <Link :href="route('friends.index')" aria-label="Zurück zu den Freunden"
                            class="absolute left-3 top-3 flex h-10 w-10 items-center justify-center rounded-full bg-surface/90 text-ink shadow-card backdrop-blur transition active:scale-[0.95]">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                            </svg>
                        </Link>
                    </BackLink>
                </div>

                <div class="space-y-4 px-4 pt-4 lg:px-0">
                    <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>
                    <p v-if="flash.error" class="rounded-card bg-danger-soft px-4 py-3 text-[15px] text-danger-ink">{{ flash.error }}</p>

                    <header>
                        <p class="text-[13px] font-semibold text-ink-3">Treffpunkt · {{ m.when }}</p>
                        <h1 class="mt-0.5 text-[28px] font-extrabold leading-tight tracking-[-0.03em] text-ink">{{ m.title }}</h1>
                        <p class="mt-1 text-[15px] text-ink-2">
                            <span class="mr-1.5 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>{{ facts }}
                        </p>
                        <p v-if="m.point" class="mt-1 text-[15px] text-ink-2">{{ m.place }}</p>
                    </header>

                    <p v-if="m.cancelled" class="rounded-card bg-surface px-4 py-3 text-[17px] font-semibold text-ink">Dieser Lauf wurde abgesagt.</p>
                    <p v-else-if="m.over" class="rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2">Dieser Lauf ist vorbei.</p>

                    <!-- Die eigene Antwort -->
                    <template v-if="!closed && !m.is_host">
                        <div class="grid grid-cols-3 gap-2 [&>*]:whitespace-nowrap [&>*]:!px-2">
                            <AppButton :variant="answer === 'yes' ? 'primary' : 'secondary'" block :loading="busy === 'yes'" @click="yes">
                                {{ answer === 'yes' ? 'Dabei ✓' : 'Bin dabei' }}
                            </AppButton>
                            <AppButton :variant="answer === 'maybe' ? 'primary' : 'secondary'" block :loading="busy === 'maybe'" @click="reply('maybe')">Vielleicht</AppButton>
                            <AppButton :variant="answer === 'no' ? 'primary' : 'secondary'" block :loading="busy === 'no'" @click="reply('no')">Nein</AppButton>
                        </div>
                        <p v-if="answer === 'yes' && m.mine.joined_as" class="text-[13px] text-ink-3">
                            Der Lauf steht in deinem Plan{{ m.mine.joined_as === 'instead' ? ', statt deines eigenen Laufs an dem Tag' : ', zusätzlich' }}. Sagst du ab, ist dein Plan wieder wie vorher.
                        </p>
                        <p v-else-if="answer !== 'yes' && m.fit?.line" class="text-[13px] text-ink-3">{{ m.fit.line }}</p>
                    </template>

                    <AppButton v-if="m.can_arrive && !m.mine?.arrived" block size="lg" :loading="busy === 'arrive'" @click="arrive">Ich bin da</AppButton>
                    <p v-else-if="m.mine?.arrived && !closed" class="rounded-card bg-success-soft px-4 py-3 text-[15px] font-semibold text-success-ink">Du bist da. Die anderen wissen Bescheid.</p>

                    <!-- Wer kommt -->
                    <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                        <li v-for="p in m.people" :key="p.id" class="flex items-center gap-3 px-4 py-3">
                            <UserAvatar :user="{ name: p.first, initials: p.initials, avatar: p.avatar }" />
                            <component :is="p.friend ? Link : 'span'" :href="p.friend ? route('friends.show', p.id) : undefined" class="min-w-0 flex-1 truncate text-[17px] text-ink">
                                {{ p.me ? 'Du' : p.first }}
                                <span v-if="p.arrived" class="ml-1 text-[13px] font-semibold text-success-ink">ist da</span>
                            </component>
                            <span class="shrink-0 text-[15px]" :class="p.role === 'host' ? 'text-ink-3' : ANSWER_CLASS[p.answer]">
                                {{ p.role === 'host' ? 'Gastgeber' : ANSWER_LABEL[p.answer] }}
                            </span>
                        </li>
                        <li v-for="g in m.guests" :key="`g-${g.id}`" class="flex items-center gap-3 px-4 py-3">
                            <UserAvatar :user="{ name: g.name }" />
                            <span class="min-w-0 flex-1 truncate text-[17px] text-ink">{{ g.name }} <span class="text-[13px] text-ink-3">über den Link</span></span>
                            <button v-if="m.is_host && !closed" type="button" class="shrink-0 text-[15px] font-semibold text-danger" @click="removeGuest(g)">Entfernen</button>
                            <span v-else class="shrink-0 text-[15px] text-success-ink">Dabei</span>
                        </li>
                    </ul>

                    <!-- Gastgeber -->
                    <template v-if="m.is_host && !closed">
                        <AppButton v-if="m.invitable.length" variant="secondary" block @click="inviting = true">Weitere Freunde einladen</AppButton>

                        <div class="rounded-card bg-surface px-4 py-3.5">
                            <label class="flex items-center gap-3">
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[17px] font-semibold text-ink">Als offenen Lauf teilen</span>
                                    <span class="block text-[13px] text-ink-3">Link für Laufclub oder Instagram. Mitlaufen geht auch ohne Zone3-Konto, mit Vornamen. Wer kommt, kann dich danach als Freund hinzufügen.</span>
                                </span>
                                <input type="checkbox" :checked="m.is_open" aria-label="Als offenen Lauf teilen"
                                    class="h-6 w-6 shrink-0 rounded-md border-line text-accent focus:ring-accent" @change="setOpen($event.target.checked)" />
                            </label>
                            <template v-if="m.is_open && m.open_url">
                                <p class="mt-3 select-all break-all rounded-field bg-surface-2 px-3 py-2 text-[15px] text-ink-2">{{ m.open_url }}</p>
                                <AppButton block class="mt-2" @click="shareLink">{{ copied ? 'Kopiert' : (canShare ? 'Link teilen' : 'Link kopieren') }}</AppButton>
                            </template>
                        </div>

                        <button type="button" class="block w-full py-2 text-center text-[17px] text-danger" @click="confirmCancel = true">Lauf absagen</button>
                    </template>

                    <p v-if="!closed" class="px-1 text-[13px] text-ink-3">
                        Erinnerung 60 Minuten vorher. Am Ort: „Ich bin da“. Auf der Karte steht nur der Treffpunkt, niemand wird geortet.
                    </p>
                </div>
            </div>
        </div>

        <!-- Statt oder zusätzlich -->
        <AppSheet :show="choosing" dialog title="Bin dabei" @close="choosing = false">
            <div class="space-y-3 px-4 pb-safe-sheet pt-2">
                <p class="text-[15px] text-ink-2">{{ m.fit?.line }}</p>
                <AppButton block size="lg" :loading="busy === 'yes'" @click="reply('yes', 'instead')">Statt „{{ m.fit?.instead?.title }}“</AppButton>
                <AppButton block size="lg" variant="secondary" @click="reply('yes', 'extra')">Zusätzlich</AppButton>
                <p class="text-[13px] text-ink-3">Der Lauf steht dann mit deinen eigenen Tempi in deinem Plan. Sagst du ab, ist dein Plan wieder wie vorher.</p>
            </div>
        </AppSheet>

        <!-- Weitere einladen -->
        <AppSheet :show="inviting" dialog title="Weitere einladen" @close="inviting = false">
            <div class="space-y-4 px-4 pb-safe-sheet pt-2">
                <div class="flex flex-wrap gap-2">
                    <button v-for="f in m.invitable" :key="f.id" type="button"
                        class="flex h-10 items-center gap-2 rounded-full pl-1.5 pr-3.5 text-[15px] font-semibold transition active:scale-[0.97]"
                        :class="picked.includes(f.id) ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                        :aria-pressed="picked.includes(f.id)" @click="togglePick(f.id)">
                        <UserAvatar :user="f" size="sm" />
                        {{ f.first }}
                    </button>
                </div>
                <AppButton block size="lg" :disabled="!picked.length" :loading="busy === 'invite'" @click="invite">Einladen</AppButton>
            </div>
        </AppSheet>

        <!-- Absagen -->
        <AppSheet :show="confirmCancel" dialog title="Lauf absagen?" @close="confirmCancel = false">
            <div class="space-y-3 px-4 pb-safe-sheet pt-2">
                <p class="text-[15px] text-ink-2">Alle, die zugesagt haben, bekommen Bescheid. Bei ihnen ist der Plan wieder wie vorher.</p>
                <AppButton block size="lg" variant="danger" :loading="busy === 'cancel'" @click="cancel">Lauf absagen</AppButton>
                <AppButton block size="lg" variant="secondary" @click="confirmCancel = false">Behalten</AppButton>
            </div>
        </AppSheet>
    </AuthenticatedLayout>
</template>
