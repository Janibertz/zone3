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
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppButton from '@/Components/UI/AppButton.vue';
import CoachBubble from '@/Components/Onboarding/CoachBubble.vue';
import StepBar from '@/Components/Onboarding/StepBar.vue';
import PlanBuildSteps from '@/Components/Plan/PlanBuildSteps.vue';
import FirstPlanReadings from '@/Components/Plan/FirstPlanReadings.vue';
import { fmtNum } from '@/Composables/useFormat';
import { formatMinutes, sessionType, withDayPart } from '@/Composables/useSessionTypes';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import { useBold } from '@/Composables/useBold';
import { useBelowLg } from '@/Composables/useBelowLg';

const props = defineProps({
    event:      { type: Object, required: true },
    coach:      { type: Object, default: null },
    state:      { type: String, default: 'idle' }, // ready | building | idle | failed
    error:      { type: String, default: null },
    progress:   { type: Object, default: null },
    rows:       { type: Array,  default: () => [] },
    // Schritt 6 (nur mit Vorschau, rechnet der Server): drei Karten mit Passt und Ändern statt der Zeilen.
    readings:   { type: Array,  default: null },
    week:       { type: Array,  default: () => [] },
    sentence:   { type: String, default: null },
    starts_on:  { type: String, default: null },
    has_watch:  { type: Boolean, default: false },
    onboarding: { type: Boolean, default: false },
});

// Mutiges Design (Board „Dein Plan steht“): nur in der Vorschau, nur am Telefon.
const newLook = useBold();
const belowLg = useBelowLg();
const bold    = computed(() => newLook.value && belowLg.value);

const ROW_LABELS = { form: 'Form', time: 'Zeit', path: 'Aufbau' };

/** Breite des Balkens: Anteil an der längsten Einheit der Woche, nie unter 58 %. */
const longest = computed(() => Math.max(1, ...props.week.map(s => s.duration_min ?? 0)));
const barWidth = (s) => `${Math.round(Math.max(58, ((s.duration_min ?? 0) / longest.value) * 100))}%`;

const sticker = computed(() => {
    if (props.event.open) return ['12 Wochen', 'im Block'];
    if (!props.event.weeks) return null;
    return [props.event.weeks === 1 ? '1 Woche' : `${props.event.weeks} Wochen`, `bis ${props.event.name}`];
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

    <!-- ── Mutig (Vorschau, Telefon): Board „Dein Plan steht“ ── -->
    <div v-if="bold" class="min-h-screen bg-canvas text-ink" data-bold-first-plan>
        <main class="mx-auto flex max-w-xl flex-col gap-3.5 px-[18px] pb-44 pt-[max(env(safe-area-inset-top),16px)]">
            <StepBar v-if="onboarding" class="mt-3.5" :step="4" bold />

            <template v-if="ready">
                <div class="relative mt-1.5" :class="sticker ? 'pb-8 max-[359px]:pb-14' : ''">
                    <h1 class="text-[60px] font-black leading-[0.9] tracking-[-0.055em] max-[359px]:text-[50px]">Dein Plan<br>steht.</h1>
                    <div v-if="sticker" class="absolute right-0 top-[58px] max-w-[150px] rotate-[8deg] rounded-[14px] bg-sport-long px-3.5 py-3 text-center text-[16px] font-black leading-[1.05] text-[#0B0B12] motion-reduce:rotate-0 max-[359px]:top-[50px] max-[359px]:max-w-[120px] max-[359px]:text-[13px]" lang="de">
                        <span class="block whitespace-nowrap">{{ sticker[0] }}</span>
                        <span class="line-clamp-2 block hyphens-auto break-words">{{ sticker[1] }}</span>
                    </div>
                </div>

                <FirstPlanReadings v-if="readings" :event="event" :readings="readings" bold />
                <dl v-else-if="rows.length" class="rounded-[24px] bg-surface px-4 py-1.5">
                    <div v-for="(row, i) in rows" :key="row.key" class="py-[9px]" :class="i ? 'border-t border-ink/10' : ''">
                        <div class="flex justify-between gap-3 text-[14px] font-extrabold">
                            <dt class="shrink-0 text-ink-3">{{ ROW_LABELS[row.key] ?? '' }}</dt>
                            <dd class="min-w-0 text-right">{{ row.title }}</dd>
                        </div>
                        <p v-if="row.detail" class="mt-0.5 text-right text-[12px] font-semibold leading-snug text-ink-3">{{ row.detail }}</p>
                    </div>
                </dl>

                <template v-if="week.length">
                    <h2 class="text-[22px] font-black leading-none tracking-[-0.03em]">Deine erste Woche</h2>
                    <div class="flex flex-col gap-2" data-testid="first-week">
                        <div v-for="s in week" :key="s.id" class="flex items-center gap-2.5">
                            <span class="w-[44px] shrink-0 text-[13px] font-black text-ink-3">{{ s.day }}</span>
                            <div class="flex min-w-0 items-center justify-between gap-2 rounded-[14px] px-3 py-2.5 text-[14px] font-black"
                                :class="[sessionType(s.type, s.sport_type).dot, sessionType(s.type, s.sport_type).on]" :style="{ width: barWidth(s) }">
                                <span class="min-w-0 truncate">{{ s.title }}</span>
                                <span class="shrink-0 whitespace-nowrap">{{ s.intro && s.duration_min ? `${s.duration_min} min` : amount(s) }}</span>
                            </div>
                        </div>
                    </div>
                </template>
                <p v-else-if="starts_on" class="rounded-[20px] bg-surface px-4 py-3.5 text-[15px] font-semibold leading-snug text-ink-2">
                    Dein Plan beginnt am {{ starts_on }}. Bis dahin steht auf Heute jeden Tag ein Vorschlag.
                </p>

                <div v-if="sentence" class="flex items-start gap-2.5">
                    <CoachAvatar v-if="coach" :coach="coach" class="h-9 w-9 shrink-0 text-[13px]" />
                    <ZoneIcon v-else class="h-9 w-9 shrink-0 !rounded-[12px]" />
                    <p class="min-w-0 rounded-[20px] rounded-tl-[6px] bg-sport-easy px-3.5 py-2.5 text-[15px] font-bold leading-[1.35] text-[#0B0B12]">{{ sentence }}</p>
                </div>
            </template>

            <template v-else-if="failed">
                <h1 class="mt-1.5 text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Das hat nicht geklappt</h1>
                <p class="rounded-[20px] bg-surface px-4 py-3.5 text-[15px] font-semibold leading-snug text-ink-2" role="alert">{{ failed }}</p>
            </template>

            <template v-else>
                <h1 class="mt-1.5 text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Dein Plan entsteht</h1>
                <div class="rounded-[24px] bg-surface">
                    <PlanBuildSteps :progress="progress" :coach-name="coach?.name ?? 'Dein Coach'" />
                </div>
            </template>
        </main>

        <div class="fixed inset-x-0 bottom-0 z-10 bg-canvas">
            <div class="pointer-events-none absolute inset-x-0 -top-6 h-6 bg-gradient-to-t from-canvas to-transparent" aria-hidden="true"></div>
            <div class="mx-auto max-w-xl px-[18px] pb-[max(env(safe-area-inset-bottom),16px)] pt-1">
                <template v-if="ready">
                    <Link :href="route('dashboard')" class="flex h-14 w-full items-center justify-center rounded-full bg-accent text-[18px] font-black text-on-accent transition active:scale-[0.97]">
                        {{ week[0]?.today && week[0]?.run ? 'Zum ersten Lauf' : 'Zu Heute' }}
                    </Link>
                    <Link v-if="!has_watch" :href="route('profile.edit', { section: 'connections' })" class="mt-1 flex h-11 items-center justify-center text-[15px] font-extrabold text-accent">Uhr verbinden</Link>
                </template>
                <template v-else-if="failed">
                    <button type="button" class="flex h-14 w-full items-center justify-center rounded-full bg-accent text-[18px] font-black text-on-accent transition active:scale-[0.97]" @click="build">Noch einmal versuchen</button>
                    <Link :href="route('dashboard')" class="mt-1 flex h-11 items-center justify-center text-[15px] font-extrabold text-accent">Zu Heute</Link>
                </template>
                <Link v-else :href="route('dashboard')" class="flex h-11 items-center justify-center text-[15px] font-extrabold text-accent">Später ansehen, zu Heute</Link>
            </div>
        </div>
    </div>

    <div v-else class="min-h-screen bg-canvas text-ink">
        <!-- Aus dem Onboarding: derselbe Kopf, der Balken ist voll. -->
        <div class="mx-auto max-w-xl px-5 pt-[max(env(safe-area-inset-top),16px)]">
            <StepBar v-if="onboarding" class="mt-3.5 min-h-8" :step="4" />
        </div>

        <main class="mx-auto flex max-w-xl flex-col gap-4 px-5 pb-44 pt-[22px]">
            <!-- ── Der Plan steht ── -->
            <template v-if="ready">
                <h1 class="text-[34px] font-black leading-[1.1] tracking-[-0.035em]">Dein Plan steht</h1>

                <FirstPlanReadings v-if="readings" :event="event" :readings="readings" />
                <ul v-else-if="rows.length" class="space-y-2.5 rounded-card bg-surface px-4 py-3.5">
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
