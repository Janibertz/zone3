<script setup>
/**
 * „Dein Plan steht“ — der erste Plan eines Kontos, ohne Interview
 * (Design-Prüfung, Mockup „Onboarding Plan steht“, Jan 04.12.2026).
 *
 * Die Seite stößt den Bau selbst an (POST, hinter dem Seitenaufruf steht
 * kein Modell), zeigt die echten Stationen (`PlanBuildSteps`) und lädt
 * danach ihre Props neu: woraus der Plan gebaut ist, die erste Woche, ein
 * Satz vom Coach. Steht außerhalb der App-Hülle wie das Onboarding, darum
 * führt jeder Zustand mit einem Knopf nach Heute.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import CoachBubble from '@/Components/Onboarding/CoachBubble.vue';
import StepBar from '@/Components/Onboarding/StepBar.vue';
import PlanBuildSteps from '@/Components/Plan/PlanBuildSteps.vue';
import { fmtNum } from '@/Composables/useFormat';
import { formatMinutes, sessionType, withDayPart } from '@/Composables/useSessionTypes';

const props = defineProps({
    event:      { type: Object, required: true },
    coach:      { type: Object, default: null },
    state:      { type: String, default: 'idle' }, // ready | building | idle | failed
    error:      { type: String, default: null },
    progress:   { type: Object, default: null },
    rows:       { type: Array,  default: () => [] },
    week:       { type: Array,  default: () => [] },
    sentence:   { type: String, default: null },
    starts_on:  { type: String, default: null },
    has_watch:  { type: Boolean, default: false },
    onboarding: { type: Boolean, default: false },
});

const building = ref(props.state === 'building');
const failed   = ref(props.state === 'failed' ? (props.error ?? 'Der Plan konnte nicht erstellt werden.') : '');
const progress = ref(props.progress);
const ready    = computed(() => props.state === 'ready');

let timer = null;

async function build() {
    failed.value   = '';
    building.value = true;
    progress.value = null;
    try {
        await axios.post(route('events.plan.generate', props.event.id));
        poll();
    } catch (e) {
        building.value = false;
        failed.value = e?.response?.data?.error ?? 'Der Plan konnte nicht gestartet werden.';
    }
}

// Der Bau läuft in der Queue. Nachfragen, bis er steht oder scheitert; nach
// sechs Minuten ist Schluss, damit die Seite nie endlos wartet.
function poll() {
    const startedAt = Date.now();
    clearInterval(timer);
    timer = setInterval(async () => {
        if (Date.now() - startedAt > 6 * 60 * 1000) {
            clearInterval(timer);
            building.value = false;
            failed.value = 'Das dauert länger als gedacht. Dein Plan wird weiter gebaut, sieh gleich auf der Planseite nach.';
            return;
        }
        try {
            const { data } = await axios.get(route('events.plan.generate-status', props.event.id));
            if (data.progress) progress.value = data.progress;
            if (data.status === 'ready') {
                clearInterval(timer);
                router.reload({ onFinish: () => { building.value = false; } });
            } else if (data.status === 'failed') {
                clearInterval(timer);
                building.value = false;
                failed.value = data.error ?? 'Der Plan konnte nicht erstellt werden.';
            }
        } catch {
            // Netzaussetzer: weiter fragen, bis die Zeitgrenze greift.
        }
    }, 2500);
}

onMounted(() => {
    if (props.state === 'idle') build();
    else if (props.state === 'building') poll();
});
onBeforeUnmount(() => clearInterval(timer));

/**
 * Rechts in der Zeile: Strecke, sonst Dauer. Der Kennenlernlauf ist nach Zeit
 * geplant und trägt die Minuten schon im Titel — ohne Strecke (noch kein
 * Tempo bekannt) bleibt rechts nichts, sonst stünde „30 min“ zweimal da.
 */
function amount(s) {
    if (s.run && s.distance_km) return `${s.intro ? '~' : ''}${fmtNum(s.distance_km)} km`;
    if (s.intro) return '';
    return s.duration_min ? formatMinutes(s.duration_min) : '';
}

function label(s) {
    return withDayPart(s.sport_label ?? sessionType(s.type).label, s);
}

function title(s) {
    return s.intro && s.duration_min ? `${s.title} · ${s.duration_min} min` : s.title;
}
</script>

<template>
    <Head title="Dein Plan" />

    <div class="min-h-screen bg-canvas text-ink">
        <!-- Aus dem Onboarding: derselbe Kopf, der Balken ist voll. -->
        <div class="mx-auto max-w-xl px-5 pt-[max(env(safe-area-inset-top),16px)]">
            <StepBar v-if="onboarding" class="mt-3.5 min-h-8" :step="4" />
        </div>

        <main class="mx-auto flex max-w-xl flex-col gap-4 px-5 pb-44 pt-[22px]">
            <!-- ── Der Plan steht ── -->
            <template v-if="ready">
                <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Dein Plan steht</h1>

                <ul v-if="rows.length" class="space-y-2.5 rounded-card bg-surface px-4 py-3.5">
                    <li v-for="row in rows" :key="row.key" class="flex items-start gap-2.5">
                        <span class="mt-px flex h-[22px] w-[22px] shrink-0 items-center justify-center rounded-full bg-success-soft text-success-ink" aria-hidden="true">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12.5 4.5 4.5L19 7" /></svg>
                        </span>
                        <span class="min-w-0 text-[15px] leading-snug">
                            <b class="font-semibold">{{ row.title }}</b>
                            <span class="block text-[13px] text-ink-3">{{ row.detail }}</span>
                        </span>
                    </li>
                </ul>

                <section v-if="week.length" class="overflow-hidden rounded-card bg-surface" data-testid="first-week">
                    <h2 class="px-3.5 pb-2 pt-3 text-[13px] font-bold text-ink-3">Deine erste Woche</h2>
                    <div v-for="s in week" :key="s.id"
                        class="flex items-center gap-3 border-t border-line px-3.5 py-3"
                        :class="s.today ? 'bg-accent-soft' : ''">
                        <span class="w-[38px] shrink-0 text-[13px] font-bold" :class="s.today ? 'text-accent-ink' : 'text-ink-3'">{{ s.day }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[12px] font-bold leading-tight" :class="sessionType(s.type).text">{{ label(s) }}</span>
                            <span class="block truncate text-[16px] font-semibold leading-tight">{{ title(s) }}</span>
                        </span>
                        <span class="shrink-0 text-[15px] font-bold tabular-nums">{{ amount(s) }}</span>
                    </div>
                </section>
                <p v-else-if="starts_on" class="rounded-card bg-surface px-4 py-3.5 text-[15px] leading-snug text-ink-2">
                    Dein Plan beginnt am {{ starts_on }}. Bis dahin steht auf Heute jeden Tag ein Vorschlag.
                </p>

                <CoachBubble v-if="sentence" :coach="coach" :text="sentence" />
            </template>

            <!-- ── Der Bau ist gescheitert ── -->
            <template v-else-if="failed">
                <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Das hat nicht geklappt</h1>
                <p class="rounded-card bg-surface px-4 py-3.5 text-[15px] leading-snug text-ink-2" role="alert">{{ failed }}</p>
            </template>

            <!-- ── Der Plan entsteht ── -->
            <template v-else>
                <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Dein Plan entsteht</h1>
                <div class="rounded-card bg-surface">
                    <PlanBuildSteps :progress="progress" :coach-name="coach?.name ?? 'Dein Coach'" />
                </div>
            </template>
        </main>

        <div class="fixed inset-x-0 bottom-0 z-10 bg-canvas">
            <div class="pointer-events-none absolute inset-x-0 -top-6 h-6 bg-gradient-to-t from-canvas to-transparent" aria-hidden="true"></div>
            <div class="mx-auto max-w-xl px-5 pb-[max(env(safe-area-inset-bottom),16px)] pt-1">
                <template v-if="ready">
                    <AppButton block size="lg" class="!h-[54px] !text-[18px] !font-bold" :href="route('dashboard')">
                        {{ week[0]?.today && week[0]?.run ? 'Zum ersten Lauf' : 'Zu Heute' }}
                    </AppButton>
                    <AppButton v-if="!has_watch" variant="plain" block class="mt-2.5" :href="route('profile.edit', { section: 'connections' })">Uhr verbinden</AppButton>
                </template>
                <template v-else-if="failed">
                    <AppButton block size="lg" class="!h-[54px] !text-[18px] !font-bold" @click="build">Noch einmal versuchen</AppButton>
                    <AppButton variant="plain" block class="mt-2.5" :href="route('dashboard')">Zu Heute</AppButton>
                </template>
                <AppButton v-else variant="plain" block :href="route('dashboard')">Später ansehen, zu Heute</AppButton>
            </div>
        </div>
    </div>
</template>
