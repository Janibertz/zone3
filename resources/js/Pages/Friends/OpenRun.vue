<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppButton from '@/Components/UI/AppButton.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import PointMap from '@/Components/Map/PointMap.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { isNativeApp } from '@/Composables/useNativeApp';

/**
 * Der offene Lauf hinter dem Link (Freunde, Paket B). Öffentlich: Titel,
 * Zeit, Treffpunkt, Vorname des Gastgebers und wie viele kommen, keine
 * Liste der Namen. Mitlaufen geht ohne Konto mit einem Vornamen (Jan,
 * 09.12.2026), darunter der Hinweis auf Zone3.
 *
 * Die Seite steht außerhalb der App-Hülle, also braucht sie ihren eigenen
 * Weg zurück (in der App gibt es keine Browserleiste).
 */
const props = defineProps({
    meetup:   { type: Object, required: true },
    token:    { type: String, required: true },
    member:   { type: Boolean, default: false },
    guest:    { type: Object, default: null },
    full_url: { type: String, default: null },
});

const page = usePage();
const flash = computed(() => page.props.flash ?? {});
const m = computed(() => props.meetup);
const meta = computed(() => sessionType(m.value.type));
const closed = computed(() => m.value.cancelled || m.value.over);
const answer = computed(() => m.value.mine?.answer ?? null);

const standalone = typeof window !== 'undefined'
    && (window.matchMedia?.('(display-mode: standalone)').matches || window.navigator?.standalone === true);
const inApp = computed(() => props.member || isNativeApp() || standalone);

function back() {
    if (window.history.length > 1) {
        window.history.back();
        return;
    }
    router.visit(props.member ? route('dashboard') : route('login'));
}

const coming = computed(() => {
    const n = m.value.counts.yes;
    if (n <= 0) return 'Noch keine Zusage';
    return n === 1 ? 'Eine Zusage' : `${n} Zusagen`;
});

const facts = computed(() => [
    `Von ${m.value.host.first}`,
    m.value.duration ? `${m.value.duration} min` : null,
    m.value.pace ? `gemeinsam ${m.value.pace} /km` : null,
].filter(Boolean).join(' · '));

// ── Mit Konto ───────────────────────────────────────────────────────────
const busy = ref(null);

function reply(value) {
    busy.value = value;
    router.post(route('open-run.answer', props.token), { answer: value }, { preserveScroll: true, onFinish: () => { busy.value = null; } });
}

// ── Ohne Konto: ein Vorname ─────────────────────────────────────────────
const form = useForm({ name: '', website: '' });

function join() {
    form.post(route('open-run.guest', props.token), { preserveScroll: true, onSuccess: () => form.reset() });
}

function leave() {
    busy.value = 'leave';
    router.delete(route('open-run.guest.leave', props.token), { preserveScroll: true, onFinish: () => { busy.value = null; } });
}

const reported = ref(false);

function report() {
    router.post(route('open-run.report', props.token), {}, { preserveScroll: true, onSuccess: () => { reported.value = true; } });
}
</script>

<template>
    <Head :title="m.title" />

    <div class="min-h-screen bg-canvas">
        <nav class="pt-safe border-b border-line bg-canvas">
            <div class="mx-auto flex h-14 max-w-2xl items-center justify-between px-4">
                <template v-if="inApp">
                    <button type="button"
                        class="-ml-2 inline-flex items-center gap-0.5 rounded-field px-2 py-2 text-[17px] text-accent transition-[opacity,transform] duration-150 ease-out-strong active:scale-[0.97]"
                        @click="back">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                        </svg>
                        Zurück
                    </button>
                    <Wordmark class="h-[17px] text-ink" />
                </template>
                <template v-else>
                    <a href="/" class="flex items-center gap-2">
                        <ZoneIcon class="h-8 w-8" />
                        <Wordmark class="h-[19px] text-ink" />
                    </a>
                    <a :href="route('open-run.join', token)" class="text-[15px] text-ink-2 transition active:opacity-60">Anmelden</a>
                </template>
            </div>
        </nav>

        <div class="mx-auto max-w-2xl pb-12 lg:px-8 lg:pt-6">
            <PointMap v-if="m.point" :point="m.point" :label="m.place" class="h-[280px] lg:rounded-card" />

            <div class="space-y-4 px-4 pt-4 lg:px-0">
                <p v-if="flash.success" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">{{ flash.success }}</p>
                <p v-if="flash.error" class="rounded-card bg-danger-soft px-4 py-3 text-[15px] text-danger-ink">{{ flash.error }}</p>

                <header>
                    <p class="text-[13px] font-semibold text-ink-3">Offener Lauf · {{ m.when }}</p>
                    <h1 class="mt-0.5 text-[28px] font-extrabold leading-tight tracking-[-0.03em] text-ink">{{ m.title }}</h1>
                    <p class="mt-1 text-[15px] text-ink-2">
                        <span class="mr-1.5 rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>{{ facts }}
                    </p>
                    <p class="mt-1 text-[15px] text-ink-2">Treffpunkt: <span class="font-semibold text-ink">{{ m.place }}</span></p>
                    <p class="mt-1 text-[15px] text-ink-2">{{ coming }}<template v-if="m.counts.maybe"> · {{ m.counts.maybe }} vielleicht</template></p>
                </header>

                <p v-if="m.cancelled" class="rounded-card bg-surface px-4 py-3 text-[17px] font-semibold text-ink">Dieser Lauf wurde abgesagt.</p>
                <p v-else-if="m.over" class="rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2">Dieser Lauf ist vorbei.</p>

                <template v-else>
                    <!-- Der Gastgeber selbst -->
                    <div v-if="m.is_host" class="rounded-card bg-surface px-4 py-3.5">
                        <p class="text-[17px] font-semibold text-ink">Das ist dein Lauf</p>
                        <p class="mt-0.5 text-[15px] text-ink-2">So sieht ihn, wer den Link öffnet.</p>
                        <Link v-if="full_url" :href="full_url" class="mt-2 inline-block text-[17px] font-semibold text-accent">Zum Treffpunkt</Link>
                    </div>

                    <!-- Mit Konto -->
                    <div v-else-if="member" class="space-y-2">
                        <div class="grid grid-cols-3 gap-2 [&>*]:whitespace-nowrap [&>*]:!px-2">
                            <AppButton :variant="answer === 'yes' ? 'primary' : 'secondary'" block :loading="busy === 'yes'" @click="reply('yes')">
                                {{ answer === 'yes' ? 'Dabei ✓' : 'Bin dabei' }}
                            </AppButton>
                            <AppButton :variant="answer === 'maybe' ? 'primary' : 'secondary'" block :loading="busy === 'maybe'" @click="reply('maybe')">Vielleicht</AppButton>
                            <AppButton :variant="answer === 'no' ? 'primary' : 'secondary'" block :loading="busy === 'no'" @click="reply('no')">Nein</AppButton>
                        </div>
                        <Link v-if="full_url" :href="full_url" class="inline-block text-[15px] font-semibold text-accent">Wer kommt und in deinen Plan eintragen</Link>
                    </div>

                    <!-- Ohne Konto: schon eingetragen -->
                    <div v-else-if="guest" class="rounded-card bg-surface px-4 py-3.5">
                        <p class="text-[17px] font-semibold text-ink">Du bist dabei, {{ guest.name }}</p>
                        <p class="mt-0.5 text-[15px] text-ink-2">{{ m.host.first }} sieht deinen Vornamen auf der Liste. Bis {{ m.when }}.</p>
                        <button type="button" class="mt-2 text-[17px] text-danger" :disabled="busy === 'leave'" @click="leave">Doch nicht</button>
                    </div>

                    <!-- Ohne Konto: Vorname eintragen -->
                    <form v-else class="rounded-card bg-surface px-4 py-3.5" @submit.prevent="join">
                        <label for="open-run-name" class="block text-[17px] font-semibold text-ink">Lauf mit</label>
                        <p class="mt-0.5 text-[15px] text-ink-2">Trag deinen Vornamen ein, dann weiß {{ m.host.first }}, dass du kommst. Ein Konto brauchst du nicht.</p>
                        <input id="open-run-name" v-model="form.name" type="text" maxlength="30" autocomplete="given-name" placeholder="Dein Vorname"
                            class="mt-3 w-full rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                        <!-- Honigtopf: Menschen sehen das Feld nicht -->
                        <input v-model="form.website" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="hidden" />
                        <p v-if="form.errors.name" class="mt-1.5 text-[15px] text-danger">{{ form.errors.name }}</p>
                        <AppButton type="submit" block size="lg" class="mt-3" :disabled="form.name.trim().length < 2" :loading="form.processing">Bin dabei</AppButton>
                        <p class="mt-2 text-[13px] text-ink-3">Gespeichert wird nur dieser Vorname, bis der Lauf vorbei ist. Damit du wieder absagen kannst, merkt sich dieser Browser den Eintrag.</p>
                    </form>
                </template>

                <!-- Hinweis auf Zone3 -->
                <div v-if="!member" class="rounded-card bg-surface px-4 py-3.5">
                    <p class="text-[17px] font-semibold text-ink">Trainierst du auf ein Ziel?</p>
                    <p class="mt-0.5 text-[15px] text-ink-2">
                        Zone3 baut dir einen Laufplan, der zu deinem Alltag passt, und legt ihn auf deine Uhr.
                        Mit Konto steht dieser Lauf auch gleich in deinem Plan.
                    </p>
                    <a href="/login?ref=lauf" class="mt-2 inline-block text-[17px] font-semibold text-accent">Bei Zone3 mitmachen</a>
                    <span class="mx-2 text-ink-3">·</span>
                    <a :href="route('open-run.join', token)" class="inline-block text-[17px] font-semibold text-accent">Ich habe ein Konto</a>
                </div>

                <p class="px-1 text-[13px] text-ink-3">
                    Auf der Karte steht nur der Treffpunkt. Niemand wird geortet.
                    <template v-if="!m.is_host && !closed">
                        <button v-if="!reported" type="button" class="font-semibold text-ink-2 underline" @click="report">Diesen Lauf melden</button>
                        <span v-else>Gemeldet, danke.</span>
                    </template>
                </p>
            </div>
        </div>
    </div>
</template>
