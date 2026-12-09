<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ref, onMounted, onUnmounted } from 'vue';
import GaugeTile from '@/Components/UI/GaugeTile.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import AppStoreBadge from '@/Components/Brand/AppStoreBadge.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import { APP_STORE_URL } from '@/appstore';
import { isNativeApp } from '@/Composables/useNativeApp';
import { DONATE_URL } from '@/donate';
import { RepDbCredit } from '@/credits';

// Spenden nur im Browser (Apple/Google: in Apps nur für Gemeinnützige).
const showDonate = !isNativeApp();

// Die iPhone-App bewerben (24.11.2026, Jan): eigener Bereich mit den
// Bildern aus dem App Store, nur im Browser — in der App wäre er Unsinn.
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
    canLogin: { type: Boolean },
    rouvyDirect: { type: Boolean, default: false },
    suunto:      { type: Boolean, default: false },
});

// Beispiel-Bestenliste im Freunde-Abschnitt (Plantreue, erfundene Namen).
const plantreue = [
    { platz: 1, name: 'Tim',  text: '11 von 11', pct: 100 },
    { platz: 2, name: 'Du',   text: '9 von 10',  pct: 90, ich: true },
    { platz: 3, name: 'Lena', text: '10 von 12', pct: 83 },
];

// Die Uhren in Fließtexten, Suunto erst nach der Freischaltung.
const uhren = props.suunto ? 'Garmin, COROS, Suunto, Polar' : 'Garmin, COROS, Polar';

const scrolled = ref(false);
function onScroll() { scrolled.value = window.scrollY > 40; }
onMounted(() => window.addEventListener('scroll', onScroll));
onUnmounted(() => window.removeEventListener('scroll', onScroll));

/**
 * Der Look der Instagram-Story (28.10.2026): große, fette Headlines mit
 * grauem Nachsatz, Kennzahlen groß und die Einheit klein daneben. Wer über
 * die Story kommt, soll hier dasselbe wiederfinden.
 *
 * Die Ausschnitte sind nachgebaute Oberfläche, keine Bildschirmfotos: auf
 * einer öffentlichen Seite stünden sonst echte Namen und Werte, Bilder
 * veralten still, und ein halbes Megabyte PNG kostet Ladezeit. Die Zahlen
 * sind Beispiele, keine echten Trainingsdaten — auf dem Niveau eines
 * Halbmarathons unter zwei Stunden, denn das ist das Ziel der Mehrheit.
 *
 * Strava wird nicht genannt (29.10.2026): Stravas API-Richtlinie verbietet
 * Werbung mit Strava-Bezug ohne schriftliche Zustimmung, und Strava-Daten
 * dürfen nicht in KI. Angesprochen werden Garmin- und COROS-Läufer.
 *
 * Logos (seit 04.12.2026, Jan: „bei allen, damit es einheitlich ist“):
 * Garmin, COROS, Suunto, Zwift, ROUVY, MyWhoosh und intervals.icu mit ihrem
 * offiziellen Logo (`PartnerLogo`). Apple nur mit dem Abzeichen „Works with
 * Apple Health“, die Apple Watch bleibt Schrift. Polar bleibt Schrift, bis
 * Polar schriftlich zustimmt (Logo und Werbung nur mit Zustimmung, §7.3).
 * WHOOP steht hier gar nicht (API Terms 5.2), Strava ebenfalls nicht.
 *
 * „Funktioniert mit“ (13.11.2026, Jan nach dem Vorbild einer anderen
 * Trainings-App): die Dienste rund um ein Handy, nur was
 * Zone3 wirklich anbindet.
 *
 * Mehr Emotion (09.11.2026, Jan): Fotos im Aufmacher und bei „Mitmachen“,
 * dieselben wie auf dem Anmeldebildschirm (Unsplash-Lizenz, lokal).
 */

// „Schreib mir einfach" — eine E-Mail, kein Formular (Jan, 28.10.2026).
const KONTAKT = {
    href: 'mailto:jan.anders@zone3.run?subject=' + encodeURIComponent('Frage zu Zone3'),
    label: 'E-Mail schreiben',
    adresse: 'jan.anders@zone3.run',
};

const heuteSchritte = [
    { name: 'Einlaufen',           wert: '15 min',    farbe: 'bg-success' },
    { name: '3 × 8 min Schwelle',  wert: '5:22–5:28', farbe: 'bg-warn' },
    { name: 'Auslaufen',           wert: '10 min',    farbe: 'bg-success' },
];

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

const woche = [
    { tag: 'Mo', art: 'rest',  text: 'Ruhetag',               km: null },
    { tag: 'Di', art: 'tempo', text: 'Schwelle 3 × 8 min',    km: '8,5' },
    { tag: 'Mi', art: 'easy',  text: 'Locker',                km: '6', heute: true },
    { tag: 'Do', art: 'int',   text: 'Intervalle 5 × 800 m',  km: '8' },
    { tag: 'Fr', art: 'rest',  text: 'Ruhetag',               km: null },
    { tag: 'Sa', art: 'easy',  text: 'Locker + Steigerungen', km: '5' },
    { tag: 'So', art: 'long',  text: 'Langer Lauf',           km: '15' },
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

const punkt = { rest: 'bg-ink-3', tempo: 'bg-warn', easy: 'bg-success', int: 'bg-danger', long: 'bg-info' };
</script>

<template>
    <Head title="Zone3 – Dein KI Running Coach" />

    <!--
        `dark` erzwingt die dunklen Design-Tokens der App, unabhängig davon,
        was der Besucher eingestellt hat — genau wie die Story.
    -->
    <div class="dark min-h-screen overflow-x-hidden bg-canvas text-ink">

        <!-- ══ KOPFZEILE ══════════════════════════════════════════ -->
        <nav :class="['fixed inset-x-0 top-0 z-50 pt-[env(safe-area-inset-top)] transition duration-300',
                      scrolled ? 'bg-canvas/80 backdrop-blur-xl' : '']">
            <div class="mx-auto flex h-16 max-w-5xl items-center justify-between px-5">
                <div class="flex items-center gap-2.5">
                    <ZoneIcon class="h-8 w-8" />
                    <Wordmark class="h-[19px] text-ink" />
                </div>

                <!-- whitespace-nowrap: sonst bricht der Knopftext auf dem Telefon um. -->
                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    <Link v-if="$page.props.auth.user" :href="route('dashboard')"
                        class="whitespace-nowrap rounded-full bg-accent px-4 py-2 text-sm font-semibold text-white transition hover:opacity-90 active:opacity-80">
                        Dashboard
                    </Link>
                    <!-- Anmelden und Neu-Anmelden sind dieselbe Seite (Apple, Link per Mail). -->
                    <Link v-else-if="canLogin" :href="route('login')"
                        class="whitespace-nowrap rounded-full bg-surface-2 px-4 py-2 text-sm font-semibold text-ink transition hover:bg-surface-3 active:bg-surface-3">
                        Anmelden
                    </Link>
                </div>
            </div>
        </nav>

        <!-- ══ AUFMACHER ══════════════════════════════════════════ -->
        <section class="relative px-5 pb-20 pt-28 sm:pt-36">
            <!-- Foto oben, läuft nach unten in den Grund aus. -->
            <div class="pointer-events-none absolute inset-x-0 top-0 h-[640px] sm:h-[760px]" aria-hidden="true">
                <img src="/images/login/hero.jpg" alt="" class="h-full w-full object-cover object-[center_35%] opacity-80" />
                <div class="absolute inset-0" style="background: linear-gradient(to bottom, rgba(0,0,0,0.55) 0%, rgba(0,0,0,0.15) 30%, rgba(0,0,0,0.55) 65%, rgb(var(--z-bg)) 100%);" />
            </div>
            <div class="relative mx-auto grid max-w-5xl items-center gap-12 lg:grid-cols-2 lg:gap-16">
                <div class="pt-[140px] sm:pt-[180px] lg:pt-0">
                    <a v-if="showApp" href="#iphone-app"
                        class="mb-5 inline-flex items-center gap-2 rounded-full bg-white/15 py-1.5 pl-1.5 pr-3.5 text-[13px] font-semibold text-white backdrop-blur-md transition hover:bg-white/25 active:scale-[0.98]">
                        <span class="rounded-full bg-accent px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide">Neu</span>
                        Jetzt im App Store
                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                    </a>
                    <p class="text-[17px] font-semibold text-white/80">Der Coach, der mitläuft.</p>
                    <!--
                        Zwei Blöcke statt <br>: Vue faltet den Zeilenumbruch im
                        Quelltext weg, und ein ausgeblendetes <br> klebte Wörter
                        aneinander.
                    -->
                    <h1 class="mt-2 text-[2.45rem] font-extrabold leading-[0.98] tracking-[-0.04em] sm:text-6xl lg:text-[3.5rem]">
                        <span class="block">Dein erster</span>
                        <span class="block">Halbmarathon</span>
                        <span class="block whitespace-nowrap">unter <span class="text-accent">2 Stunden.</span></span>
                    </h1>
                    <p class="mt-6 max-w-md text-[20px] font-medium leading-snug text-ink-2">
                        {{ uhren }} oder Apple Watch? Verbinde deine Uhr und leg direkt mit deinem Ziel los.
                    </p>
                    <p class="mt-3 max-w-md text-[15px] leading-relaxed text-ink-3">
                        Zone3 rechnet deine Tempi aus und baut einen Plan bis zum Renntag.
                        Jede Einheit liegt morgens schon auf deiner Uhr. Du musst nur laufen.
                    </p>

                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        <a href="#mitmachen"
                            class="inline-flex h-12 items-center justify-center rounded-full bg-accent px-7 font-semibold text-white transition hover:opacity-90 active:scale-[0.98]">
                            Jetzt starten
                        </a>
                        <a href="#so-arbeitet-es"
                            class="inline-flex h-12 items-center justify-center rounded-full bg-surface-2 px-7 font-semibold text-ink transition hover:bg-surface-3 active:scale-[0.98]">
                            Wie es arbeitet
                        </a>
                    </div>
                    <p class="mt-4 text-[13px] text-ink-3">Kostenlos · im Browser und als iPhone-App</p>
                </div>

                <!-- Die Heute-Karte aus dem Dashboard -->
                <div class="rounded-[28px] bg-surface p-6 sm:p-7">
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
                            <p class="text-[13px] text-ink-3">Distanz</p>
                            <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em] sm:text-[34px]">8,5</span><span class="ml-1 text-[15px] font-semibold text-ink-3">km</span></p>
                        </div>
                        <div>
                            <p class="text-[13px] text-ink-3">Dauer</p>
                            <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em] sm:text-[34px]">50</span><span class="ml-1 text-[15px] font-semibold text-ink-3">min</span></p>
                        </div>
                        <div>
                            <p class="text-[13px] text-ink-3">Tempo</p>
                            <p><span class="font-rounded text-[30px] font-bold tabular-nums tracking-[-0.02em] sm:text-[34px]">5:25</span><span class="ml-1 text-[15px] font-semibold text-ink-3">/km</span></p>
                        </div>
                    </div>

                    <div class="mt-5 border-t border-line">
                        <div v-for="s in heuteSchritte" :key="s.name" class="flex items-center gap-3 pt-3 text-[15px]">
                            <i class="h-5 w-1 shrink-0 rounded-full" :class="s.farbe" />
                            <span class="flex-1 text-ink-2">{{ s.name }}</span>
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
        </section>

        <!-- ══ SO ARBEITET ES ═════════════════════════════════════ -->
        <section id="so-arbeitet-es" class="scroll-mt-20 px-5 py-16">
            <div class="mx-auto max-w-5xl space-y-24">

                <!-- 1 — Körper -->
                <div class="grid items-center gap-10 lg:grid-cols-2 lg:gap-16">
                    <div>
                        <p class="text-[17px] font-semibold text-ink-3">Von deiner Uhr, heute 06:42</p>
                        <h2 class="mt-2 text-[2.5rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-5xl">
                            <span class="block">Schlecht geschlafen?</span>
                            <span class="block text-ink-3">Er sieht es.</span>
                        </h2>
                        <p class="mt-5 max-w-md text-[15px] leading-relaxed text-ink-2">
                            Schlaf, HRV und Ruhepuls von {{ uhren }} oder Apple Health, gemessen
                            gegen deine eigene Grundlinie. Passt die geplante Einheit nicht zur
                            Nacht, kommt ein Vorschlag.
                        </p>
                        <p class="mt-6 text-[22px] font-bold tracking-tight">
                            Er schlägt vor. <span class="text-ink-3">Du entscheidest.</span>
                        </p>
                    </div>

                    <div>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <GaugeTile v-for="g in boegen" :key="g.label" v-bind="g" />
                        </div>

                        <div class="mt-2 rounded-[28px] bg-surface p-6">
                            <span class="flex items-center gap-2 text-[15px] font-semibold text-accent-ink">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v3m0 12v3M3 12h3m12 0h3M12 7.5c.6 2.4 2.1 3.9 4.5 4.5-2.4.6-3.9 2.1-4.5 4.5-.6-2.4-2.1-3.9-4.5-4.5 2.4-.6 3.9-2.1 4.5-4.5Z" />
                                </svg>
                                Vorschlag vom Coach
                            </span>
                            <div class="mt-3 flex flex-wrap items-center gap-x-3 text-[20px]">
                                <span class="text-ink-3 line-through decoration-2">5 × 800 m</span>
                                <span class="text-ink-3" aria-hidden="true">→</span>
                                <span class="font-bold">35 min locker</span>
                            </div>
                            <p class="mt-2 text-[15px] leading-relaxed text-ink-2">
                                HRV unter deinem Normalbereich, nur 5:40 h Schlaf. Die Intervalle
                                schieben wir auf Freitag.
                            </p>
                            <div class="mt-4 grid grid-cols-2 gap-2">
                                <span class="flex h-11 items-center justify-center rounded-[14px] bg-surface-2 text-[15px] font-semibold">Ablehnen</span>
                                <span class="flex h-11 items-center justify-center rounded-[14px] bg-[#0071e3] text-[15px] font-semibold text-white">Annehmen</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2 — Die Woche -->
                <div class="grid items-center gap-10 lg:grid-cols-2 lg:gap-16">
                    <div class="lg:order-2">
                        <p class="text-[17px] font-semibold text-ink-3">Diese Woche · 80 % locker, 20 % hart</p>
                        <h2 class="mt-2 text-[2.5rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-5xl">
                            <span class="block">Langsam laufen.</span>
                            <span class="block text-ink-3">Schneller werden.</span>
                        </h2>
                        <p class="mt-5 max-w-md text-[15px] leading-relaxed text-ink-2">
                            Gezählt in Minuten, nicht nur in Einheiten. Der lange Lauf wird vom
                            Renntag rückwärts gerechnet, jede dritte Woche ist leichter, und
                            wie viel Zeit du an welchem Tag hast, wird eingehalten.
                        </p>
                    </div>

                    <div class="lg:order-1">
                        <div class="rounded-[28px] bg-surface px-6 py-1">
                            <div v-for="(w, i) in woche" :key="w.tag"
                                class="flex items-center gap-4 py-3" :class="i ? 'border-t border-line' : ''">
                                <span class="w-7 text-[15px] font-semibold" :class="w.heute ? 'text-accent-ink' : 'text-ink-3'">{{ w.tag }}</span>
                                <i class="h-2 w-2 shrink-0 rounded-full" :class="punkt[w.art]" />
                                <span class="flex-1 truncate text-[15px]" :class="w.art === 'rest' ? 'text-ink-3' : 'font-semibold'">{{ w.text }}</span>
                                <span v-if="w.km" class="font-rounded text-[17px] font-semibold tabular-nums">{{ w.km }}<span class="ml-1 text-[13px] text-ink-3">km</span></span>
                            </div>
                        </div>

                        <div class="mt-4">
                            <div class="flex h-2.5 gap-1 overflow-hidden rounded-full">
                                <div class="bg-success" style="flex: 81" />
                                <div class="bg-warn" style="flex: 19" />
                            </div>
                            <div class="mt-2 flex justify-between text-[13px] text-ink-3">
                                <span><b class="font-rounded tabular-nums text-ink">81 %</b> locker</span>
                                <span><b class="font-rounded tabular-nums text-ink">19 %</b> hart</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3 — Der Coach -->
                <div class="grid items-center gap-10 lg:grid-cols-2 lg:gap-16">
                    <div>
                        <p class="text-[17px] font-semibold text-ink-3">Im Chat oder auf Telegram</p>
                        <h2 class="mt-2 text-[2.5rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-5xl">
                            <span class="block">Schreib ihm.</span>
                            <span class="block text-ink-3">Er ändert den Plan.</span>
                        </h2>
                        <p class="mt-5 max-w-md text-[15px] leading-relaxed text-ink-2">
                            Kein Chatbot, der Ratschläge gibt und es dabei belässt. Was du mit ihm
                            ausmachst, steht danach im Plan — und überlebt jede Neuberechnung.
                        </p>
                    </div>

                    <div class="space-y-2">
                        <div class="ml-auto max-w-[85%] rounded-[22px] rounded-br-md bg-[#0071e3] px-4 py-3 text-[15px] text-white">
                            Ich möchte am Sonntag einen Longrun über 25 km.
                        </div>
                        <div class="max-w-[90%] rounded-[22px] rounded-bl-md bg-surface px-4 py-3">
                            <p class="text-[15px] leading-relaxed">
                                Steht drin. Ich habe die Woche drumherum leichter gelegt — Samstag
                                jetzt Ruhetag statt Tempolauf.
                            </p>
                            <span class="mt-2.5 inline-flex items-center gap-1.5 rounded-full bg-warn-soft px-2.5 py-1 text-[12px] font-semibold text-warn-ink">
                                Training angepasst · Sonntag
                            </span>
                        </div>
                    </div>
                </div>

                <!-- 4 — Freunde (angekündigt: noch nicht für alle offen, Jan 09.12.2026) -->
                <div id="freunde" class="grid scroll-mt-24 items-center gap-10 lg:grid-cols-2 lg:gap-16">
                    <div class="lg:order-2">
                        <span class="mb-4 inline-block rounded-full bg-accent-soft px-3.5 py-1.5 text-[13px] font-semibold text-accent-ink">Neu · Aktuell in der Entwicklung</span>
                        <p class="text-[17px] font-semibold text-ink-3">Mit deinen Freunden</p>
                        <h2 class="mt-2 text-[2.5rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-5xl">
                            <span class="block">Sie sehen, was kommt.</span>
                            <span class="block text-ink-3">Und feuern dich an.</span>
                        </h2>
                        <p class="mt-5 max-w-md text-[15px] leading-relaxed text-ink-2">
                            Freunde sehen deine nächste Einheit, wenn du es erlaubst, und feuern dich
                            vorher an. Verabredet euch zum Lauf: Zone3 trägt ihn bei allen in den Plan
                            ein, jeder mit seinem eigenen Tempo.
                        </p>
                        <p class="mt-4 max-w-md text-[15px] font-semibold leading-relaxed">
                            Plantreue zählt. Nicht das Tempo.
                        </p>
                        <p class="mt-4 max-w-md text-[13px] leading-relaxed text-ink-3">
                            Tagesform, Puls und was du mit dem Coach besprichst, bleiben immer bei dir.
                        </p>
                    </div>

                    <div class="space-y-3 lg:order-1">
                        <!-- Anfeuern -->
                        <div class="rounded-[28px] bg-surface p-5">
                            <div class="flex items-center gap-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-accent-soft text-[15px] font-bold text-accent-ink">L</span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-[15px] font-semibold">Lena</p>
                                    <p class="text-[13px] text-ink-3">Steht morgen an</p>
                                </div>
                                <span class="rounded-full bg-warn-soft px-2.5 py-1 text-[12px] font-semibold text-warn-ink">Tempolauf</span>
                            </div>
                            <p class="mt-4 text-[17px] font-bold tracking-[-0.01em]">Schwelle 3 × 10 min</p>
                            <p class="mt-0.5 font-rounded text-[15px] tabular-nums text-ink-2">9,5 km · 52 min</p>
                            <span class="mt-4 flex h-11 items-center justify-center rounded-[14px] bg-[#0071e3] text-[15px] font-semibold text-white">Anfeuern</span>
                            <p class="mt-2.5 text-center text-[13px] text-ink-3">Kommt bei Lena am Morgen der Einheit an.</p>
                        </div>

                        <!-- Zusammen laufen -->
                        <div class="rounded-[28px] bg-surface p-5">
                            <p class="text-[13px] font-semibold text-accent-ink">Zusammen laufen</p>
                            <p class="mt-1 text-[17px] font-bold tracking-[-0.01em]">Samstag, 9:00 · Maschsee Nord</p>
                            <p class="mt-0.5 text-[15px] text-ink-2">Lockerer Lauf, 60 min · Tim und Lena sind dabei</p>
                            <div class="mt-4 flex items-center justify-between gap-3 rounded-[14px] bg-surface-2 px-3.5 py-2.5">
                                <span class="text-[13px] text-ink-3">Euer gemeinsames Tempo</span>
                                <span class="whitespace-nowrap font-rounded text-[15px] font-semibold tabular-nums">5:40–6:10 <span class="text-[13px] font-normal text-ink-3">/km</span></span>
                            </div>
                            <div class="mt-3 grid grid-cols-2 gap-2">
                                <span class="flex h-11 items-center justify-center rounded-[14px] bg-surface-2 text-[15px] font-semibold">Absagen</span>
                                <span class="flex h-11 items-center justify-center rounded-[14px] bg-[#0071e3] text-[15px] font-semibold text-white">Zusagen</span>
                            </div>
                        </div>

                        <!-- Plantreue -->
                        <div class="rounded-[28px] bg-surface px-5 py-1">
                            <div v-for="(r, i) in plantreue" :key="r.name"
                                class="flex items-center gap-3 py-3" :class="i ? 'border-t border-line' : ''">
                                <span class="w-4 font-rounded text-[15px] font-semibold tabular-nums text-ink-3">{{ r.platz }}</span>
                                <span class="flex-1 text-[15px] font-semibold" :class="r.ich ? 'text-accent-ink' : ''">{{ r.name }}</span>
                                <span class="text-[13px] text-ink-3">{{ r.text }}</span>
                                <span class="w-14 text-right font-rounded text-[17px] font-semibold tabular-nums" :class="r.ich ? 'text-accent-ink' : ''">{{ r.pct }}<span class="ml-0.5 text-[13px] text-ink-3">%</span></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- ══ FUNKTIONIERT MIT ═══════════════════════════════════ -->
        <section id="funktioniert-mit" class="relative scroll-mt-20 overflow-hidden px-5 py-20">
            <div class="pointer-events-none absolute left-1/2 top-1/2 h-[520px] w-[520px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-accent/20 blur-[120px]" aria-hidden="true" />
            <div class="relative mx-auto max-w-5xl">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="text-[17px] font-semibold text-ink-3">Funktioniert mit</p>
                    <h2 class="mt-2 text-[2.5rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-5xl">
                        <span class="block">Deine Uhr bleibt.</span>
                        <span class="block text-ink-3">Zone3 kommt dazu.</span>
                    </h2>
                    <p class="mx-auto mt-5 max-w-lg text-[15px] leading-relaxed text-ink-2">
                        Egal, womit du läufst: Zone3 holt Läufe, Schlaf und HRV von deiner Uhr und
                        legt den Plan dorthin zurück, wo es geht.
                    </p>
                </div>

                <div class="mt-12 grid items-center gap-6 lg:grid-cols-[1fr_auto_1fr] lg:gap-10">
                    <ul class="order-2 grid grid-cols-2 gap-2 sm:gap-3 lg:order-1 lg:grid-cols-1">
                        <li v-for="d in dienste.links" :key="d.name" class="relative flex items-center justify-between gap-3 rounded-2xl bg-surface px-4 py-3 lg:ml-auto lg:w-[300px] lg:rounded-full lg:pl-5 lg:pr-3">
                            <span class="min-w-0">
                                <span v-if="d.logos" class="flex min-h-[32px] items-center gap-2">
                                    <PartnerLogo v-for="[b, h] in d.logos" :key="b" :brand="b" :height="h" :alt="d.label ? '' : null" />
                                    <span v-if="d.label" class="text-[15px] font-extrabold leading-tight sm:text-[17px]">{{ d.name }}</span>
                                </span>
                                <span v-else class="flex min-h-[32px] items-center text-[15px] font-extrabold leading-tight sm:text-[17px]" :class="d.track">{{ d.name }}</span>
                                <span class="block text-[12px] leading-snug text-ink-3 lg:truncate">{{ d.was }}</span>
                            </span>
                            <span class="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-accent text-white lg:flex" aria-hidden="true">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </span>
                            <span class="absolute left-full top-1/2 hidden h-px w-10 border-t border-dashed border-ink-3/60 lg:block" aria-hidden="true" />
                        </li>
                    </ul>

                    <!-- Das Handy in der Mitte -->
                    <div class="order-1 mx-auto lg:order-2" aria-hidden="true">
                        <div class="relative h-[220px] w-[110px] rounded-[28px] bg-line-strong p-[5px] sm:h-[300px] sm:w-[150px] lg:h-[360px] lg:w-[180px] lg:rounded-[34px] lg:p-[6px]">
                            <div class="flex h-full w-full flex-col items-center justify-center gap-3 rounded-[23px] bg-gradient-to-b from-[#0b1a33] to-black lg:gap-4 lg:rounded-[28px]">
                                <div class="absolute top-[12px] h-[14px] w-[44px] rounded-full bg-black lg:top-[14px] lg:h-[18px] lg:w-[56px]" />
                                <ZoneIcon class="h-10 w-10 sm:h-14 sm:w-14 lg:h-16 lg:w-16" />
                                <Wordmark class="h-4 text-white lg:h-5" />
                            </div>
                        </div>
                    </div>

                    <ul class="order-3 -mt-4 grid grid-cols-2 gap-2 sm:-mt-3 sm:gap-3 lg:mt-0 lg:grid-cols-1">
                        <li v-for="d in dienste.rechts" :key="d.name" class="relative flex items-center gap-3 rounded-2xl bg-surface px-4 py-3 lg:w-[300px] lg:rounded-full lg:pl-3 lg:pr-5">
                            <span class="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-accent text-white lg:flex" aria-hidden="true">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </span>
                            <span class="min-w-0">
                                <span v-if="d.logos" class="flex min-h-[32px] items-center gap-2">
                                    <PartnerLogo v-for="[b, h] in d.logos" :key="b" :brand="b" :height="h" :alt="d.label ? '' : null" />
                                    <span v-if="d.label" class="text-[15px] font-extrabold leading-tight sm:text-[17px]">{{ d.name }}</span>
                                </span>
                                <span v-else class="flex min-h-[32px] items-center text-[15px] font-extrabold leading-tight sm:text-[17px]" :class="d.track">{{ d.name }}</span>
                                <span class="block text-[12px] leading-snug text-ink-3 lg:truncate">{{ d.was }}</span>
                            </span>
                            <span class="absolute right-full top-1/2 hidden h-px w-10 border-t border-dashed border-ink-3/60 lg:block" aria-hidden="true" />
                        </li>
                    </ul>
                </div>

                <p class="mt-10 text-center text-[13px] text-ink-3">
                    Alle Namen und Logos gehören ihren Herstellern. Zone3 ist mit ihnen kompatibel, aber nicht verbunden.
                </p>
            </div>
        </section>

        <!-- ══ APP ════════════════════════════════════════════════ -->
        <section v-if="showApp" id="iphone-app" class="relative scroll-mt-20 overflow-hidden py-20 sm:py-28">
            <!-- Laufbahn-Kurven wie im Logo, dahinter ein Lichtfleck in Akzentblau. -->
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div class="absolute -right-40 top-10 h-[560px] w-[560px] rounded-full bg-accent/25 blur-[140px]" />
                <svg class="absolute -left-24 top-0 h-[720px] w-[720px] text-white/[0.06]" viewBox="0 0 720 720" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="360" cy="360" r="140" /><circle cx="360" cy="360" r="200" /><circle cx="360" cy="360" r="260" /><circle cx="360" cy="360" r="320" />
                </svg>
            </div>

            <div class="relative mx-auto grid max-w-5xl grid-cols-1 gap-10 px-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)] lg:items-center lg:gap-12 [&>*]:min-w-0">
                <div>
                    <span class="inline-block rounded-full bg-accent-soft px-3.5 py-1.5 text-[13px] font-semibold text-accent-ink">Neu · App für iPhone</span>
                    <h2 class="mt-5 text-[2.75rem] font-extrabold leading-[0.98] tracking-[-0.04em] sm:text-6xl lg:text-[3.6rem]">
                        <span class="block">Dein Coach</span>
                        <span class="block">in der Tasche<span class="text-accent">.</span></span>
                    </h2>
                    <p class="mt-5 max-w-md text-[17px] leading-relaxed text-ink-2">
                        Zone3 gibt es jetzt im App Store. Die Einheit von heute auf dem Sperrbildschirm,
                        der Plan als Widget und jedes Training auf deiner Uhr, bevor du die Schuhe bindest.
                    </p>

                    <ul class="mt-6 flex flex-wrap gap-2">
                        <li v-for="x in appExtras" :key="x" class="rounded-full bg-surface px-3.5 py-1.5 text-[13px] font-semibold text-ink-2">{{ x }}</li>
                    </ul>

                    <div class="mt-8 flex items-center gap-4">
                        <AppStoreBadge :height="56" />
                        <p class="text-[13px] leading-snug text-ink-3">Kostenlos<br />fürs iPhone</p>
                    </div>
                </div>

                <!-- Die Bilder aus dem App Store, zum Wischen. Am Rand angeschnitten, damit man sieht, dass es weitergeht. -->
                <div class="-mx-5 lg:mx-0 lg:-mr-[calc((100vw-64rem)/2+1.25rem)]">
                    <ul class="no-scrollbar flex snap-x snap-mandatory gap-3 overflow-x-auto px-5 pb-2 sm:gap-4 lg:pl-0 lg:pr-10">
                        <li v-for="(b, i) in appBilder" :key="b.src"
                            class="w-[64vw] max-w-[250px] shrink-0 snap-start sm:w-[230px] lg:w-[220px]"
                            :class="i % 2 ? 'lg:mt-10' : ''">
                            <img :src="b.src" :alt="b.alt" width="600" height="1304" loading="lazy" decoding="async"
                                class="block w-full rounded-[26px] ring-1 ring-white/10" />
                        </li>
                    </ul>
                    <p class="mt-3 px-5 text-[13px] text-ink-3 lg:hidden">Wischen für mehr →</p>
                </div>
            </div>
        </section>

        <!-- ══ ÜBER MICH ══════════════════════════════════════════ -->
        <!-- Jan, 25.11.2026: warum es Zone3 gibt und warum es kostenlos ist. In Jans Stimme. -->
        <section id="ueber-mich" class="relative scroll-mt-20 px-5 py-20 sm:py-28">
            <div class="mx-auto grid max-w-5xl grid-cols-1 gap-10 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:gap-16 [&>*]:min-w-0">
                <div>
                    <span class="inline-block rounded-full bg-accent-soft px-3.5 py-1.5 text-[13px] font-semibold text-accent-ink">Warum Zone3 kostenlos ist</span>
                    <h2 class="mt-5 text-[2.6rem] font-extrabold leading-[1.02] tracking-[-0.035em] sm:text-6xl">
                        <span class="block">Gebaut,</span>
                        <span class="block">weil es sie</span>
                        <span class="block">nicht gab<span class="text-accent">.</span></span>
                    </h2>

                    <!-- Jan beim Hamburg-Marathon, dasselbe Foto wie im ersten Instagram-Beitrag (von Jan). -->
                    <figure class="relative mt-8 overflow-hidden rounded-[28px]">
                        <img src="/images/jan/jan-lauf.jpg" alt="Jan beim Hamburg-Marathon" width="900" height="1444" loading="lazy" decoding="async"
                            class="block aspect-[4/5] w-full object-cover object-[30%_35%] lg:aspect-[3/4]" />
                        <div class="absolute inset-x-0 bottom-0 h-1/2 bg-gradient-to-t from-black/80 to-transparent" aria-hidden="true" />
                        <figcaption class="absolute inset-x-0 bottom-0 p-5">
                            <span class="block text-[13px] font-semibold text-white/70">Mein Ziel</span>
                            <span class="block text-[28px] font-extrabold leading-tight tracking-[-0.03em] text-white">Halbmarathon unter 1:30<span class="text-accent">.</span></span>
                        </figcaption>
                    </figure>
                </div>

                <div class="rounded-[28px] bg-surface p-6 sm:p-8 lg:self-start">
                    <p class="text-[20px] font-semibold leading-snug sm:text-[22px]">
                        „Ich habe lange nach der perfekten Trainings-App gesucht. Gefunden habe ich sie nicht. Also habe ich sie selbst gebaut.“
                    </p>
                    <p class="mt-5 text-[17px] leading-relaxed text-ink-2">
                        Ich bin Jan, Läufer aus Hannover und Webentwickler. Ich wollte einen Plan, der sich nach meiner Woche richtet, jede Einheit auf meine Uhr legt
                        und ehrlich sagt, wie es um mein Ziel steht. Daraus ist Zone3 geworden,
                        und damit trainiere ich jeden Tag selbst auf meine 1:30 hin.
                    </p>
                    <p class="mt-4 text-[17px] leading-relaxed text-ink-2">
                        Zone3 ist kein Start-up mit Investoren, sondern mein eigenes Projekt.
                        Darum ist es zurzeit kostenlos. Sollte sich das einmal ändern, sage ich es vorher offen an.
                    </p>
                    <div class="mt-7 flex items-center gap-3">
                        <img src="/images/jan/jan-avatar.jpg" alt="" width="160" height="160" class="h-11 w-11 rounded-full object-cover" />
                        <span>
                            <span class="block text-[15px] font-semibold">Jan</span>
                            <span class="block text-[13px] text-ink-3">Läufer und Entwickler von Zone3</span>
                        </span>
                    </div>
                    <!-- Bewertungen im App Store (Jan, 25.11.2026). Nur im Browser, in der App fragt Apples eigener Dialog. -->
                    <div v-if="showApp" class="mt-6 flex items-center justify-between gap-4 rounded-2xl bg-surface-2 p-4">
                        <p class="text-[15px] leading-snug text-ink-2">
                            <span class="mb-0.5 block text-[15px] tracking-[0.15em] text-warn" aria-hidden="true">★★★★★</span>
                            Gefällt dir Zone3? Eine Bewertung im App Store hilft mir sehr.
                        </p>
                        <a :href="APP_STORE_URL + '?action=write-review'" target="_blank" rel="noopener noreferrer"
                            class="inline-flex h-10 shrink-0 items-center rounded-full bg-accent px-4 text-[15px] font-semibold text-white transition active:scale-[0.98]">
                            Bewerten
                        </a>
                    </div>
                    <p v-if="showDonate" class="mt-6 border-t border-line pt-5 text-[15px] text-ink-3">
                        Wer mag, hilft bei den Server- und KI-Kosten:
                        <a :href="DONATE_URL" target="_blank" rel="noopener noreferrer" class="font-semibold text-accent">Zone3 unterstützen</a>
                    </p>
                </div>
            </div>
        </section>

        <!-- ══ MITMACHEN ══════════════════════════════════════════ -->
        <section id="mitmachen" class="relative scroll-mt-20 overflow-hidden px-5 pb-24 pt-[300px] sm:pt-[360px]">
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <img src="/images/moments/feld.jpg" alt="" class="h-full w-full object-cover object-[center_55%] opacity-75" />
                <div class="absolute inset-0" style="background: linear-gradient(to bottom, rgb(var(--z-bg)) 0%, rgba(0,0,0,0.3) 22%, rgba(0,0,0,0.72) 50%, rgb(var(--z-bg)) 100%);" />
            </div>
            <div class="relative mx-auto max-w-5xl">
                <span class="inline-block rounded-full bg-accent-soft px-3.5 py-1.5 text-[13px] font-semibold text-accent-ink">
                    Kostenlos · ohne Abo
                </span>
                <h2 class="mt-5 text-[2.6rem] font-extrabold leading-[1.04] tracking-[-0.035em] sm:text-6xl">
                    <span class="block">Deine Uhr.</span>
                    <span class="block">Dein Ziel.</span>
                    <span class="block text-white/70">Verbinden. Loslegen.</span>
                </h2>
                <p class="mt-4 max-w-lg text-[17px] text-white/75">{{ uhren }} oder Apple Watch. Mit Apple oder deiner Mail anmelden und loslegen. Fragen? Schreib mir einfach.</p>

                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    <Link v-if="canLogin && !$page.props.auth.user" :href="route('login')"
                        class="inline-flex h-12 items-center justify-center rounded-full bg-accent px-8 font-semibold text-white transition hover:opacity-90 active:scale-[0.98]">
                        Jetzt starten
                    </Link>
                    <a :href="KONTAKT.href"
                        class="inline-flex h-12 items-center justify-center rounded-full bg-surface-2 px-8 font-semibold text-ink transition hover:bg-surface-3 active:scale-[0.98]">
                        {{ KONTAKT.label }}
                    </a>
                </div>

                <!-- Die Adresse ausgeschrieben: ohne Mail-App am Rechner führt der Knopf ins Leere. -->
                <p class="mt-4 select-text text-[15px] text-white/70">{{ KONTAKT.adresse }}</p>

                <p class="mt-14 text-[15px] font-semibold text-white/70">Für Läufer mit {{ uhren }} oder Apple Watch · Apple Health über die iOS-App</p>
            </div>
        </section>

        <footer class="border-t border-line px-5 pt-8 pb-[calc(2rem+env(safe-area-inset-bottom))]">
            <div class="mx-auto flex max-w-5xl flex-col items-center justify-between gap-3 text-[13px] text-ink-3 sm:flex-row">
                <div class="flex flex-col items-center gap-3 sm:items-start">
                    <span>Zone3 · zone3.run</span>
                    <AppStoreBadge :height="40" />
                </div>
                <div class="flex flex-wrap justify-center gap-x-5 gap-y-2">
                    <a href="/ratgeber" class="transition hover:text-ink-2">Ratgeber</a>
                    <a href="/blog" class="transition hover:text-ink-2">Neu in Zone3</a>
                    <a href="/faq" class="transition hover:text-ink-2">FAQ</a>
                    <a v-if="showDonate" :href="DONATE_URL" target="_blank" rel="noopener noreferrer" class="transition hover:text-ink-2">Zone3 unterstützen</a>
                    <Link :href="route('privacy')" class="transition hover:text-ink-2">Datenschutz</Link>
                    <Link :href="route('terms')" class="transition hover:text-ink-2">Nutzungsbedingungen</Link>
                    <Link :href="route('impressum')" class="transition hover:text-ink-2">Impressum</Link>
                    <Link v-if="canLogin" :href="route('login')" class="transition hover:text-ink-2">Anmelden</Link>
                </div>
                <a :href="RepDbCredit.url" target="_blank" rel="noopener noreferrer" class="text-[12px] transition hover:text-ink-2">{{ RepDbCredit.text }}</a>
            </div>
        </footer>
    </div>
</template>
