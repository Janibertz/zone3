<script setup>
/**
 * Die Einheit von heute als Foto-Aufmacher (Mockup „Zone3 mit mehr Leben“,
 * Jan am 10.11.2026: „Das gefällt mir!!!! Übernehmen!“). Das Foto passt
 * zur Art der Einheit, darüber in Weiß Typ, Titel, drei große Zahlen und
 * der Ablauf als Band in Zonenfarben. Knöpfe kommen über den Slot.
 *
 * Am Telefon seit 23.12.2026 nach dem Mockup „Zone3 mutig“: oben das Foto,
 * unten eine schräg angeschnittene Fläche in der Farbe der Einheit mit
 * dunkler Schrift, Zahlen groß mit der Einheit darunter, der Ablauf in
 * Dunkel. `--hero-fill`/`--hero-ink`/`--hero-on` tragen die Farben, die
 * Knöpfe im Slot (`hero-btn` in app.css) lesen sie. Ab `lg` bleibt der
 * Aufmacher, wie er war, bis der Desktop sein eigenes Mockup hat.
 */
import { computed } from 'vue';
import { paceValue, sessionType, sportName, stepBand, swimSummary, withDayPart, zoneSpan } from '@/Composables/useSessionTypes';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { heroPhoto } from '@/Composables/useMomentPhotos';
import { fmtNum } from '@/Composables/useFormat';
import { activityType } from '@/Composables/useActivityTypes';

const props = defineProps({
    session:  { type: Object, required: true },
    /** „Woche 3 von 22 · Aufbau“ oben rechts. */
    context:  { type: String, default: null },
    /** „Erledigt“, „Vorschlag“ … neben dem Typ. */
    badge:    { type: String, default: null },
    /** Am Telefon randlos bis unter die Statusleiste, Kopf (Slot „top“) im Foto. */
    immersive: { type: Boolean, default: false },
    /** Im Slider: die Reihe selbst reicht bis an den Rand, die Folie nicht. */
    flush: { type: Boolean, default: false },
    /** Vorschau ab `lg` (Board „Desktop · Heute“): Foto links, schräge Farbfläche rechts. */
    desk: { type: Boolean, default: false },
});

const meta  = computed(() => sessionType(props.session.type, props.session.sport_type));
const photo = computed(() => heroPhoto(props.session.type, props.session.sport_type));
const rest  = computed(() => props.session.type === 'rest');
const RIDES = ['Ride', 'VirtualRide'];
const ride  = computed(() => RIDES.includes(props.session.sport_type));

const chip = computed(() => {
    const zone = zoneSpan(props.session);
    // Eine Trainingspause heißt „Pause“, nicht „Ruhetag“ (Jan, 04.12.2026).
    if (props.session.pause) return 'Pause';
    const label = withDayPart(props.session.activity_type ? activityType(props.session.activity_type).label
        : sportName(props.session.sport_type) ?? meta.value.label, props.session);
    return zone && !rest.value ? `${label} · Zone ${zone}` : label;
});

/** Typfarbe als Fläche; auf Grau (Ruhetag) steht Weiß, sonst Schwarz. */
const chipClass = computed(() => [meta.value.dot, meta.value.accent === 'neutral' ? 'text-white' : 'text-black']);

/** Erledigt mit Route: die Strecke auf Dunkel wie unter „Zuletzt“ statt des Fotos. */
const route = computed(() => props.session.path || null);

const numbers = computed(() => {
    const s = props.session;
    if (rest.value) return [];
    const out = [];
    // Gemessen (erledigt): was die Uhr aufgezeichnet hat, auch beim Rad die Strecke.
    if (s.measured) {
        if (s.distance_km) out.push({ label: 'Strecke', value: fmtNum(Number(s.distance_km)), unit: 'km' });
        if (s.duration_min) out.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
        const p = paceValue(s.pace_target);
        if (p) out.push({ label: 'Pace', value: p, unit: '/km' });
        if (s.hr && out.length < 3) out.push({ label: 'Puls', value: String(s.hr), unit: 'bpm' });
        return out.slice(0, 3);
    }
    // Schwimmen (Paket 4): Meter und Tempo je 100 m aus den Abschnitten.
    const swim = swimSummary(s.steps);
    if (swim) {
        if (swim.meters) out.push({ label: 'Strecke', value: fmtNum(swim.meters, 0), unit: 'm' });
        if (s.duration_min) out.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
        if (swim.pace) out.push({ label: 'Tempo', value: swim.pace, unit: '/100 m' });
        return out;
    }
    if (s.distance_km && !ride.value) out.push({ label: 'Strecke', value: fmtNum(Number(s.distance_km)), unit: 'km' });
    if (s.duration_min) out.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
    const pace = paceValue(s.pace_target);
    if (pace && !ride.value) out.push({ label: 'Pace', value: pace, unit: '/km' });
    return out.slice(0, 3);
});

const band = computed(() => stepBand(props.session.steps));

/** Farben der Fläche am Telefon: nur der Ruhetag (grau) trägt helle Schrift. */
const colors = computed(() => {
    const light = meta.value.accent === 'neutral';
    return {
        '--hero-fill': meta.value.hex, '--hero-ink': light ? '#FFFFFF' : '#0B0B12', '--hero-on': light ? '#0B0B12' : '#FFFFFF',
        '--hero-sticker': light ? '#FFFFFF' : meta.value.hex, '--hero-ghost': 'transparent', '--hero-line': light ? '#FFFFFF' : '#0B0B12', '--hero-blur': 'none',
    };
});

/** Kurz über dem Titel: „Tempolauf · Z2–4“. */
const eyebrow = computed(() => chip.value.replace(' · Zone ', ' · Z'));
</script>

<template>
    <section v-if="desk" data-testid="bold-hero-desk"
        class="hero-desk relative isolate overflow-hidden rounded-[32px] bg-[color:var(--hero-fill)] text-[color:var(--hero-ink)]"
        :style="colors" :aria-label="`Heute: ${session.title}`">
        <!-- Links das Foto bzw. die gelaufene Strecke, rechts die Fläche in der Farbe der Einheit. -->
        <div class="absolute inset-y-0 left-0 w-1/2 overflow-hidden" aria-hidden="true">
            <template v-if="route">
                <div class="absolute inset-0 bg-[#0B0E12]" />
                <svg viewBox="0 0 300 200" preserveAspectRatio="xMidYMid meet" class="absolute left-[6%] top-[19%] h-[62%] w-[66%]">
                    <path :d="route" fill="none" stroke="#0A84FF" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" opacity=".25" />
                    <path :d="route" fill="none" stroke="#64B5FF" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
            </template>
            <img v-else :src="photo.src" alt="" class="h-full w-full object-cover" :style="{ objectPosition: photo.pos }" />
        </div>
        <div class="absolute inset-y-0 left-[36%] right-0 bg-[color:var(--hero-fill)]" aria-hidden="true"
            style="clip-path: polygon(18% 0, 100% 0, 100% 100%, 0 100%);" />

        <p v-if="context" class="absolute left-6 top-[22px] max-w-[38%] truncate rounded-full bg-[#0B0B12] px-3.5 py-2 text-[13px] font-extrabold text-white">{{ context }}</p>
        <div v-if="$slots.sticker" class="absolute bottom-[26px] left-[30px]"><slot name="sticker" /></div>

        <div class="relative z-[1] ml-[48%] mr-7 flex min-h-[380px] min-w-0 flex-col pb-7 pt-[30px] max-xl:min-h-[340px]">
            <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span class="text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</span>
                <span v-if="badge" class="inline-flex h-[22px] items-center rounded-full bg-[color:var(--hero-ink)] px-2 text-[11px] font-extrabold text-[color:var(--hero-fill)]">{{ badge }}</span>
            </p>
            <h2 class="mt-2.5 line-clamp-3 shrink-0 hyphens-auto font-black leading-none tracking-[-0.045em] [overflow-wrap:break-word]" lang="de"
                :class="session.title.length > 26 ? 'text-[32px]' : (session.title.length > 16 ? 'text-[38px]' : 'text-[46px] max-xl:text-[40px]')">{{ session.title }}</h2>
            <p v-if="rest" class="mt-3 line-clamp-3 text-[16px] font-semibold leading-[22px]">{{ session.readiness_rest || session.pause ? session.description : 'Erholung gehört zum Training. Genieß den freien Tag.' }}</p>
            <p v-else-if="session.description && session.intro" class="mt-3 line-clamp-2 text-[15px] font-semibold leading-5">{{ session.description }}</p>
            <div v-if="numbers.length" class="mt-5 flex shrink-0 flex-wrap gap-x-[26px] gap-y-2 max-xl:mt-4 max-xl:gap-x-5">
                <div v-for="n in numbers" :key="n.label">
                    <p class="whitespace-nowrap font-black tabular-nums leading-none tracking-[-0.05em]"
                        :class="n.value.length > 7 ? 'text-[32px]' : 'text-[50px] max-xl:text-[36px]'">{{ n.value }}</p>
                    <p class="mt-1 text-[13px] font-extrabold">{{ n.unit }}</p>
                </div>
            </div>
            <div class="min-h-4 flex-1" />
            <StepProfile v-if="band.length" :steps="session.steps" tone="ink" :height="44" :gap="3" />
            <div v-if="$slots.default" class="mt-4"><slot /></div>
        </div>
    </section>

    <section v-else class="relative isolate overflow-hidden bg-black text-white lg:rounded-[28px]"
        :class="immersive ? (flush ? 'max-lg:rounded-none rounded-[28px]' : 'max-lg:-mx-4 max-lg:rounded-none rounded-[28px]') : 'rounded-[28px]'"
        :style="colors" :aria-label="`Heute: ${session.title}`">
        <template v-if="route">
            <div class="absolute inset-0 -z-10 bg-[#0B0E12]" aria-hidden="true" />
            <svg viewBox="0 0 300 200" preserveAspectRatio="xMidYMid slice" aria-hidden="true" class="absolute inset-0 -z-10 h-full w-full">
                <g fill="none" stroke="#1C232C" stroke-width="1.1">
                    <path d="M-10 40 C60 30 120 70 200 50 S300 20 320 35" />
                    <path d="M-10 120 C70 130 140 90 220 120 S300 160 320 140" />
                    <path d="M-10 180 C80 170 150 195 230 175 S300 165 320 185" />
                    <path d="M70 -10 C60 65 100 130 80 210" />
                    <path d="M215 -10 C225 75 195 140 225 210" />
                </g>
            </svg>
            <!-- Die Route nie beschneiden: „meet“ im freien Raum zwischen Kopf und Titel. -->
            <svg viewBox="0 0 300 200" preserveAspectRatio="xMidYMid meet" aria-hidden="true"
                class="absolute inset-x-6 -z-10 w-[calc(100%-3rem)] max-lg:hidden"
                :class="immersive ? 'top-[calc(env(safe-area-inset-top)+110px)] h-[calc(100%-env(safe-area-inset-top)-110px-300px)] lg:top-16 lg:h-[calc(100%-64px-250px)]' : 'top-14 h-[calc(100%-56px-280px)] lg:h-[calc(100%-56px-250px)]'">
                <path :d="route" fill="none" stroke="#0A84FF" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" opacity=".25" />
                <path :d="route" fill="none" stroke="#64B5FF" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
        </template>
        <template v-else>
            <img :src="photo.src" alt="" aria-hidden="true" class="absolute inset-0 -z-10 h-full w-full object-cover" :style="{ objectPosition: photo.pos }" />
            <div class="absolute inset-0 -z-10 max-lg:hidden" aria-hidden="true"
                style="background: linear-gradient(180deg, rgba(0,0,0,.35) 0%, rgba(0,0,0,0) 22%, rgba(0,0,0,.15) 45%, rgba(0,0,0,.85) 100%);" />
            <div class="absolute inset-0 -z-10 lg:hidden" aria-hidden="true"
                style="background: linear-gradient(180deg, rgba(11,11,18,.55) 0%, rgba(11,11,18,0) 30%);" />
        </template>

        <div class="flex h-full flex-col lg:min-h-[420px] lg:p-8"
            :class="immersive ? 'min-h-[470px] max-lg:pt-[calc(env(safe-area-inset-top)+14px)]' : 'min-h-[440px] max-lg:pt-5'">
            <!-- Telefon, randlos: Datum, „Heute“ und Freunde im Foto -->
            <div v-if="immersive && $slots.top" class="px-5 lg:hidden">
                <slot name="top" />
            </div>

            <!-- Typ und Woche oben (Desktop; am Telefon steht der Typ über dem Titel) -->
            <div class="hidden items-center justify-between gap-3 lg:flex">
                <span class="flex min-w-0 items-center gap-2">
                    <span class="inline-flex h-7 shrink-0 items-center rounded-full px-3 text-[13px] font-bold" :class="chipClass">{{ chip }}</span>
                    <span v-if="badge" class="inline-flex h-7 shrink-0 items-center rounded-full bg-white/20 px-3 text-[13px] font-semibold backdrop-blur-md">{{ badge }}</span>
                </span>
                <span v-if="context" class="truncate text-[13px] font-semibold text-white/85">{{ context }}</span>
            </div>

            <!-- Freiraum fürs Foto; am Telefon sitzt hier der Sticker (nur an Momenten). -->
            <div class="relative flex-1 lg:min-h-0" :class="route ? 'min-h-[230px]' : 'min-h-[132px]'">
                <!-- Telefon: die Strecke füllt den freien Raum über der Farbfläche. -->
                <svg v-if="route" viewBox="0 0 300 200" preserveAspectRatio="xMidYMid meet" aria-hidden="true"
                    class="absolute inset-x-5 top-2 h-[calc(100%-56px)] w-[calc(100%-2.5rem)] lg:hidden">
                    <path :d="route" fill="none" stroke="#0A84FF" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" opacity=".25" />
                    <path :d="route" fill="none" stroke="#64B5FF" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <div v-if="$slots.sticker" class="absolute right-5 top-5 lg:hidden"><slot name="sticker" /></div>
            </div>

            <!-- Telefon: schräge Fläche in der Farbe der Einheit, dunkle Schrift. Desktop: auf dem Foto. -->
            <div class="relative max-lg:flex max-lg:flex-col max-lg:gap-2.5 max-lg:px-5 max-lg:pb-7 max-lg:pt-1 max-lg:text-[color:var(--hero-ink)]">
                <div class="absolute inset-x-0 -top-[68px] bottom-0 -z-[5] bg-[color:var(--hero-fill)] lg:hidden" aria-hidden="true"
                    style="clip-path: polygon(0 68px, 100% 0, 100% 100%, 0 100%);" />

                <!-- Telefon -->
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1 pr-[30%] lg:hidden">
                    <span class="text-[11px] font-extrabold uppercase tracking-[0.08em]">{{ eyebrow }}</span>
                    <span v-if="badge" class="inline-flex h-[22px] items-center rounded-full bg-[color:var(--hero-ink)] px-2 text-[11px] font-extrabold text-[color:var(--hero-fill)]">{{ badge }}</span>
                </p>
                <h2 class="hyphens-auto font-black leading-[0.98] tracking-[-0.045em] [overflow-wrap:break-word] lg:hidden" lang="de"
                    :class="session.title.length > 26 ? 'text-[26px]' : 'text-[34px]'">{{ session.title }}</h2>
                <p v-if="session.description && !rest && session.intro" class="line-clamp-3 text-[15px] font-semibold leading-5 lg:hidden">{{ session.description }}</p>
                <p v-else-if="rest" class="text-[15px] font-semibold leading-5 lg:hidden">{{ session.readiness_rest || session.pause ? session.description : 'Erholung gehört zum Training. Genieß den freien Tag.' }}</p>
                <div v-if="numbers.length" class="flex flex-wrap gap-x-[22px] gap-y-1 lg:hidden">
                    <div v-for="n in numbers" :key="n.label">
                        <p class="whitespace-nowrap font-black tabular-nums leading-none tracking-[-0.05em]" :class="n.value.length > 7 ? 'text-[28px]' : 'text-[40px]'">{{ n.value }}</p>
                        <p class="mt-0.5 text-[12px] font-extrabold">{{ n.unit }}</p>
                    </div>
                </div>
                <StepProfile v-if="band.length" :steps="session.steps" tone="ink" :height="30" :gap="3" class="lg:hidden" />

                <!-- Desktop -->
                <div class="hidden lg:block">
                    <h2 class="text-[52px] font-extrabold leading-[1.05] tracking-[-0.04em] [overflow-wrap:anywhere]">{{ session.title }}</h2>
                    <p v-if="session.description && !rest" class="mt-2.5 line-clamp-2 max-w-xl text-[17px] leading-6 text-white/85">{{ session.description }}</p>
                    <p v-else-if="rest" class="mt-2.5 max-w-xl text-[17px] leading-6 text-white/85">{{ session.readiness_rest || session.pause ? session.description : 'Erholung gehört zum Training. Genieß den freien Tag.' }}</p>
                    <div v-if="numbers.length" class="mt-5 flex flex-wrap gap-x-9 gap-y-2">
                        <div v-for="n in numbers" :key="n.label">
                            <p class="whitespace-nowrap font-rounded font-extrabold tabular-nums tracking-[-0.03em]"
                                :class="n.value.length > 7 ? 'text-[30px] leading-9' : 'text-[40px] leading-[48px]'">
                                {{ n.value }}<span class="ml-1 text-[17px] font-semibold text-white/70">{{ n.unit }}</span>
                            </p>
                            <p class="text-[13px] text-white/70">{{ n.label }}</p>
                        </div>
                    </div>
                    <StepProfile v-if="band.length" :steps="session.steps" tone="hero" :height="24" :gap="3" class="mt-5" />
                </div>

                <div v-if="$slots.default" class="max-lg:mt-0.5 lg:mt-6">
                    <slot />
                </div>
            </div>
        </div>
    </section>
</template>
