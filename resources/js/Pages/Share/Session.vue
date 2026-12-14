<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import TakeSheet from '@/Components/Share/TakeSheet.vue';
import { ZONE_BAR } from '@/Composables/useSessionTypes';
import { fmtNum, clock, pace } from '@/Composables/useFormat';
import { isNativeApp } from '@/Composables/useNativeApp';
import { numbers, stepList, typeClass } from '@/Composables/useShareCard';

/**
 * Die Seite hinter dem Link zone3.run/e/… (Mockup 7 „Zone3 Einheiten
 * teilen“, Jan 14.12.2026). Öffentlich: Vorname des Absenders, Titel und
 * Ablauf mit Zonen, nie seine Tempi. Mit Konto steht dieselbe Einheit in den
 * eigenen Tempi da, mit „Übernehmen“ und, wenn angeboten, „Ich komme“.
 *
 * Die Seite steht außerhalb der App-Hülle, also braucht sie ihren eigenen
 * Weg zurück.
 */
const props = defineProps({
    share:   { type: Object, required: true },
    suggest: { type: Object, default: null },
    coach:   { type: String, default: null },
    og:      { type: Object, default: null },
});

const s = computed(() => props.share);
const card = computed(() => s.value.mine ?? s.value.session);
const nums = computed(() => numbers(s.value.session));
const steps = computed(() => stepList(card.value));

const standalone = typeof window !== 'undefined'
    && (window.matchMedia?.('(display-mode: standalone)').matches || window.navigator?.standalone === true);
const inApp = computed(() => s.value.logged_in || isNativeApp() || standalone);
const iphone = typeof navigator !== 'undefined' && /iPhone|iPad/.test(navigator.userAgent ?? '');

function back() {
    if (window.history.length > 1) {
        window.history.back();
        return;
    }
    router.visit(s.value.logged_in ? route('dashboard') : route('login'));
}

const headline = computed(() => {
    const first = s.value.from.first;
    if (s.value.owner) return 'So sehen andere deinen Link';
    if (s.value.kind === 'done') return `${first} ist diese Einheit gelaufen`;
    return `${first} hat dir ein Workout geschickt`;
});

const typeLine = computed(() => {
    const c = s.value.session;
    return [c.type_label, c.duration_min ? `${Math.round(c.duration_min)} min` : null].filter(Boolean).join(' · ');
});

const result = computed(() => {
    const r = s.value.session.result;
    if (!r) return null;
    return [
        r.distance_km ? `${fmtNum(r.distance_km, 1)} km` : null,
        r.moving_time ? clock(r.moving_time) : null,
        s.value.session.paces && r.pace_sec ? `${pace(r.pace_sec)} /km` : null,
    ].filter(Boolean).join(' · ');
});

// ── Ich komme ───────────────────────────────────────────────────────────
const joining = ref(s.value.joining);
const joinBusy = ref(false);

async function toggleJoin() {
    joinBusy.value = true;
    try {
        const res = await axios.post(route('shares.join', s.value.token), { joining: !joining.value });
        joining.value = res.data.joining;
        router.reload({ only: ['share'] });
    } finally {
        joinBusy.value = false;
    }
}

// ── Übernehmen ──────────────────────────────────────────────────────────
const taking = ref(false);
const initial = computed(() => ({ share: s.value, suggest: props.suggest, coach: props.coach }));

function taken() {
    router.reload({ only: ['share'] });
}
</script>

<template>
    <Head :title="s.session.title">
        <meta v-if="og" head-key="description" name="description" :content="og.description" />
    </Head>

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
                    <a v-if="iphone" :href="`zone3://e/${s.token}`" class="text-[15px] text-accent transition active:opacity-60">In der App öffnen</a>
                    <a v-else :href="route('shares.login', s.token)" class="text-[15px] text-ink-2 transition active:opacity-60">Anmelden</a>
                </template>
            </div>
        </nav>

        <div class="mx-auto max-w-2xl space-y-4 px-4 pb-12 pt-5 lg:px-8" data-testid="share-page">
            <div class="flex items-center gap-2.5">
                <UserAvatar :user="{ initials: s.from.initials, avatar: s.from.avatar, name: s.from.first }" size="md" />
                <p class="text-[15px] text-ink-2">{{ headline }}</p>
            </div>

            <blockquote v-if="s.note" class="rounded-card bg-surface px-4 py-3 text-[16px] text-ink">„{{ s.note }}“</blockquote>

            <div>
                <p class="text-[15px] font-semibold" :class="typeClass(s.session)">{{ typeLine }}</p>
                <h1 class="mt-1 text-[32px] font-extrabold leading-[1.08] tracking-[-0.035em] text-ink">{{ s.session.title }}</h1>
                <p v-if="s.session.date_label && s.kind === 'plan' && (s.recipient || s.owner)" class="mt-1 text-[15px] text-ink-2">
                    {{ s.session.date_label }}<template v-if="s.meet"> · {{ s.meet.time }} · {{ s.meet.place }}</template>
                </p>
                <p v-if="result" class="mt-1 text-[15px] text-ink-2">Gelaufen: {{ result }}<template v-if="s.session.result?.score != null"> · Umsetzung {{ s.session.result.score }}</template></p>
                <p v-if="s.mine" class="mt-1 text-[15px] text-ink-2">In deinem Tempo</p>
            </div>

            <StepProfile v-if="card.steps?.length" :steps="card.steps" :height="48" />

            <div v-if="steps.length" class="rounded-card bg-surface">
                <div v-for="(row, i) in steps" :key="i"
                    class="flex items-center gap-2.5 px-4 py-3"
                    :class="i > 0 ? 'border-t border-line' : ''">
                    <span class="h-[9px] w-[9px] shrink-0 rounded-full" :class="ZONE_BAR[row.zone]" />
                    <span class="flex-1 text-[16px] text-ink">{{ row.name }}</span>
                    <span v-if="row.amount" class="text-[15px] text-ink-2">{{ row.amount }}</span>
                    <span v-if="row.pace" class="w-[86px] text-right text-[15px] font-semibold tabular-nums text-ink">{{ row.pace }}</span>
                </div>
            </div>
            <div v-else-if="card.exercises?.length" class="rounded-card bg-surface">
                <div v-for="(ex, i) in card.exercises" :key="i" class="flex items-center gap-2.5 px-4 py-3" :class="i > 0 ? 'border-t border-line' : ''">
                    <span class="flex-1 text-[16px] text-ink">{{ ex.name }}</span>
                    <span class="text-[15px] text-ink-2">{{ ex.sets }} × {{ ex.reps }}</span>
                </div>
            </div>
            <p v-else-if="nums.length" class="text-[17px] font-semibold text-ink">{{ nums.join(' · ') }}</p>

            <!-- Gast: Hinweis auf Zone3 -->
            <template v-if="!s.logged_in">
                <p class="text-[15px] leading-relaxed text-ink-2">
                    Zone3 rechnet die Tempi aus deiner Form aus und legt die Einheit auf deine Uhr, egal ob Garmin, COROS oder Apple Watch.
                </p>
                <AppButton block size="lg" :href="s.signup" external>Mit Zone3 laufen</AppButton>
                <p class="text-center text-[13px] text-ink-3">Kostenlos · Mit Zone3-Konto: direkt einplanen</p>
            </template>

            <!-- Mit Konto -->
            <template v-else-if="!s.owner">
                <p v-if="s.taken" class="rounded-card bg-success-soft px-4 py-3 text-[15px] text-success-ink">
                    Eingeplant am {{ s.taken.label }}.
                </p>
                <div class="flex gap-2.5">
                    <AppButton v-if="s.can_join" class="flex-1" :variant="joining ? 'secondary' : 'primary'" :loading="joinBusy" data-testid="share-join" @click="toggleJoin">
                        {{ joining ? 'Doch nicht' : 'Ich komme' }}
                    </AppButton>
                    <AppButton v-if="s.can_take" class="flex-1" :variant="s.can_join && !joining ? 'secondary' : 'primary'" data-testid="share-take" @click="taking = true">
                        {{ s.taken ? 'Noch einmal einplanen' : 'Übernehmen' }}
                    </AppButton>
                </div>
                <p v-if="s.challenge && s.can_take" class="text-[13px] text-ink-3">
                    Herausforderung: nach dem Lauf steht hier, wie genau ihr die Einheit getroffen habt.
                </p>
            </template>

            <!-- Wer kommt, wer hat übernommen -->
            <section v-if="s.people?.length" class="space-y-2">
                <h2 class="text-[13px] font-semibold uppercase tracking-wide text-ink-3">Dabei</h2>
                <div class="rounded-card bg-surface">
                    <div v-for="(p, i) in s.people" :key="i" class="flex items-center gap-2.5 px-4 py-2.5" :class="i > 0 ? 'border-t border-line' : ''">
                        <UserAvatar :user="{ initials: p.initials, avatar: p.avatar, name: p.first }" size="sm" />
                        <span class="flex-1 text-[16px] text-ink">{{ p.first }}</span>
                        <span class="text-[14px] text-ink-2">{{ [p.joining ? 'kommt' : null, p.taken ? 'hat übernommen' : null].filter(Boolean).join(' · ') }}</span>
                    </div>
                </div>
            </section>

            <section v-if="s.results?.length" class="space-y-2">
                <h2 class="text-[13px] font-semibold uppercase tracking-wide text-ink-3">Herausforderung</h2>
                <div class="rounded-card bg-surface">
                    <div v-for="(r, i) in s.results" :key="i" class="flex items-center gap-2.5 px-4 py-2.5" :class="i > 0 ? 'border-t border-line' : ''">
                        <span class="w-5 text-[15px] font-semibold tabular-nums text-ink-3">{{ i + 1 }}</span>
                        <UserAvatar :user="{ initials: r.initials, avatar: r.avatar, name: r.first }" size="sm" />
                        <span class="flex-1 text-[16px] text-ink">{{ r.first }}</span>
                        <span class="text-[17px] font-bold tabular-nums text-ink">{{ r.score }}</span>
                    </div>
                </div>
            </section>
        </div>

        <TakeSheet :show="taking" :token="s.token" :initial="initial" @close="taking = false" @taken="taken" />
    </div>
</template>
