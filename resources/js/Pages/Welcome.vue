<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref, onMounted, onUnmounted } from 'vue';
import GaugeTile from '@/Components/UI/GaugeTile.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import AppStoreBadge from '@/Components/Brand/AppStoreBadge.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import LandingBold from '@/Components/Landing/Bold/LandingBold.vue';
import { APP_STORE_URL } from '@/appstore';
import { isNativeApp } from '@/Composables/useNativeApp';
import { DONATE_URL } from '@/donate';
import { RepDbCredit } from '@/credits';
import {
    vReveal, vTilt, useRaceProgress, useHeroPointer, useCountTo, HALF_MARATHON_KM,
} from '@/Composables/useLandingMotion';

/**
 * Die Startseite (neu am 19.12.2026, Jan: „mehr coole Animationen und mutig
 * sein“, „darf interaktiv sein und auch wild werden. Sollte wie der Sport auch
 * ein Abenteuer sein.“; Entwurf „Zone3 Startseite mutig“).
 *
 * Aufbau: die Seite ist ein Halbmarathon. Oben läuft eine Leiste mit, die beim
 * Scrollen Kilometer zählt, und jedes Kapitel steht an einem Kilometer — nach
 * den wichtigsten Funktionen der App gegliedert (Jan): Plan, Körper, Coach,
 * Dein Training unter „Ich“, Freunde, Uhren, iPhone-App, über Jan, Ziel.
 * Bewegung in `useLandingMotion.js` und im Stil unten; mit „Bewegung
 * reduzieren“ steht alles still und ist sofort sichtbar.
 *
 * Pflicht (Jan): das App-Store-Abzeichen von Apple und die Links im Fuß.
 *
 * Die Ausschnitte sind nachgebaute Oberfläche, keine Bildschirmfotos: auf
 * einer öffentlichen Seite stünden sonst echte Namen und Werte. Die Zahlen
 * sind Beispiele auf dem Niveau eines Halbmarathons unter zwei Stunden.
 *
 * Strava wird nicht genannt (Stravas API-Richtlinie). Logos: Garmin, COROS,
 * Suunto, Zwift, ROUVY, MyWhoosh, intervals.icu mit Logo (`PartnerLogo`),
 * Apple nur mit „Works with Apple Health“, Apple Watch als Schrift, Polar nur
 * als Name (§7.3, bis zur Zustimmung), WHOOP gar nicht (API Terms 5.2).
 */

// Spenden nur im Browser (Apple/Google: in Apps nur für Gemeinnützige).
const showDonate = !isNativeApp();

// Die iPhone-App nur im Browser bewerben — in der App wäre es Unsinn.
const showApp = !isNativeApp();
const appBilder = [
    { src: '/images/app-store/heute.jpg',  alt: 'Heute auf einen Blick' },
    { src: '/images/app-store/plan.jpg',   alt: 'Ein Plan, der sich nach dir richtet' },
    { src: '/images/app-store/coach.jpg',  alt: 'Dein Coach, jederzeit' },
    { src: '/images/app-store/lauf.jpg',   alt: 'Jeder Lauf genau ausgewertet' },
    { src: '/images/app-store/saison.jpg', alt: 'Die ganze Saison im Blick' },
    { src: '/images/app-store/uhr.jpg',    alt: 'Mit deiner Uhr verbunden' },
];
const appExtras = ['Widgets', 'Live Activity', 'Apple Watch', 'Apple Health'];

const props = defineProps({
    // Mutige Startseite (Jan, 29.12.2026): die Route entscheidet über `BigUpdate`,
    // der alte Stand steht unten im anderen Zweig, bis die Abfrage fällt.
    bold: { type: Boolean, default: false },
    // Halbmarathon-Rechner oben (Jan, 31.12.2026), erst nur mit Vorschau.
    calculator: { type: Boolean, default: false },
    canLogin: { type: Boolean },
    rouvyDirect: { type: Boolean, default: false },
    suunto:      { type: Boolean, default: false },
});

// Die Uhren in Fließtexten, Suunto erst nach der Freischaltung.
const uhren = props.suunto ? 'Garmin, COROS, Suunto, Polar' : 'Garmin, COROS, Polar';

// „Schreib mir einfach" — eine E-Mail, kein Formular (Jan, 28.10.2026).
const KONTAKT = {
    href: 'mailto:jan.anders@zone3.run?subject=' + encodeURIComponent('Frage zu Zone3'),
    label: 'E-Mail schreiben',
    adresse: 'jan.anders@zone3.run',
};

// ── Bewegung ────────────────────────────────────────────────
const scrolled = ref(false);
function onScroll() { scrolled.value = window.scrollY > 40; }
onMounted(() => window.addEventListener('scroll', onScroll, { passive: true }));
onUnmounted(() => window.removeEventListener('scroll', onScroll));

const progress = useRaceProgress();
const km = computed(() => (progress.value * HALF_MARATHON_KM).toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 }));
const finished = computed(() => progress.value > 0.985);

const hero = ref(null);
const pointer = useHeroPointer(hero);

// Prognose zählt von 2:14:30 auf 1:58:12 herunter.
const prognose = useCountTo(2 * 3600 + 14 * 60 + 30, 3600 + 58 * 60 + 12, 2200);
const prognoseText = computed(() => {
    const s = Math.round(prognose.value.value);
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const sec = s % 60;
    return `${h}:${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
});
onMounted(() => setTimeout(prognose.start, 500));

// ── Beispielinhalte ─────────────────────────────────────────
const laufband = ['Laufen', 'Rad', 'Schwimmen', 'Kraft', '80/20', 'Plan auf der Uhr', 'Coach im Chat', 'Freunde', 'Kostenlos'];

const heuteSchritte = [
    { name: 'Einlaufen',           wert: '15 min',    farbe: 'bg-success' },
    { name: '3 × 8 min Schwelle',  wert: '5:22–5:28', farbe: 'bg-warn' },
    { name: 'Auslaufen',           wert: '10 min',    farbe: 'bg-success' },
];

// Die Woche als Säulen, Höhe = Kilometer.
const woche = [
    { tag: 'Mo', art: 'rest',  km: 0 },
    { tag: 'Di', art: 'tempo', km: 8.5 },
    { tag: 'Mi', art: 'easy',  km: 6, heute: true },
    { tag: 'Do', art: 'int',   km: 8 },
    { tag: 'Fr', art: 'rest',  km: 0 },
    { tag: 'Sa', art: 'easy',  km: 5 },
    { tag: 'So', art: 'long',  km: 15 },
];
const saeule = { rest: 'bg-surface-3', tempo: 'bg-warn', easy: 'bg-success', int: 'bg-danger', long: 'bg-info' };

// Dieselben Stufen wie in useRecoveryGauges.js, nur mit Beispielwerten.
const boegen = [
    { icon: 'sleep', label: 'Schlaf', mode: 'fill', value: 58, display: '58', min: 0, max: 100,
      zones: [{ from: 0, to: 60, tone: 'danger' }, { from: 60, to: 80, tone: 'warn' }, { from: 80, to: 90, tone: 'success' }, { from: 90, to: 100, tone: 'accent' }],
      status: { text: 'Schlecht', tone: 'danger' } },
    { icon: 'battery', label: 'Body Battery', mode: 'fill', value: 34, display: '34', min: 0, max: 100,
      zones: [{ from: 0, to: 25, tone: 'danger' }, { from: 25, to: 50, tone: 'warn' }, { from: 50, to: 75, tone: 'sky' }, { from: 75, to: 100, tone: 'accent' }],
      status: { text: 'Niedrig', tone: 'warn' } },
    { icon: 'hrv', label: 'HRV', mode: 'mark', value: 41, display: '41', unit: 'ms', min: 30, max: 80,
      zones: [{ from: 30, to: 48, tone: 'warn' }, { from: 48, to: 66, tone: 'success' }, { from: 66, to: 80, tone: 'warn' }],
      status: { text: 'Unter Normal', tone: 'warn' } },
    { icon: 'heart', label: 'Ruhepuls', mode: 'mark', value: 53, display: '53', unit: 'bpm', min: 38, max: 60,
      zones: [{ from: 38, to: 42, tone: 'warn' }, { from: 42, to: 49, tone: 'success' }, { from: 49, to: 60, tone: 'warn' }],
      status: { text: 'Erhöht', tone: 'warn' } },
];

// Kartenstapel wie unter „Ich“ → Deine Sportarten.
const sportarten = [
    { name: 'Kraft',     wert: '2× pro Woche',      farbe: '#FF9F0A', r: -16, x: -58 },
    { name: 'Schwimmen', wert: 'CSS 1:52 /100 m',   farbe: '#64D2FF', r: -5,  x: -20 },
    { name: 'Rad',       wert: 'FTP 245 W',         farbe: '#BF5AF2', r: 6,   x: 20 },
    { name: 'Laufen',    wert: 'Schwelle 4:21 /km', farbe: '#30D158', r: 17,  x: 58 },
];

// Beispiel-Bestenliste im Freunde-Abschnitt (Plantreue, erfundene Namen).
const plantreue = [
    { platz: 1, name: 'Tim',  text: '11 von 11', pct: 100 },
    { platz: 2, name: 'Du',   text: '9 von 10',  pct: 90, ich: true },
    { platz: 3, name: 'Lena', text: '10 von 12', pct: 83 },
];
const anfeuern = [
    { text: 'Lena: Zieh durch!', farbe: 'bg-success', pos: 'left-[6%]',  delay: '0s' },
    { text: 'Tim: Ich lauf mit', farbe: 'bg-warn',    pos: 'right-[6%]', delay: '1.4s' },
    { text: 'Crew: 9 von 10',    farbe: 'bg-white',   pos: 'left-[34%]', delay: '2.8s' },
];

// „Funktioniert mit“: links die Uhren, rechts Apps und Wege.
const dienste = {
    links: [
        { name: 'GARMIN',      logos: [['garmin', 22]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' },
        { name: 'COROS',       logos: [['coros', 22]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' },
        ...(props.suunto ? [{ name: 'SUUNTO', logos: [['suunto', 20]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' }] : []),
        { name: 'POLAR',       track: 'tracking-[0.14em]', was: 'Läufe, Schlaf, HRV' },
        { name: 'Apple Watch', track: '',                  was: 'Plan auf die Uhr' },
        { name: 'Apple Health', logos: [['apple-health', 30]], was: 'Läufe, Schlaf, HRV · iOS-App' },
    ],
    rechts: [
        { name: 'intervals.icu', logos: [['intervals', 22]], label: true, was: 'Workouts nach Zwift, ROUVY, MyWhoosh' },
        { name: 'ZWIFT',        logos: [['zwift', 20]], was: 'Radeinheiten automatisch, Fahrten zurück' },
        ...(props.rouvyDirect
            ? [
                { name: 'ROUVY',    logos: [['rouvy', 16]], was: 'Radeinheiten automatisch, Fahrten zurück' },
                { name: 'MyWhoosh', logos: [['mywhoosh', 32]], was: 'Über intervals.icu' },
            ]
            : [{ name: 'ROUVY · MyWhoosh', logos: [['rouvy', 14], ['mywhoosh', 28]], was: 'Über intervals.icu' }]),
        { name: 'FIT-Datei',    track: '',                  was: 'Jede Uhr, auch alte Läufe' },
        { name: 'Telegram',     track: '',                  was: 'Der Coach im Messenger' },
    ],
};

// Das Logo-Laufband: nur Marken mit Logo-Erlaubnis als Bild, der Rest als Schrift.
const logoband = [
    { logo: 'garmin', h: 24 },
    { logo: 'coros', h: 22 },
    ...(props.suunto ? [{ logo: 'suunto', h: 20 }] : []),
    { text: 'POLAR', track: 'tracking-[0.14em]' },
    { logo: 'apple-health', h: 34 },
    { text: 'Apple Watch' },
    { logo: 'zwift', h: 22 },
    { logo: 'rouvy', h: 18 },
    { logo: 'intervals', h: 24 },
];
</script>

<template>
    <Head title="Zone3 – Dein KI Running Coach" />

    <!-- Mutig: folgt dem Gerät (Papier/Nacht), darum ohne `dark`. -->
    <LandingBold v-if="bold" :calculator="calculator" :can-login="canLogin" :rouvy-direct="rouvyDirect" :suunto="suunto" />

    <!--
        Alter Stand: `dark` erzwingt die dunklen Design-Tokens der App, unabhängig
        davon, was der Besucher eingestellt hat — genau wie die Story.
    -->
    <div v-else class="lp dark min-h-screen overflow-x-hidden bg-black text-ink">

        <!-- ══ KOPFZEILE mit Laufleiste ═══════════════════════════ -->
        <nav :class="['fixed inset-x-0 top-0 z-50 pt-[env(safe-area-inset-top)] transition duration-300',
                      scrolled ? 'bg-black/75 backdrop-blur-xl' : '']">
            <div class="mx-auto flex h-16 max-w-6xl items-center justify-between px-5">
                <a href="#top" class="flex items-center gap-2.5" aria-label="Zone3">
                    <ZoneIcon class="h-8 w-8" />
                    <Wordmark class="h-[19px] text-white" />
                </a>

                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    <a href="#neu" class="hidden whitespace-nowrap px-2 text-sm font-semibold text-white/80 transition hover:text-white sm:inline">Was ist neu</a>
                    <Link v-if="$page.props.auth.user" :href="route('dashboard')"
                        class="whitespace-nowrap rounded-full bg-accent px-4 py-2 text-sm font-semibold text-on-accent transition hover:opacity-90 active:opacity-80">
                        Dashboard
                    </Link>
                    <!-- Anmelden und Neu-Anmelden sind dieselbe Seite (Apple, Link per Mail). -->
                    <Link v-else-if="canLogin" :href="route('login')"
                        class="whitespace-nowrap rounded-full bg-white px-4 py-2 text-sm font-semibold text-black transition hover:opacity-90 active:scale-[0.98]">
                        Anmelden
                    </Link>
                </div>
            </div>

            <!-- Die Seite als Halbmarathon: Strecke, Läufer, Kilometer. -->
            <div class="mx-auto flex h-6 max-w-6xl items-center gap-3 px-5" aria-hidden="true">
                <div class="relative h-[13px] flex-1">
                    <div class="absolute inset-x-0 top-[5px] h-[3px] rounded-full bg-white/10" />
                    <div class="absolute left-0 top-[5px] h-[3px] rounded-full bg-accent" :style="{ width: `${progress * 100}%` }" />
                    <div class="lp-runner absolute top-0 h-[13px] w-[13px] -translate-x-1/2 rounded-full bg-accent"
                        :style="{ left: `${progress * 100}%` }" />
                </div>
                <span class="w-[5.75rem] shrink-0 whitespace-nowrap text-right font-rounded text-[11px] font-bold tabular-nums text-white/70"
                    :class="scrolled ? 'opacity-100' : 'opacity-0'" style="transition: opacity .3s">
                    <template v-if="finished">Ziel<span class="text-accent">.</span></template>
                    <template v-else>km {{ km }} <span class="text-white/40">/ 21,1</span></template>
                </span>
            </div>
        </nav>

        <!-- ══ AUFMACHER ══════════════════════════════════════════ -->
        <section id="top" ref="hero" class="relative flex min-h-[100svh] items-end overflow-hidden px-5 pb-16 pt-32 sm:pb-24">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div class="lp-kenburns absolute -inset-10"
                    :style="{ transform: `translate3d(${pointer.x.value * -24}px, ${pointer.y.value * -16}px, 0)` }">
                    <img src="/images/login/hero.jpg" alt="" class="h-full w-full object-cover object-[center_35%]" fetchpriority="high" />
                </div>
                <div class="absolute inset-0" style="background: linear-gradient(180deg, rgba(0,0,0,.55) 0%, rgba(0,0,0,.25) 35%, rgba(0,0,0,.72) 72%, #000 100%)" />
                <!-- Lichtfleck folgt der Maus -->
                <div class="absolute inset-0 opacity-70 mix-blend-screen"
                    :style="{ background: `radial-gradient(600px circle at ${pointer.px.value}% ${pointer.py.value}%, rgba(10,132,255,.22), transparent 60%)` }" />
            </div>

            <div class="relative mx-auto flex w-full max-w-6xl flex-wrap items-end justify-between gap-12">
                <div class="min-w-0 flex-[1_1_640px]">
                    <a v-if="showApp" href="#iphone-app"
                        class="lp-fade inline-flex items-center gap-2 rounded-full bg-white/15 py-1.5 pl-1.5 pr-3.5 text-[13px] font-semibold text-white backdrop-blur-md transition hover:bg-white/25 active:scale-[0.98]">
                        <span class="rounded-full bg-accent px-2 py-0.5 text-on-accent text-[11px] font-bold uppercase tracking-wide">Neu</span>
                        Jetzt im App Store
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </a>
                    <p class="lp-fade mt-5 text-[17px] font-semibold text-white/80" style="animation-delay: .05s">Der Coach, der mitläuft.</p>
                    <h1 class="mt-2 text-[11.4vw] font-black leading-[0.9] tracking-[-0.055em] text-white sm:text-[9.6vw] lg:text-[6.6rem]">
                        <span class="lp-line"><span style="animation-delay: .1s">Dein erster</span></span>
                        <span class="lp-line"><span class="lp-outline" style="animation-delay: .22s">Halbmarathon</span></span>
                        <span class="lp-line"><span style="animation-delay: .34s">unter <span class="text-accent">2:00.</span></span></span>
                    </h1>
                    <p class="lp-fade mt-6 max-w-lg text-[18px] font-medium leading-snug text-white/85 sm:text-[20px]" style="animation-delay: .5s">
                        {{ uhren }} oder Apple Watch? Verbinde deine Uhr. Zone3 rechnet deine Tempi,
                        baut den Plan bis zum Renntag und legt jede Einheit morgens auf dein Handgelenk.
                    </p>

                    <div class="lp-fade mt-8 flex flex-col gap-3 sm:flex-row sm:items-center" style="animation-delay: .62s">
                        <a href="#mitmachen"
                            class="lp-glow inline-flex h-14 items-center justify-center rounded-full bg-accent px-8 text-[17px] font-bold text-on-accent transition hover:opacity-90 active:scale-[0.98]">
                            Jetzt kostenlos starten
                        </a>
                        <a href="#so-arbeitet-es"
                            class="inline-flex h-14 items-center justify-center rounded-full bg-white/15 px-8 text-[17px] font-semibold text-white backdrop-blur-md transition hover:bg-white/25 active:scale-[0.98]">
                            So arbeitet es
                        </a>
                    </div>
                    <div class="lp-fade mt-6 flex items-center gap-4" style="animation-delay: .74s">
                        <AppStoreBadge :height="48" />
                        <p class="text-[13px] leading-snug text-white/60">Kostenlos · im Browser<br />und als iPhone-App</p>
                    </div>
                </div>

                <!-- Die Prognose auf der Bahn: ein Punkt dreht seine Runden. -->
                <div class="lp-fade mx-auto shrink-0 lg:mx-0" style="animation-delay: .4s"
                    :style="{ transform: `translate3d(${pointer.x.value * 18}px, ${pointer.y.value * 12}px, 0)` }" aria-hidden="true">
                    <div class="lp-track relative h-[170px] w-[290px] sm:h-[190px] sm:w-[320px]">
                        <div class="absolute inset-0 rounded-full border-[3px] border-dashed border-white/25 bg-black/40 backdrop-blur-md" />
                        <div class="absolute inset-[14px] rounded-full border border-white/10" />
                        <div class="lp-orbit absolute left-0 top-0 h-4 w-4 rounded-full bg-accent shadow-[0_0_24px_6px_rgba(10,132,255,.6)]" />
                        <div class="absolute inset-0 flex flex-col items-center justify-center text-center">
                            <span class="text-[11px] font-bold uppercase tracking-[0.16em] text-white/60">Prognose Halbmarathon</span>
                            <span class="font-rounded text-[44px] font-black tabular-nums tracking-[-0.04em] text-white sm:text-[50px]">{{ prognoseText }}</span>
                            <span class="text-[13px] font-bold text-success">Ziel 1:59:59 · passt</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ LAUFBAND ═══════════════════════════════════════════ -->
        <div class="relative z-10 -my-6 -rotate-[2.5deg] overflow-hidden bg-accent py-4" aria-hidden="true">
            <div class="lp-marquee flex w-max">
                <template v-for="n in 2" :key="n">
                    <span v-for="w in laufband" :key="n + w" class="flex items-center whitespace-nowrap text-[26px] font-black uppercase tracking-[-0.03em] text-black sm:text-[34px]">
                        {{ w }}<span class="mx-6 inline-block h-3 w-3 rounded-full bg-black sm:h-4 sm:w-4" />
                    </span>
                </template>
            </div>
        </div>

        <!-- ══ KM 3 · DER PLAN ════════════════════════════════════ -->
        <section id="so-arbeitet-es" class="scroll-mt-24 px-5 pb-24 pt-32 sm:pt-40">
            <div class="mx-auto grid max-w-6xl items-center gap-12 lg:grid-cols-2 lg:gap-20 [&>*]:min-w-0">
                <div v-reveal class="lp-up">
                    <p class="lp-km" data-km="3">km 3 · Dein Plan</p>
                    <h2 class="lp-h2">
                        <span class="block">Langsam laufen.</span>
                        <span class="block text-white/40">Schneller werden.</span>
                    </h2>
                    <p class="mt-6 max-w-md text-[17px] leading-relaxed text-white/70">
                        80 % locker, 20 % hart — gezählt in Minuten, nicht nur in Einheiten. Der lange
                        Lauf wird vom Renntag rückwärts gerechnet, jede vierte Woche ist leichter, und
                        deine Zeit an jedem Tag wird eingehalten.
                    </p>
                    <div class="mt-8 max-w-md">
                        <div class="flex h-3 gap-1 overflow-hidden rounded-full">
                            <div class="lp-grow-x bg-success" style="flex: 81" />
                            <div class="lp-grow-x bg-warn" style="flex: 19; transition-delay: .5s" />
                        </div>
                        <div class="mt-2 flex justify-between text-[13px] text-white/50">
                            <span><b class="font-rounded tabular-nums text-white">81 %</b> locker</span>
                            <span><b class="font-rounded tabular-nums text-white">19 %</b> hart</span>
                        </div>
                    </div>
                </div>

                <div class="space-y-4">
                    <!-- Die Woche als Säulen -->
                    <div v-reveal class="lp-up rounded-[32px] bg-surface p-6 sm:p-7">
                        <div class="flex items-baseline justify-between">
                            <span class="text-[15px] font-semibold text-white/60">Diese Woche</span>
                            <span class="font-rounded text-[22px] font-black tabular-nums">42,5 <span class="text-[13px] font-semibold text-white/50">km</span></span>
                        </div>
                        <div class="mt-5 flex h-[150px] items-end gap-2 sm:h-[170px]">
                            <div v-for="(w, i) in woche" :key="w.tag" class="flex h-full flex-1 flex-col items-center justify-end gap-2">
                                <div class="lp-bar w-full rounded-[10px]" :class="[saeule[w.art], w.heute ? 'ring-2 ring-white ring-offset-2 ring-offset-surface' : '']"
                                    :style="{ height: `${w.km ? Math.max(14, (w.km / 15) * 100) : 6}%`, transitionDelay: `${i * 0.08}s` }" />
                                <span class="text-[12px] font-semibold" :class="w.heute ? 'text-accent' : 'text-white/45'">{{ w.tag }}</span>
                            </div>
                        </div>
                        <div class="mt-4 flex flex-wrap gap-x-4 gap-y-1 text-[12px] text-white/55">
                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-success" />Locker</span>
                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-warn" />Schwelle</span>
                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-danger" />Intervalle</span>
                            <span><i class="mr-1 inline-block h-2 w-2 rounded-full bg-info" />Langer Lauf</span>
                        </div>
                    </div>

                    <!-- Die Heute-Karte, kippt mit der Maus -->
                    <div v-reveal v-tilt="10" class="lp-up rounded-[32px] bg-surface p-6 sm:p-7" style="transition-delay: .1s">
                        <div class="flex items-center justify-between">
                            <span class="flex items-center gap-2 text-[17px] font-semibold text-warn-ink">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m3.75 13.5 10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />
                                </svg>
                                Tempolauf
                            </span>
                            <span class="rounded-full bg-accent-soft px-3 py-1 text-[13px] font-semibold text-accent-ink">Heute</span>
                        </div>
                        <h3 class="mt-2 text-[26px] font-bold tracking-tight">Schwelle mit Kontrolle</h3>
                        <div class="mt-5 grid grid-cols-[1fr_1fr_1.2fr] gap-3">
                            <div>
                                <p class="text-[13px] text-white/50">Distanz</p>
                                <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em]">8,5</span><span class="ml-1 text-[15px] font-semibold text-white/50">km</span></p>
                            </div>
                            <div>
                                <p class="text-[13px] text-white/50">Dauer</p>
                                <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em]">50</span><span class="ml-1 text-[15px] font-semibold text-white/50">min</span></p>
                            </div>
                            <div>
                                <p class="text-[13px] text-white/50">Tempo</p>
                                <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em]">5:25</span><span class="ml-1 text-[15px] font-semibold text-white/50">/km</span></p>
                            </div>
                        </div>
                        <div class="mt-5 border-t border-line">
                            <div v-for="s in heuteSchritte" :key="s.name" class="flex items-center gap-3 pt-3 text-[15px]">
                                <i class="h-5 w-1 shrink-0 rounded-full" :class="s.farbe" />
                                <span class="flex-1 text-white/70">{{ s.name }}</span>
                                <b class="font-semibold tabular-nums">{{ s.wert }}</b>
                            </div>
                        </div>
                        <div class="mt-4 flex items-center gap-2 border-t border-line pt-4 text-[15px] font-semibold text-success-ink">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="6" y="6" width="12" height="12" rx="3" /><path d="M9 6V3h6v3M9 18v3h6v-3M10 12l1.5 1.5L14.5 10" />
                            </svg>
                            Liegt schon auf deiner Uhr
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ KM 7 · DEIN KÖRPER ═════════════════════════════════ -->
        <section class="px-5 py-24">
            <div class="mx-auto grid max-w-6xl items-center gap-12 lg:grid-cols-2 lg:gap-20 [&>*]:min-w-0">
                <div v-reveal class="lp-up lg:order-2">
                    <p class="lp-km" data-km="7">km 7 · Dein Körper</p>
                    <h2 class="lp-h2">
                        <span class="block">Schlecht</span>
                        <span class="block">geschlafen?</span>
                        <span class="block text-white/40">Er sieht es.</span>
                    </h2>
                    <p class="mt-6 max-w-md text-[17px] leading-relaxed text-white/70">
                        Schlaf, HRV und Ruhepuls von {{ uhren }} oder Apple Health, gemessen gegen
                        deine eigene Grundlinie. Passt die geplante Einheit nicht zur Nacht, kommt ein Vorschlag.
                    </p>
                    <p class="mt-6 text-[24px] font-black tracking-[-0.02em]">
                        Er schlägt vor. <span class="text-accent">Du entscheidest.</span>
                    </p>
                </div>

                <div class="lg:order-1">
                    <div v-reveal class="lp-pop grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <GaugeTile v-for="g in boegen" :key="g.label" v-bind="g" />
                    </div>
                    <div v-reveal v-tilt="8" class="lp-up mt-2 rounded-[32px] bg-surface p-6">
                        <span class="flex items-center gap-2 text-[15px] font-semibold text-accent-ink">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v3m0 12v3M3 12h3m12 0h3M12 7.5c.6 2.4 2.1 3.9 4.5 4.5-2.4.6-3.9 2.1-4.5 4.5-.6-2.4-2.1-3.9-4.5-4.5 2.4-.6 3.9-2.1 4.5-4.5Z" />
                            </svg>
                            Vorschlag vom Coach
                        </span>
                        <div class="mt-3 flex flex-wrap items-center gap-x-3 text-[22px]">
                            <span class="lp-strike text-white/45">5 × 800 m</span>
                            <span class="text-white/45" aria-hidden="true">→</span>
                            <span class="font-black">35 min locker</span>
                        </div>
                        <p class="mt-2 text-[15px] leading-relaxed text-white/70">
                            HRV unter deinem Normalbereich, nur 5:40 h Schlaf. Die Intervalle schieben wir auf Freitag.
                        </p>
                        <div class="mt-4 grid grid-cols-2 gap-2">
                            <span class="flex h-11 items-center justify-center rounded-[14px] bg-surface-2 text-[15px] font-semibold">Ablehnen</span>
                            <span class="flex h-11 items-center justify-center rounded-[14px] bg-[#0071e3] text-[15px] font-semibold text-white">Annehmen</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ KM 11 · DER COACH ══════════════════════════════════ -->
        <section class="relative overflow-hidden px-5 py-28 sm:py-36">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <img src="/images/moments/intervall.jpg" alt="" loading="lazy" class="lp-drift h-full w-full object-cover opacity-45" />
                <div class="absolute inset-0" style="background: linear-gradient(180deg, #000 0%, rgba(0,0,0,.45) 30%, rgba(0,0,0,.55) 70%, #000 100%)" />
            </div>
            <div class="relative mx-auto grid max-w-6xl items-center gap-12 lg:grid-cols-2 lg:gap-20 [&>*]:min-w-0">
                <div v-reveal class="lp-up">
                    <p class="lp-km" data-km="11">km 11 · Dein Coach</p>
                    <h2 class="lp-h2">
                        <span class="block">Schreib ihm.</span>
                        <span class="block text-accent">Er ändert</span>
                        <span class="block text-accent">den Plan.</span>
                    </h2>
                    <p class="mt-6 max-w-md text-[17px] leading-relaxed text-white/75">
                        Im Chat oder auf Telegram. Kein Chatbot, der Ratschläge gibt und es dabei belässt:
                        was du mit ihm ausmachst, steht danach im Plan — und überlebt jede Neuberechnung.
                    </p>
                </div>

                <div v-reveal class="lp-chat space-y-2">
                    <div class="ml-auto max-w-[85%] rounded-[22px] rounded-br-md bg-[#0071e3] px-4 py-3 text-[16px] text-white">
                        Ich möchte am Sonntag einen Longrun über 25 km.
                    </div>
                    <div class="max-w-[90%] rounded-[22px] rounded-bl-md bg-surface/90 px-4 py-3 backdrop-blur-md">
                        <p class="text-[16px] leading-relaxed">
                            Steht drin. Ich habe die Woche drumherum leichter gelegt — Samstag jetzt Ruhetag statt Tempolauf.
                        </p>
                        <span class="mt-2.5 inline-flex items-center gap-1.5 rounded-full bg-warn-soft px-2.5 py-1 text-[12px] font-semibold text-warn-ink">
                            Training angepasst · Sonntag
                        </span>
                    </div>
                    <div class="ml-auto w-fit rounded-[22px] rounded-br-md bg-[#0071e3] px-4 py-3 text-[16px] text-white">
                        Deal. 🙌
                    </div>
                    <div class="flex w-fit items-center gap-1 rounded-[22px] rounded-bl-md bg-surface/90 px-4 py-4 backdrop-blur-md">
                        <i class="lp-dot h-2 w-2 rounded-full bg-white/60" /><i class="lp-dot h-2 w-2 rounded-full bg-white/60" style="animation-delay: .15s" /><i class="lp-dot h-2 w-2 rounded-full bg-white/60" style="animation-delay: .3s" />
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ KM 15 · DEIN TRAINING UNTER „ICH“ ══════════════════ -->
        <section id="neu" class="scroll-mt-24 px-5 py-24">
            <div class="mx-auto max-w-6xl">
                <div v-reveal class="lp-up">
                    <p class="lp-km" data-km="15">km 15 · Neu im Dezember</p>
                    <h2 class="lp-h2">
                        <span class="block">Dein Training.</span>
                        <span class="block lp-outline">Ein Griff.</span>
                    </h2>
                    <p class="mt-6 max-w-xl text-[17px] leading-relaxed text-white/70">
                        Unter „Ich“ liegt alles, was dein Plan von dir wissen muss: deine Woche als Ring,
                        jede Sportart als eigene Karte und eine Suche, die die FTP findet, bevor du fertig getippt hast.
                    </p>
                </div>

                <div class="mt-12 grid gap-3 sm:grid-cols-3">
                    <!-- Wochenring -->
                    <div v-reveal v-tilt="10" class="lp-up flex flex-col rounded-[32px] bg-surface p-6">
                        <span class="text-[13px] font-semibold text-white/55">Deine Woche</span>
                        <div class="relative mx-auto my-6 h-[150px] w-[150px]">
                            <svg viewBox="0 0 120 120" class="h-full w-full -rotate-90" aria-hidden="true">
                                <circle cx="60" cy="60" r="50" fill="none" stroke="rgba(255,255,255,.08)" stroke-width="12" />
                                <circle class="lp-ring" cx="60" cy="60" r="50" fill="none" stroke="#0A84FF" stroke-width="12" stroke-linecap="round" pathLength="100" />
                            </svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center">
                                <span class="font-rounded text-[34px] font-black tabular-nums tracking-[-0.03em]">5:30</span>
                                <span class="text-[12px] text-white/55">Stunden · 5 Tage</span>
                            </div>
                        </div>
                        <p class="mt-auto text-[15px] font-semibold">Streich einen Tag. <span class="text-white/50">Der Plan rechnet neu.</span></p>
                    </div>

                    <!-- Sportarten-Fächer -->
                    <div v-reveal v-tilt="10" class="lp-up lp-fan flex flex-col rounded-[32px] bg-surface p-6" style="transition-delay: .08s">
                        <span class="text-[13px] font-semibold text-white/55">Deine Sportarten</span>
                        <div class="relative mx-auto my-6 h-[170px] w-full">
                            <div v-for="s in sportarten" :key="s.name"
                                class="lp-card absolute bottom-0 left-1/2 h-[150px] w-[118px] rounded-[20px] p-3 text-black"
                                :style="{ background: s.farbe, '--r': s.r + 'deg', '--x': s.x + 'px' }">
                                <span class="block text-[17px] font-black leading-tight">{{ s.name }}</span>
                                <span class="mt-1 block text-[11px] font-bold leading-tight">{{ s.wert }}</span>
                            </div>
                        </div>
                        <p class="mt-auto text-[15px] font-semibold">Jede Sportart. <span class="text-white/50">Eine eigene Seite.</span></p>
                    </div>

                    <!-- Suche -->
                    <div v-reveal v-tilt="10" class="lp-up flex flex-col rounded-[32px] bg-surface p-6" style="transition-delay: .16s">
                        <span class="text-[13px] font-semibold text-white/55">Suchen statt suchen</span>
                        <div class="my-6 space-y-2">
                            <div class="flex items-center gap-2 rounded-[14px] bg-surface-2 px-4 py-3">
                                <svg class="h-4 w-4 text-white/50" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path stroke-linecap="round" d="m20 20-3.5-3.5" /></svg>
                                <span class="lp-type text-[17px] font-semibold">FTP</span>
                            </div>
                            <div class="lp-hit flex items-center justify-between rounded-[14px] bg-surface-2 px-4 py-3">
                                <span>
                                    <span class="block text-[12px] font-bold text-[#D48CF5]">Rad</span>
                                    <span class="text-[17px] font-bold">Deine FTP</span>
                                </span>
                                <span class="font-rounded text-[26px] font-black tabular-nums">245 <span class="text-[13px] font-semibold text-white/55">W</span></span>
                            </div>
                        </div>
                        <p class="mt-auto text-[15px] font-semibold">Tippen. <span class="text-white/50">Da.</span></p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ KM 18 · FREUNDE ════════════════════════════════════ -->
        <section id="freunde" class="scroll-mt-24 px-5 py-24">
            <div class="mx-auto grid max-w-6xl items-center gap-12 lg:grid-cols-2 lg:gap-20 [&>*]:min-w-0">
                <div v-reveal class="lp-up lg:order-2">
                    <p class="lp-km" data-km="18">km 18 · Deine Freunde</p>
                    <h2 class="lp-h2">
                        <span class="block">Sie sehen,</span>
                        <span class="block">was kommt.</span>
                        <span class="block text-success">Und feuern an.</span>
                    </h2>
                    <p class="mt-6 max-w-md text-[17px] leading-relaxed text-white/70">
                        Freunde sehen deine nächste Einheit, wenn du es erlaubst, und feuern dich vorher an.
                        Verabredet euch zum Lauf: Zone3 trägt ihn bei allen in den Plan ein, jeder mit seinem
                        eigenen Tempo. Oder gründet eine Crew mit gemeinsamem Wochenziel.
                    </p>
                    <p class="mt-5 text-[24px] font-black tracking-[-0.02em]">Plantreue zählt. <span class="text-white/40">Nicht das Tempo.</span></p>
                    <p class="mt-4 max-w-md text-[13px] leading-relaxed text-white/45">
                        Tagesform, Puls und was du mit dem Coach besprichst, bleiben immer bei dir.
                    </p>
                </div>

                <div class="space-y-3 lg:order-1">
                    <!-- Anfeuern, mit aufsteigenden Rufen -->
                    <div v-reveal v-tilt="8" class="lp-up relative overflow-hidden rounded-[32px] bg-surface p-5 pt-[124px]">
                        <div class="pointer-events-none absolute inset-x-0 top-0 h-28" aria-hidden="true">
                            <span v-for="a in anfeuern" :key="a.text"
                                class="lp-cheer absolute bottom-2 whitespace-nowrap rounded-full px-3.5 py-2 text-[14px] font-extrabold text-black"
                                :class="[a.farbe, a.pos]" :style="{ animationDelay: a.delay }">{{ a.text }}</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[15px] font-bold text-accent-ink">L</span>
                            <div class="min-w-0 flex-1">
                                <p class="text-[15px] font-semibold">Lena</p>
                                <p class="text-[13px] text-white/50">Steht morgen an</p>
                            </div>
                            <span class="rounded-full bg-warn-soft px-2.5 py-1 text-[12px] font-semibold text-warn-ink">Tempolauf</span>
                        </div>
                        <p class="mt-4 text-[17px] font-bold tracking-[-0.01em]">Schwelle 3 × 10 min</p>
                        <p class="mt-0.5 font-rounded text-[15px] tabular-nums text-white/70">9,5 km · 52 min</p>
                        <span class="mt-4 flex h-11 items-center justify-center rounded-[14px] bg-[#0071e3] text-[15px] font-semibold text-white">Anfeuern</span>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <!-- Zusammen laufen -->
                        <div v-reveal class="lp-up rounded-[32px] bg-surface p-5" style="transition-delay: .08s">
                            <p class="text-[13px] font-semibold text-accent-ink">Zusammen laufen</p>
                            <p class="mt-1 text-[17px] font-bold tracking-[-0.01em]">Sa 9:00 · Maschsee</p>
                            <p class="mt-0.5 text-[14px] text-white/65">Locker, 60 min · Tim und Lena dabei</p>
                            <div class="mt-3 rounded-[14px] bg-surface-2 px-3 py-2">
                                <span class="block text-[12px] text-white/50">Euer gemeinsames Tempo</span>
                                <span class="font-rounded text-[17px] font-bold tabular-nums">5:40–6:10 <span class="text-[12px] font-normal text-white/50">/km</span></span>
                            </div>
                        </div>
                        <!-- Plantreue -->
                        <div v-reveal class="lp-up rounded-[32px] bg-surface px-5 py-2" style="transition-delay: .16s">
                            <div v-for="(r, i) in plantreue" :key="r.name"
                                class="flex items-center gap-3 py-2.5" :class="i ? 'border-t border-line' : ''">
                                <span class="w-4 font-rounded text-[15px] font-semibold tabular-nums text-white/45">{{ r.platz }}</span>
                                <span class="flex-1 text-[15px] font-semibold" :class="r.ich ? 'text-accent-ink' : ''">{{ r.name }}</span>
                                <span class="font-rounded text-[17px] font-bold tabular-nums" :class="r.ich ? 'text-accent-ink' : ''">{{ r.pct }}<span class="ml-0.5 text-[12px] text-white/45">%</span></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ FUNKTIONIERT MIT ═══════════════════════════════════ -->
        <section id="funktioniert-mit" class="relative scroll-mt-24 overflow-hidden py-24">
            <div class="pointer-events-none absolute left-1/2 top-1/2 h-[560px] w-[560px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-accent/20 blur-[130px]" aria-hidden="true" />
            <div v-reveal class="lp-up relative mx-auto max-w-2xl px-5 text-center">
                <p class="lp-km justify-center">Funktioniert mit</p>
                <h2 class="lp-h2">
                    <span class="block">Deine Uhr bleibt.</span>
                    <span class="block text-white/40">Zone3 kommt dazu.</span>
                </h2>
                <p class="mx-auto mt-6 max-w-lg text-[17px] leading-relaxed text-white/70">
                    Egal, womit du läufst: Zone3 holt Läufe, Schlaf und HRV von deiner Uhr und legt
                    den Plan dorthin zurück, wo es geht.
                </p>
            </div>

            <!-- Logo-Laufband -->
            <div class="lp-mask relative mt-12 overflow-hidden" aria-hidden="true">
                <div class="lp-marquee lp-marquee-slow flex w-max items-center">
                    <template v-for="n in 2" :key="n">
                        <span v-for="(l, i) in logoband" :key="n + '-' + i" class="mx-8 flex h-12 items-center sm:mx-11">
                            <PartnerLogo v-if="l.logo" :brand="l.logo" :height="l.h" alt="" />
                            <span v-else class="whitespace-nowrap text-[24px] font-extrabold text-white" :class="l.track">{{ l.text }}</span>
                        </span>
                    </template>
                </div>
            </div>

            <div class="relative mx-auto mt-14 max-w-6xl px-5">
                <div class="grid items-center gap-6 lg:grid-cols-[1fr_auto_1fr] lg:gap-10">
                    <ul class="order-2 grid grid-cols-2 gap-2 sm:gap-3 lg:order-1 lg:grid-cols-1">
                        <li v-for="d in dienste.links" :key="d.name" class="relative flex items-center justify-between gap-3 rounded-2xl bg-surface px-4 py-3 lg:ml-auto lg:w-[300px] lg:rounded-full lg:pl-5 lg:pr-3">
                            <span class="min-w-0">
                                <span v-if="d.logos" class="flex min-h-[32px] items-center gap-2">
                                    <PartnerLogo v-for="[b, h] in d.logos" :key="b" :brand="b" :height="h" :alt="d.label ? '' : null" />
                                    <span v-if="d.label" class="text-[15px] font-extrabold leading-tight sm:text-[17px]">{{ d.name }}</span>
                                </span>
                                <span v-else class="flex min-h-[32px] items-center text-[15px] font-extrabold leading-tight sm:text-[17px]" :class="d.track">{{ d.name }}</span>
                                <span class="block text-[12px] leading-snug text-white/50 lg:truncate">{{ d.was }}</span>
                            </span>
                            <span class="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent lg:flex" aria-hidden="true">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </span>
                            <span class="absolute left-full top-1/2 hidden h-px w-10 border-t border-dashed border-white/30 lg:block" aria-hidden="true" />
                        </li>
                    </ul>

                    <!-- Das Handy in der Mitte, pulsiert wie ein Herz -->
                    <div class="order-1 mx-auto lg:order-2" aria-hidden="true">
                        <div v-tilt="14" class="relative h-[220px] w-[110px] rounded-[28px] bg-line-strong p-[5px] sm:h-[300px] sm:w-[150px] lg:h-[360px] lg:w-[180px] lg:rounded-[34px] lg:p-[6px]">
                            <div class="flex h-full w-full flex-col items-center justify-center gap-3 rounded-[23px] bg-gradient-to-b from-[#0b1a33] to-black lg:gap-4 lg:rounded-[28px]">
                                <div class="absolute top-[12px] h-[14px] w-[44px] rounded-full bg-black lg:top-[14px] lg:h-[18px] lg:w-[56px]" />
                                <ZoneIcon class="lp-beat h-10 w-10 sm:h-14 sm:w-14 lg:h-16 lg:w-16" />
                                <Wordmark class="h-4 text-white lg:h-5" />
                            </div>
                        </div>
                    </div>

                    <ul class="order-3 -mt-4 grid grid-cols-2 gap-2 sm:-mt-3 sm:gap-3 lg:mt-0 lg:grid-cols-1">
                        <li v-for="d in dienste.rechts" :key="d.name" class="relative flex items-center gap-3 rounded-2xl bg-surface px-4 py-3 lg:w-[300px] lg:rounded-full lg:pl-3 lg:pr-5">
                            <span class="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-accent text-on-accent lg:flex" aria-hidden="true">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </span>
                            <span class="min-w-0">
                                <span v-if="d.logos" class="flex min-h-[32px] items-center gap-2">
                                    <PartnerLogo v-for="[b, h] in d.logos" :key="b" :brand="b" :height="h" :alt="d.label ? '' : null" />
                                    <span v-if="d.label" class="text-[15px] font-extrabold leading-tight sm:text-[17px]">{{ d.name }}</span>
                                </span>
                                <span v-else class="flex min-h-[32px] items-center text-[15px] font-extrabold leading-tight sm:text-[17px]" :class="d.track">{{ d.name }}</span>
                                <span class="block text-[12px] leading-snug text-white/50 lg:truncate">{{ d.was }}</span>
                            </span>
                            <span class="absolute right-full top-1/2 hidden h-px w-10 border-t border-dashed border-white/30 lg:block" aria-hidden="true" />
                        </li>
                    </ul>
                </div>

                <p class="mt-10 text-center text-[13px] text-white/45">
                    Alle Namen und Logos gehören ihren Herstellern. Zone3 ist mit ihnen kompatibel, aber nicht verbunden.
                </p>
            </div>
        </section>

        <!-- ══ APP ════════════════════════════════════════════════ -->
        <section v-if="showApp" id="iphone-app" class="relative scroll-mt-24 overflow-hidden py-24 sm:py-28">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div class="absolute -right-40 top-10 h-[560px] w-[560px] rounded-full bg-accent/25 blur-[140px]" />
                <svg class="lp-spin absolute -left-24 top-0 h-[720px] w-[720px] text-white/[0.06]" viewBox="0 0 720 720" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="360" cy="360" r="140" /><circle cx="360" cy="360" r="200" stroke-dasharray="6 14" /><circle cx="360" cy="360" r="260" /><circle cx="360" cy="360" r="320" stroke-dasharray="2 10" />
                </svg>
            </div>

            <div class="relative mx-auto grid max-w-6xl grid-cols-1 gap-10 px-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)] lg:items-center lg:gap-12 [&>*]:min-w-0">
                <div v-reveal class="lp-up">
                    <p class="lp-km">App für iPhone</p>
                    <h2 class="lp-h2">
                        <span class="block">Dein Coach</span>
                        <span class="block">in der Tasche<span class="text-accent">.</span></span>
                    </h2>
                    <p class="mt-6 max-w-md text-[17px] leading-relaxed text-white/70">
                        Die Einheit von heute auf dem Sperrbildschirm, der Plan als Widget und jedes Training
                        auf deiner Uhr, bevor du die Schuhe bindest.
                    </p>
                    <ul class="mt-6 flex flex-wrap gap-2">
                        <li v-for="x in appExtras" :key="x" class="rounded-full bg-surface px-3.5 py-1.5 text-[13px] font-semibold text-white/75">{{ x }}</li>
                    </ul>
                    <div class="mt-8 flex items-center gap-4">
                        <AppStoreBadge :height="56" />
                        <p class="text-[13px] leading-snug text-white/50">Kostenlos<br />fürs iPhone</p>
                    </div>
                </div>

                <!-- Die Bilder aus dem App Store, zum Wischen. -->
                <div class="-mx-5 lg:mx-0 lg:-mr-[calc((100vw-72rem)/2+1.25rem)]">
                    <ul class="no-scrollbar flex snap-x snap-mandatory gap-3 overflow-x-auto px-5 pb-6 pt-4 sm:gap-4 lg:pl-0 lg:pr-10">
                        <li v-for="(b, i) in appBilder" :key="b.src" v-reveal
                            class="lp-up w-[64vw] max-w-[250px] shrink-0 snap-start sm:w-[230px] lg:w-[220px]"
                            :class="i % 2 ? 'lg:mt-10' : ''" :style="{ transitionDelay: `${i * 0.07}s` }">
                            <img v-tilt="12" :src="b.src" :alt="b.alt" width="600" height="1304" loading="lazy" decoding="async"
                                class="block w-full rounded-[26px] ring-1 ring-white/10" />
                        </li>
                    </ul>
                    <p class="px-5 text-[13px] text-white/45 lg:hidden">Wischen für mehr →</p>
                </div>
            </div>
        </section>

        <!-- ══ ÜBER MICH ══════════════════════════════════════════ -->
        <!-- Jan, 25.11.2026: warum es Zone3 gibt und warum es kostenlos ist. In Jans Stimme. -->
        <section id="ueber-mich" class="relative scroll-mt-24 px-5 py-24 sm:py-28">
            <div class="mx-auto grid max-w-6xl grid-cols-1 gap-10 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:gap-16 [&>*]:min-w-0">
                <div v-reveal class="lp-up">
                    <p class="lp-km">Warum Zone3 kostenlos ist</p>
                    <h2 class="lp-h2">
                        <span class="block">Gebaut,</span>
                        <span class="block">weil es sie</span>
                        <span class="block">nicht gab<span class="text-accent">.</span></span>
                    </h2>

                    <!-- Jan beim Hamburg-Marathon, dasselbe Foto wie im ersten Instagram-Beitrag (von Jan). -->
                    <figure v-tilt="6" class="relative mt-8 overflow-hidden rounded-[32px]">
                        <img src="/images/jan/jan-lauf.jpg" alt="Jan beim Hamburg-Marathon" width="900" height="1444" loading="lazy" decoding="async"
                            class="block aspect-[4/5] w-full object-cover object-[30%_35%] lg:aspect-[3/4]" />
                        <div class="absolute inset-x-0 bottom-0 h-1/2 bg-gradient-to-t from-black/80 to-transparent" aria-hidden="true" />
                        <figcaption class="absolute inset-x-0 bottom-0 p-5">
                            <span class="block text-[13px] font-semibold text-white/70">Mein Ziel</span>
                            <span class="block text-[30px] font-black leading-tight tracking-[-0.03em] text-white">Halbmarathon unter 1:30<span class="text-accent">.</span></span>
                        </figcaption>
                    </figure>
                </div>

                <div v-reveal class="lp-up rounded-[32px] bg-surface p-6 sm:p-8 lg:self-start">
                    <p class="text-[22px] font-bold leading-snug tracking-[-0.01em] sm:text-[24px]">
                        „Ich habe lange nach der perfekten Trainings-App gesucht. Gefunden habe ich sie nicht. Also habe ich sie selbst gebaut.“
                    </p>
                    <p class="mt-5 text-[17px] leading-relaxed text-white/70">
                        Ich bin Jan, Läufer aus Hannover und Webentwickler. Ich wollte einen Plan, der sich nach meiner Woche richtet, jede Einheit auf meine Uhr legt
                        und ehrlich sagt, wie es um mein Ziel steht. Daraus ist Zone3 geworden,
                        und damit trainiere ich jeden Tag selbst auf meine 1:30 hin.
                    </p>
                    <p class="mt-4 text-[17px] leading-relaxed text-white/70">
                        Zone3 ist kein Start-up mit Investoren, sondern mein eigenes Projekt.
                        Darum ist es zurzeit kostenlos. Sollte sich das einmal ändern, sage ich es vorher offen an.
                    </p>
                    <div class="mt-7 flex items-center gap-3">
                        <img src="/images/jan/jan-avatar.jpg" alt="" width="160" height="160" class="h-11 w-11 rounded-full object-cover" />
                        <span>
                            <span class="block text-[15px] font-semibold">Jan</span>
                            <span class="block text-[13px] text-white/50">Läufer und Entwickler von Zone3</span>
                        </span>
                    </div>
                    <!-- Bewertungen im App Store (Jan, 25.11.2026). Nur im Browser, in der App fragt Apples eigener Dialog. -->
                    <div v-if="showApp" class="mt-6 flex items-center justify-between gap-4 rounded-2xl bg-surface-2 p-4">
                        <p class="text-[15px] leading-snug text-white/70">
                            <span class="mb-0.5 block text-[15px] tracking-[0.15em] text-warn" aria-hidden="true">★★★★★</span>
                            Gefällt dir Zone3? Eine Bewertung im App Store hilft mir sehr.
                        </p>
                        <a :href="APP_STORE_URL + '?action=write-review'" target="_blank" rel="noopener noreferrer"
                            class="inline-flex h-10 shrink-0 items-center rounded-full bg-accent px-4 text-[15px] font-semibold text-on-accent transition active:scale-[0.98]">
                            Bewerten
                        </a>
                    </div>
                    <p v-if="showDonate" class="mt-6 border-t border-line pt-5 text-[15px] text-white/50">
                        Wer mag, hilft bei den Server- und KI-Kosten:
                        <a :href="DONATE_URL" target="_blank" rel="noopener noreferrer" class="font-semibold text-accent">Zone3 unterstützen</a>
                    </p>
                </div>
            </div>
        </section>

        <!-- ══ KM 21,1 · LOS ══════════════════════════════════════ -->
        <section id="mitmachen" class="relative scroll-mt-20 overflow-hidden px-5 pb-28 pt-[260px] text-center sm:pt-[340px]">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <img src="/images/moments/rennen.jpg" alt="" loading="lazy" class="lp-drift h-full w-full object-cover object-[center_40%] opacity-60" />
                <div class="absolute inset-0" style="background: linear-gradient(180deg, #000 0%, rgba(0,0,0,.35) 25%, rgba(0,0,0,.7) 60%, #000 100%)" />
            </div>
            <div v-reveal class="lp-finish relative mx-auto max-w-4xl">
                <p class="lp-km justify-center" data-km="21.1">km 21,1 · Ziel</p>
                <h2 class="text-[34vw] font-black leading-[0.8] tracking-[-0.07em] text-white sm:text-[11rem] lg:text-[14rem]">Los<span class="text-accent">.</span></h2>
                <p class="mx-auto mt-6 max-w-lg text-[19px] font-medium text-white/85">
                    Deine Uhr. Dein Ziel. In zwei Minuten steht dein Plan.
                </p>
                <p class="mx-auto mt-2 max-w-lg text-[15px] text-white/60">{{ uhren }} oder Apple Watch. Mit Apple oder deiner Mail anmelden. Fragen? Schreib mir einfach.</p>

                <div class="mt-9 flex flex-col items-center justify-center gap-3 sm:flex-row">
                    <Link v-if="canLogin && !$page.props.auth.user" :href="route('login')"
                        class="lp-glow inline-flex h-14 items-center justify-center rounded-full bg-accent px-9 text-[17px] font-bold text-on-accent transition hover:opacity-90 active:scale-[0.98]">
                        Jetzt kostenlos starten
                    </Link>
                    <a :href="KONTAKT.href"
                        class="inline-flex h-14 items-center justify-center rounded-full bg-white/15 px-8 text-[17px] font-semibold text-white backdrop-blur-md transition hover:bg-white/25 active:scale-[0.98]">
                        {{ KONTAKT.label }}
                    </a>
                </div>
                <div class="mt-6 flex justify-center">
                    <AppStoreBadge :height="48" />
                </div>
                <!-- Die Adresse ausgeschrieben: ohne Mail-App am Rechner führt der Knopf ins Leere. -->
                <p class="mt-5 select-text text-[15px] text-white/60">{{ KONTAKT.adresse }}</p>
                <p class="mt-10 text-[13px] font-semibold text-white/50">Kostenlos · ohne Abo · im Browser und als iPhone-App · Apple Health über die iOS-App</p>
            </div>
        </section>

        <footer class="border-t border-line px-5 pt-8 pb-[calc(2rem+env(safe-area-inset-bottom))]">
            <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-3 text-[13px] text-white/50 sm:flex-row">
                <div class="flex flex-col items-center gap-3 sm:items-start">
                    <span>Zone3 · zone3.run</span>
                    <AppStoreBadge :height="40" />
                </div>
                <div class="flex flex-wrap justify-center gap-x-5 gap-y-2">
                    <a href="/ratgeber" class="transition hover:text-white">Ratgeber</a>
                    <a href="/blog" class="transition hover:text-white">Neu in Zone3</a>
                    <a href="/faq" class="transition hover:text-white">FAQ</a>
                    <a v-if="showDonate" :href="DONATE_URL" target="_blank" rel="noopener noreferrer" class="transition hover:text-white">Zone3 unterstützen</a>
                    <Link :href="route('privacy')" class="transition hover:text-white">Datenschutz</Link>
                    <Link :href="route('terms')" class="transition hover:text-white">Nutzungsbedingungen</Link>
                    <Link :href="route('impressum')" class="transition hover:text-white">Impressum</Link>
                    <Link v-if="canLogin" :href="route('login')" class="transition hover:text-white">Anmelden</Link>
                </div>
                <a :href="RepDbCredit.url" target="_blank" rel="noopener noreferrer" class="text-[12px] transition hover:text-white">{{ RepDbCredit.text }}</a>
            </div>
        </footer>
    </div>
</template>

<style scoped>
/*
 * Bewegung der Startseite. Kurven wie in tailwind.config.js:
 * ease-out-strong für Auftritte, ease-in-out-strong für Umformen, linear für
 * Dauerbewegung. Nie ease-in. Unten der Block für „Bewegung reduzieren“.
 */
/*
 * Die Startseite behält ihre abgenommenen Farben (19.12.2026, Jan: „passt so“):
 * das mutige Design der App (23.12.2026) stellt Akzent und Grund um, hier gelten
 * die dunklen Werte von vorher weiter.
 */
.lp.dark {
    --z-bg:              0   0   0;
    --z-surface:        28  28  30;
    --z-surface-2:      44  44  46;
    --z-surface-3:      58  58  60;
    --z-border:         56  56  58;
    --z-border-strong:  84  84  88;
    --z-ink:           255 255 255;
    --z-ink-2:         174 174 178;
    --z-ink-3:         142 142 147;
    --z-accent:         10 132 255;
    --z-accent-soft:    10  38  74;
    --z-accent-ink:    100 170 255;
    --z-success:        48 209  88;
    --z-success-soft:   14  46  24;
    --z-success-ink:   110 225 140;
    --z-warn:          255 159  10;
    --z-warn-soft:      58  38   8;
    --z-warn-ink:      255 190  90;
    --z-danger:        255  69  58;
    --z-danger-soft:    64  18  16;
    --z-danger-ink:    255 130 120;
    --z-info:           94  92 230;
    --z-info-soft:      30  30  66;
    --z-info-ink:      160 158 255;
    --z-form:          255  55  95;
    --z-fitness:       191  90 242;
    --z-shadow-card:  0 0 #0000;
    --z-shadow-sheet: 0 -8px 40px rgb(0 0 0 / 0.7);
    --z-shadow-bar:   0 -0.5px 0 rgb(255 255 255 / 0.14);
    --z-accent-text: 10 132 255;
    --z-on-accent: 255 255 255;
    --z-brand: 10 132 255;
}
.lp { --out: cubic-bezier(0.23, 1, 0.32, 1); --inout: cubic-bezier(0.77, 0, 0.175, 1); }

.lp-h2 {
    margin-top: .5rem;
    font-size: clamp(2.9rem, 9.5vw, 5.6rem);
    line-height: .9;
    font-weight: 900;
    letter-spacing: -0.055em;
}
.lp-km {
    display: flex;
    align-items: center;
    gap: .5rem;
    font-size: 13px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .14em;
    color: #0A84FF;
}
.lp-km::before {
    content: '';
    width: 10px; height: 10px;
    border-radius: 999px;
    background: #0A84FF;
    box-shadow: 0 0 0 4px rgba(10, 132, 255, .25);
}
.lp-outline {
    color: transparent;
    -webkit-text-stroke: 2px #fff;
}
@media (min-width: 1024px) { .lp-outline { -webkit-text-stroke-width: 3px; } }

/* Aufmacher: Zeilen steigen aus einer Maske, der Rest blendet ein. */
.lp-line { display: block; overflow: hidden; padding-bottom: .06em; }
.lp-line > span { display: inline-block; animation: lp-rise 1s var(--out) both; }
@keyframes lp-rise { from { transform: translateY(105%); } to { transform: none; } }
.lp-fade { animation: lp-fadeup .9s var(--out) both; }
@keyframes lp-fadeup { from { opacity: 0; transform: translateY(18px); } to { opacity: 1; transform: none; } }

.lp-kenburns { transition: transform .6s var(--out); }
.lp-kenburns img { animation: lp-kb 22s ease-in-out infinite alternate; }
@keyframes lp-kb { from { transform: scale(1.04); } to { transform: scale(1.16) translate(-2%, -1%); } }

/* Der Punkt auf der Bahn. */
.lp-track { --w: 290px; --h: 170px; }
@media (min-width: 640px) { .lp-track { --w: 320px; --h: 190px; } }
.lp-orbit {
    offset-path: inset(0 round 999px);
    offset-anchor: center;
    animation: lp-orbit 6s linear infinite;
}
@keyframes lp-orbit { from { offset-distance: 0%; } to { offset-distance: 100%; } }

.lp-runner { box-shadow: 0 0 0 4px rgba(10, 132, 255, .25), 0 0 16px rgba(10, 132, 255, .8); }

.lp-glow { animation: lp-glow 2.6s ease-in-out infinite; }
@keyframes lp-glow {
    0%, 100% { box-shadow: 0 0 0 0 rgba(10, 132, 255, .55); }
    50% { box-shadow: 0 0 0 14px rgba(10, 132, 255, 0); }
}

.lp-marquee { animation: lp-marquee 26s linear infinite; }
.lp-marquee-slow { animation-duration: 38s; }
@keyframes lp-marquee { from { transform: translateX(0); } to { transform: translateX(-50%); } }
.lp-mask { mask-image: linear-gradient(90deg, transparent, #000 12%, #000 88%, transparent); }

.lp-drift { animation: lp-kb 30s ease-in-out infinite alternate; }
.lp-spin { animation: lp-spin 80s linear infinite; }
@keyframes lp-spin { to { transform: rotate(360deg); } }
.lp-beat { animation: lp-beat 1.6s var(--out) infinite; }
@keyframes lp-beat { 0%, 60%, 100% { transform: scale(1); } 15% { transform: scale(1.12); } 30% { transform: scale(.98); } 45% { transform: scale(1.06); } }

/* Auftritte beim Scrollen. */
.lp-reveal.lp-up { opacity: 0; transform: translateY(40px); transition: opacity .8s var(--out), transform .9s var(--out); }
.lp-reveal.lp-up.is-in { opacity: 1; transform: none; }
.lp-reveal.lp-pop > * { opacity: 0; transform: scale(.85) translateY(16px); transition: opacity .6s var(--out), transform .7s var(--out); }
.lp-reveal.lp-pop.is-in > * { opacity: 1; transform: none; }
.lp-reveal.lp-pop.is-in > :nth-child(2) { transition-delay: .08s; }
.lp-reveal.lp-pop.is-in > :nth-child(3) { transition-delay: .16s; }
.lp-reveal.lp-pop.is-in > :nth-child(4) { transition-delay: .24s; }

/* Kippen: Variablen kommen aus vTilt. */
.lp-tilt {
    transform: perspective(900px) rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg));
    transition: transform .5s var(--out), opacity .8s var(--out);
    will-change: transform;
}
.lp-reveal.lp-up.lp-tilt:not(.is-in) { transform: translateY(40px); }

/* Säulen der Woche und der 80/20-Balken wachsen beim Auftritt. */
.lp-bar { transform: scaleY(0); transform-origin: bottom; transition: transform 1s var(--out); }
.is-in .lp-bar { transform: scaleY(1); }
.lp-grow-x { transform: scaleX(0); transform-origin: left; transition: transform 1.2s var(--out); }
.is-in .lp-grow-x { transform: scaleX(1); }

/* Coach-Vorschlag: die alte Einheit wird durchgestrichen. */
.lp-strike {
    background: linear-gradient(#FF453A, #FF453A) no-repeat 0 55% / 0 3px;
    transition: background-size .8s var(--out) .5s;
}
.is-in .lp-strike { background-size: 100% 3px; }

/* Chat: Blasen kommen nacheinander. */
.lp-chat > * { opacity: 0; transform: translateY(16px) scale(.96); transition: opacity .5s var(--out), transform .6s var(--out); }
.lp-chat.is-in > * { opacity: 1; transform: none; }
.lp-chat.is-in > :nth-child(1) { transition-delay: .1s; transform-origin: right bottom; }
.lp-chat.is-in > :nth-child(2) { transition-delay: .9s; transform-origin: left bottom; }
.lp-chat.is-in > :nth-child(3) { transition-delay: 1.8s; transform-origin: right bottom; }
.lp-chat.is-in > :nth-child(4) { transition-delay: 2.4s; }
.lp-dot { animation: lp-dot 1.2s ease-in-out infinite; }
@keyframes lp-dot { 0%, 60%, 100% { opacity: .35; transform: none; } 30% { opacity: 1; transform: translateY(-3px); } }

/* Wochenring füllt sich. */
.lp-ring { stroke-dasharray: 0 100; transition: stroke-dasharray 1.6s var(--out) .2s; }
.is-in .lp-ring { stroke-dasharray: 78 100; }

/* Sportarten fächern auf, beim Darüberfahren weiter. */
.lp-card {
    transform: translateX(-50%) rotate(0deg);
    transform-origin: bottom center;
    transition: transform .9s var(--inout);
    box-shadow: 0 10px 30px rgba(0, 0, 0, .35);
}
.lp-fan.is-in .lp-card { transform: translateX(calc(-50% + var(--x))) rotate(var(--r)); }
@media (hover: hover) and (pointer: fine) {
    .lp-fan.is-in:hover .lp-card { transform: translateX(calc(-50% + var(--x) * 1.35)) rotate(calc(var(--r) * 1.35)) translateY(-8px); }
}

/* Suche tippt „FTP“, dann erscheint der Treffer. */
.lp-type {
    display: inline-block;
    overflow: hidden;
    white-space: nowrap;
    border-right: 2px solid #0A84FF;
    width: 0;
    animation: lp-type 5s steps(3) infinite, lp-caret .8s step-end infinite;
}
@keyframes lp-type { 0%, 8% { width: 0; } 30%, 90% { width: 2.4ch; } 100% { width: 0; } }
@keyframes lp-caret { 50% { border-color: transparent; } }
.lp-hit { animation: lp-hit 5s var(--out) infinite; }
@keyframes lp-hit { 0%, 32% { opacity: 0; transform: translateY(8px); } 40%, 90% { opacity: 1; transform: none; } 100% { opacity: 0; } }

/* Anfeuern: Rufe steigen auf und verblassen. */
.lp-cheer { opacity: 0; animation: lp-cheer 4.2s var(--out) infinite; }
@keyframes lp-cheer {
    0% { opacity: 0; transform: translateY(26px) scale(.8); }
    12%, 70% { opacity: 1; transform: translateY(0) scale(1); }
    100% { opacity: 0; transform: translateY(-34px) scale(.96); }
}

/* Ziel: „Los.“ springt groß herein. */
.lp-finish h2 { opacity: 0; transform: scale(.7); transition: opacity .8s var(--out), transform 1.1s var(--out); }
.lp-finish.is-in h2 { opacity: 1; transform: none; }

@media (prefers-reduced-motion: reduce) {
    .lp-line > span, .lp-fade, .lp-kenburns img, .lp-orbit, .lp-glow, .lp-marquee, .lp-drift,
    .lp-spin, .lp-beat, .lp-dot, .lp-cheer, .lp-hit, .lp-type { animation: none !important; }
    .lp-type { width: auto; border-right: 0; }
    .lp-hit, .lp-cheer { opacity: 1; position: static; display: inline-block; margin: 0 .25rem; }
    .lp-orbit { offset-distance: 12%; }
}
</style>
