<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed, ref, onMounted, onBeforeUnmount } from 'vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import AppStoreBadge from '@/Components/Brand/AppStoreBadge.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import HalfCalculator from '@/Components/Landing/Bold/HalfCalculator.vue';
import { APP_STORE_URL } from '@/appstore';
import { isNativeApp } from '@/Composables/useNativeApp';
import { DONATE_URL } from '@/donate';
import { RepDbCredit } from '@/credits';
import {
    vReveal, vTilt, useRaceProgress, useHeroPointer, useCountTo, HALF_MARATHON_KM,
} from '@/Composables/useLandingMotion';

/**
 * Die Startseite im mutigen Design (Jan, 29.12.2026: „Wollen wir das mutige
 * Design auch auf der Landing Page fortsetzten?“, Mockup „Zone3 Startseite
 * mutig“ abgenommen: Nacht und Papier, die Seite folgt dem Gerät wie die App).
 *
 * `Welcome.vue` zeigt diese Fassung nur mit `bold` (Route `/`: `BigUpdate`),
 * der alte Stand steht dort im anderen Zweig.
 *
 * Farben kommen nur aus den Tokens (`--z-*` in `app.css`), darum trägt die
 * Seite kein `dark` wie die alte: `html.dark` aus dem Theme-Skript im Blade
 * entscheidet zwischen Papier und Nacht. Fest dunkel sind allein die
 * Fotoflächen (Aufmacher, Coach, Ziel, Karte „Heute“): dort liegt weiße
 * Schrift auf einem Foto, egal welches Thema gilt.
 *
 * Wie auf der alten Seite: die Ausschnitte sind nachgebaute Oberfläche mit
 * Beispielwerten, Strava und WHOOP werden nicht genannt, Polar und Apple
 * Watch nur als Name, Suunto erst nach der Freischaltung.
 */
const props = defineProps({
    // Halbmarathon-Rechner statt der festen Prognose-Karte (Jan, 31.12.2026),
    // erst nur mit Vorschau; die Route `/` entscheidet.
    calculator:  { type: Boolean, default: false },
    canLogin:    { type: Boolean, default: false },
    rouvyDirect: { type: Boolean, default: false },
    suunto:      { type: Boolean, default: false },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);

// Spenden und die iPhone-App nur im Browser (Apple/Google, siehe donate.js).
const showDonate = !isNativeApp();
const showApp = !isNativeApp();

// Die Uhren in Fließtexten, Suunto erst nach der Freischaltung.
const uhren = props.suunto ? 'Garmin, COROS, Suunto, Polar' : 'Garmin, COROS, Polar';

const KONTAKT = {
    href: 'mailto:jan.anders@zone3.run?subject=' + encodeURIComponent('Frage zu Zone3'),
    label: 'E-Mail schreiben',
    adresse: 'jan.anders@zone3.run',
};

// ── Bewegung ────────────────────────────────────────────────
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

// Die Woche als Säulen wie auf Heute: erledigt voll, offen als Rahmen, frei gestrichelt.
const woche = [
    { tag: 'M', frei: true },
    { tag: 'D', h: 57,  c: 'tempo' },
    { tag: 'M', h: 40,  c: 'easy', heute: true },
    { tag: 'D', h: 53,  c: 'interval', offen: true },
    { tag: 'F', frei: true },
    { tag: 'S', h: 34,  c: 'easy', offen: true },
    { tag: 'S', h: 100, c: 'long', offen: true },
];

const profil = [[15, 45], [8, 85], [2, 30], [8, 85], [2, 30], [8, 85], [10, 45]];

const werte = [
    { label: 'Schlaf',       wert: '58', status: 'Schlecht',     c: 'interval' },
    { label: 'Body Battery', wert: '34', status: 'Niedrig',      c: 'tempo' },
    { label: 'HRV',          wert: '41', einheit: 'ms',  status: 'Unter Normal', c: 'swim' },
    { label: 'Ruhepuls',     wert: '53', einheit: 'bpm', status: 'Erhöht',       c: 'bike' },
];

const sportarten = [
    { name: 'Kraft',     wert: '2× pro Woche',      c: 'strength', r: -16, x: -58 },
    { name: 'Schwimmen', wert: 'CSS 1:52 /100 m',   c: 'swim',     r: -5,  x: -20 },
    { name: 'Rad',       wert: 'FTP 245 W',         c: 'bike',     r: 6,   x: 20 },
    { name: 'Laufen',    wert: 'Schwelle 4:21 /km', c: 'easy',     r: 17,  x: 58 },
];

const rufe = [
    { text: 'Lena: Zieh durch!', c: 'easy',  style: { left: '5%',  '--t': '14px', '--r': '-5deg' } },
    { text: 'Tim: Ich lauf mit', c: 'tempo', style: { right: '5%', '--t': '36px', '--r': '4deg' } },
    { text: 'Crew: 9 von 10',    c: 'bike',  style: { left: '24%', '--t': '62px', '--r': '-2deg' } },
];

// Plantreue als Podest (erfundene Namen).
const podest = [
    { name: 'Du',   pct: '90 %',  text: '9 von 10',  c: 'tempo',    h: 74 },
    { name: 'Tim',  pct: '100 %', text: '11 von 11', c: 'long',     h: 100 },
    { name: 'Lena', pct: '83 %',  text: '10 von 12', c: 'strength', h: 60 },
];

// „Funktioniert mit“: links die Uhren, rechts Apps und Wege.
const dienste = {
    links: [
        { name: 'GARMIN',      logos: [['garmin', 22]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' },
        { name: 'COROS',       logos: [['coros', 22]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' },
        ...(props.suunto ? [{ name: 'SUUNTO', logos: [['suunto', 20]], was: 'Läufe, Schlaf, HRV · Plan auf die Uhr' }] : []),
        { name: 'POLAR',       gesperrt: true, was: 'Läufe, Schlaf, HRV' },
        { name: 'Apple Watch', was: 'Plan auf die Uhr' },
        { name: 'Apple Health', logos: [['apple-health', 30]], was: 'Läufe, Schlaf, HRV · iOS-App' },
    ],
    rechts: [
        { name: 'intervals.icu', logos: [['intervals', 22]], label: true, was: 'Workouts nach Zwift, ROUVY, MyWhoosh' },
        { name: 'ZWIFT',        logos: [['zwift', 20]], was: 'Radeinheiten automatisch, Fahrten zurück' },
        ...(props.rouvyDirect
            ? [
                { name: 'ROUVY',    logos: [['rouvy', 16]], was: 'Radeinheiten automatisch, Fahrten zurück' },
                { name: 'MyWhoosh', was: 'Über intervals.icu' },
            ]
            : [{ name: 'ROUVY · MyWhoosh', logos: [['rouvy', 14]], suffix: '· MyWhoosh', was: 'Über intervals.icu' }]),
        { name: 'FIT-Datei',    was: 'Jede Uhr, auch alte Läufe' },
        { name: 'Telegram',     was: 'Der Coach im Messenger' },
    ],
};

// Das Logo-Laufband: nur Marken mit Logo-Erlaubnis als Bild, der Rest als Schrift.
const logoband = [
    { logo: 'garmin', h: 24 },
    { logo: 'coros', h: 22 },
    ...(props.suunto ? [{ logo: 'suunto', h: 20 }] : []),
    { text: 'POLAR', gesperrt: true },
    { logo: 'apple-health', h: 34 },
    { text: 'Apple Watch' },
    { logo: 'zwift', h: 22 },
    { logo: 'rouvy', h: 18 },
    { logo: 'intervals', h: 24 },
];

// Die abgenommenen Store-Bilder im mutigen Design (Jan, 24. und 29.12.2026),
// auf 600 × 1304 verkleinert. Der alte Stand in Welcome.vue behält seine
// Bilder unter /images/app-store/. Das Bild „Deine Uhr“ fehlt hier bewusst:
// es zeigt das Polar-Logo, und Polar steht auf der Startseite nur als Name.
const appBilder = [
    { src: '/images/app-store/mutig/heute.jpg',      alt: 'Heute auf einen Blick' },
    { src: '/images/app-store/mutig/plan.jpg',       alt: 'Ein Plan, der sich nach dir richtet' },
    { src: '/images/app-store/mutig/punkte.jpg',     alt: 'Punkte fürs Dranbleiben' },
    { src: '/images/app-store/mutig/auswertung.jpg', alt: 'Jede Einheit ausgewertet' },
    { src: '/images/app-store/mutig/coach.jpg',      alt: 'Dein Coach, jederzeit' },
    { src: '/images/app-store/mutig/freunde.jpg',    alt: 'Freunde, die dich anfeuern' },
];
const appExtras = ['Widgets', 'Live Activity', 'Apple Watch', 'Apple Health'];

// Die Bildreihe am Desktop: mit der Maus ließ sie sich nicht wischen, es
// waren nur zweieinhalb Bilder erreichbar (Jan, 30.12.2026). Zwei Pfeile wie
// in `UI/SnapSlider.vue` (natives Scrollen, kein eigener Zustand außer
// „Anfang“ und „Ende“); am Telefon bleibt es beim Wischen.
const bilder = ref(null);
const amAnfang = ref(true);
const amEnde = ref(false);
let bilderFrame = 0;

function bilderStand() {
    cancelAnimationFrame(bilderFrame);
    bilderFrame = requestAnimationFrame(() => {
        const el = bilder.value;
        if (!el || !el.clientWidth) return;
        amAnfang.value = el.scrollLeft <= 2;
        amEnde.value = el.scrollLeft + el.clientWidth >= el.scrollWidth - 2;
    });
}

/** Blättert um so viele ganze Bilder, wie in die Reihe passen (mindestens eins). */
function blaettern(richtung) {
    const el = bilder.value;
    const erstes = el?.firstElementChild;
    if (!erstes) return;
    const schritt = erstes.offsetWidth + (parseFloat(getComputedStyle(el).columnGap) || 0);
    const bilderJeSeite = Math.max(1, Math.floor(el.clientWidth / schritt));
    const ruhig = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    // Bliebe danach nur ein Rest unter einem halben Bild, geht es gleich bis
    // zum Rand: sonst bewegt der letzte Klick die Reihe nur um ein paar Pixel.
    const ende = el.scrollWidth - el.clientWidth;
    let ziel = el.scrollLeft + richtung * bilderJeSeite * schritt;
    if (richtung > 0 && ende - ziel < schritt / 2) ziel = ende;
    if (richtung < 0 && ziel < schritt / 2) ziel = 0;
    el.scrollTo({ left: ziel, behavior: ruhig ? 'auto' : 'smooth' });
}

onMounted(() => {
    bilderStand();
    window.addEventListener('resize', bilderStand, { passive: true });
});
onBeforeUnmount(() => {
    cancelAnimationFrame(bilderFrame);
    window.removeEventListener('resize', bilderStand);
});
</script>

<template>
    <div class="lb" data-landing-bold>
        <!-- Kopf mit Laufleiste -->
        <header class="nav">
            <div class="wrap nav-row">
                <a class="logo" href="#top" aria-label="Zone3">
                    <ZoneIcon class="h-8 w-8" />
                    <Wordmark class="h-[19px]" />
                </a>
                <div class="nav-links">
                    <a class="neu" href="#neu">Was ist neu</a>
                    <Link v-if="user" :href="route('dashboard')" class="nav-btn">Dashboard</Link>
                    <!-- Anmelden und Neu-Anmelden sind dieselbe Seite (Apple, Link per Mail). -->
                    <Link v-else-if="canLogin" :href="route('login')" class="nav-btn">Anmelden</Link>
                </div>
            </div>
            <div class="wrap strecke" aria-hidden="true">
                <div class="bahn">
                    <i />
                    <b :style="{ width: `${progress * 100}%` }" />
                    <u :style="{ left: `${progress * 100}%` }" />
                </div>
                <span class="num nw">
                    <template v-if="finished">Ziel<span class="dot">.</span></template>
                    <template v-else>km {{ km }} <em>/ 21,1</em></template>
                </span>
            </div>
        </header>

        <!-- Aufmacher -->
        <section id="top" ref="hero" class="hero">
            <div class="bild" aria-hidden="true">
                <img src="/images/login/hero.jpg" alt="" fetchpriority="high"
                    :style="{ transform: `translate3d(${pointer.x.value * -24}px, ${pointer.y.value * -16}px, 0) scale(1.06)` }" />
            </div>
            <div class="wrap" :class="{ 'mit-rechner': calculator }">
                <div class="links">
                    <a v-if="showApp" class="pill" href="#iphone-app"><b>Neu</b>Jetzt im App Store ›</a>
                    <p class="claim">Der Coach, der mitläuft.</p>
                    <h1>
                        <span>Dein erster</span>
                        <span class="umriss">Halbmarathon</span>
                        <span class="nw">unter <span class="zeit num">2:00</span><span class="dot">.</span></span>
                    </h1>
                    <p class="lead">
                        {{ uhren }} oder Apple Watch? Verbinde deine Uhr. Zone3 rechnet deine Tempi,
                        baut den Plan bis zum Renntag und legt jede Einheit morgens auf dein Handgelenk.
                    </p>
                    <div class="cta">
                        <a class="btn btn-1" href="#mitmachen" data-landing-cta>Jetzt kostenlos starten</a>
                        <a class="btn btn-2" href="#so-arbeitet-es">So arbeitet es</a>
                    </div>
                    <div class="unter">
                        <AppStoreBadge :height="48" />
                        <p>Kostenlos · im Browser<br />und als iPhone-App</p>
                    </div>
                </div>
                <!-- Am Telefon direkt unter dem Titel (Board C2), am Desktop rechts daneben (C1). -->
                <HalfCalculator v-if="calculator" class="rechner-platz" :logged-in="!!user" />
                <div v-else class="prognose" aria-hidden="true">
                    <i class="punkt" />
                    <small>Prognose Halbmarathon</small>
                    <strong class="num">{{ prognoseText }}</strong>
                    <em>Ziel 1:59:59 · passt</em>
                </div>
            </div>
        </section>

        <div class="band" aria-hidden="true">
            <div>
                <template v-for="n in 2" :key="n">
                    <span v-for="w in laufband" :key="`${n}-${w}`">{{ w }}</span>
                </template>
            </div>
        </div>

        <!-- km 3 · Plan -->
        <section id="so-arbeitet-es" class="kap">
            <div class="wrap grid2">
                <div v-reveal class="lp-up">
                    <p class="marke" data-km="3" style="--c: rgb(var(--z-easy))">km 3 · Dein Plan</p>
                    <h2><span>Langsam laufen.</span><span class="leise">Schneller werden.</span></h2>
                    <p class="text">
                        80 % locker, 20 % hart, gezählt in Minuten, nicht nur in Einheiten. Der lange Lauf wird
                        vom Renntag rückwärts gerechnet, jede vierte Woche ist leichter, und deine Zeit an jedem
                        Tag wird eingehalten.
                    </p>
                    <div class="acht">
                        <div class="bar lp-grow-x">
                            <i style="flex: 81; background: rgb(var(--z-easy))" />
                            <i style="flex: 19; background: rgb(var(--z-interval))" />
                        </div>
                        <div class="leg">
                            <span><b class="num nw">81 %</b> locker</span>
                            <span><b class="num nw">19 %</b> hart</span>
                        </div>
                    </div>
                </div>
                <div class="stapel">
                    <div v-reveal class="card lp-up">
                        <div class="woche-kopf"><b>Deine Woche</b><span class="num nw">14,5 von 42,5 km</span></div>
                        <div class="saeulen">
                            <div v-for="(w, i) in woche" :key="i" :class="{ heute: w.heute }">
                                <i v-if="w.frei" class="frei" />
                                <i v-else class="lp-bar" :class="{ offen: w.offen }"
                                    :style="{
                                        height: `${w.h}%`,
                                        '--c': w.offen && w.c === 'long' ? 'rgb(var(--z-long-ink))' : `rgb(var(--z-${w.c}))`,
                                        '--soft': `rgb(var(--z-${w.c}-soft))`,
                                        transitionDelay: `${i * 0.07}s`,
                                    }" />
                                <span>{{ w.tag }}</span>
                            </div>
                        </div>
                        <div class="rennzeile"><i />Halbmarathon Hannover <span class="num nw">· 96 Tage</span></div>
                    </div>
                    <div v-reveal v-tilt="8" class="heute-karte lp-up">
                        <div class="foto" style="background-image: url(/images/moments/feld.jpg)" />
                        <span class="sticker">Liegt schon auf deiner Uhr</span>
                        <div class="flaeche">
                            <p class="art">Tempolauf · Z4</p>
                            <h3>Schwelle mit Kontrolle</h3>
                            <div class="zahlen">
                                <div><b class="num">8,5</b><small>km</small></div>
                                <div><b class="num">50</b><small>min</small></div>
                                <div><b class="num">5:25</b><small>/km</small></div>
                            </div>
                            <div class="profil" aria-hidden="true">
                                <i v-for="(p, i) in profil" :key="i" :style="{ flex: p[0], height: `${p[1]}%` }" />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- km 7 · Körper -->
        <section class="kap">
            <div class="wrap grid2">
                <div v-reveal class="rechts lp-up">
                    <p class="marke" data-km="7" style="--c: rgb(var(--z-swim))">km 7 · Dein Körper</p>
                    <h2><span>Schlecht</span><span>geschlafen?</span><span class="leise">Er sieht es.</span></h2>
                    <p class="text">
                        Schlaf, HRV und Ruhepuls von {{ uhren }} oder Apple Health, gemessen gegen deine eigene
                        Grundlinie. Passt die geplante Einheit nicht zur Nacht, kommt ein Vorschlag.
                    </p>
                    <p class="satz">Er schlägt vor. <i>Du entscheidest.</i></p>
                </div>
                <div class="stapel">
                    <div v-reveal class="koerper lp-pop">
                        <div class="card bereit">
                            <div class="ready-ring">
                                <svg viewBox="0 0 120 120">
                                    <circle cx="60" cy="60" r="50" fill="none" stroke="rgb(var(--z-surface-2))" stroke-width="14" />
                                    <circle class="lp-ring" style="--ziel: 38" cx="60" cy="60" r="50" fill="none" stroke="rgb(var(--z-tempo))" stroke-width="14" stroke-linecap="round" pathLength="100" />
                                </svg>
                                <b class="num">38</b>
                            </div>
                            <p><b>Bereit: niedrig</b>Die Nacht war kurz. Heute lieber locker.</p>
                        </div>
                        <div v-for="w in werte" :key="w.label" class="card wert" :style="{ '--k': `rgb(var(--z-${w.c}-ink))` }">
                            <small>{{ w.label }}</small>
                            <b class="num nw">{{ w.wert }}<span v-if="w.einheit">{{ w.einheit }}</span></b>
                            <em>{{ w.status }}</em>
                        </div>
                    </div>
                    <div v-reveal v-tilt="8" class="card vorschlag lp-up">
                        <p class="kopf">Vorschlag vom Coach</p>
                        <div class="neu"><s class="num">5 × 800 m</s><b>35 min locker</b></div>
                        <p>HRV unter deinem Normalbereich, nur 5:40 h Schlaf. Die Intervalle schieben wir auf Freitag.</p>
                        <div class="zwei"><span>Ablehnen</span><span class="ja">Annehmen</span></div>
                    </div>
                </div>
            </div>
        </section>

        <!-- km 11 · Coach -->
        <section class="moment" style="background-image: url(/images/moments/intervall.jpg)">
            <div class="wrap grid2">
                <div v-reveal class="lp-up">
                    <p class="marke" data-km="11">km 11 · Dein Coach</p>
                    <h2><span>Schreib ihm.</span><span class="farbe">Er ändert</span><span class="farbe">den Plan.</span></h2>
                    <p class="text">
                        Im Chat oder auf Telegram. Kein Chatbot, der Ratschläge gibt und es dabei belässt: was du
                        mit ihm ausmachst, steht danach im Plan und überlebt jede Neuberechnung.
                    </p>
                </div>
                <div>
                    <div class="coachkopf"><i>A</i>Alex</div>
                    <div v-reveal class="chat lp-chat">
                        <p class="ich">Ich möchte am Sonntag einen Longrun über 25 km.</p>
                        <p class="er">Steht drin. Ich habe die Woche drumherum leichter gelegt: Samstag jetzt Ruhetag statt Tempolauf.</p>
                        <p class="sys">Training angepasst · Sonntag</p>
                        <p class="ich">Deal.</p>
                        <p class="er pkt" aria-hidden="true"><i class="lp-dot" /><i class="lp-dot" style="animation-delay: .15s" /><i class="lp-dot" style="animation-delay: .3s" /></p>
                    </div>
                </div>
            </div>
        </section>

        <!-- km 15 · Ich -->
        <section id="neu" class="kap">
            <div class="wrap">
                <div v-reveal class="lp-up">
                    <p class="marke" data-km="15" style="--c: rgb(var(--z-bike))">km 15 · Dein Training</p>
                    <h2><span>Dein Training.</span><span class="umriss">Ein Griff.</span></h2>
                    <p class="text breit">
                        Unter „Ich“ liegt alles, was dein Plan von dir wissen muss: deine Woche als Ring, jede
                        Sportart als eigene Karte und eine Suche, die die FTP findet, bevor du fertig getippt hast.
                    </p>
                </div>
                <div class="drei">
                    <div v-reveal v-tilt="8" class="card lp-up">
                        <small>Deine Woche</small>
                        <div class="wring">
                            <svg viewBox="0 0 120 120">
                                <circle cx="60" cy="60" r="50" fill="none" stroke="rgb(var(--z-surface-2))" stroke-width="13" />
                                <circle class="lp-ring" style="--ziel: 71" cx="60" cy="60" r="50" fill="none" stroke="rgb(var(--z-accent))" stroke-width="13" stroke-linecap="round" pathLength="100" />
                            </svg>
                            <div><b class="num">5:30</b><span>Stunden · 5 Tage</span></div>
                        </div>
                        <p class="fuss">Streich einen Tag. <span>Der Plan rechnet neu.</span></p>
                    </div>
                    <div v-reveal v-tilt="8" class="card lp-up lp-fan" style="transition-delay: .08s">
                        <small>Deine Sportarten</small>
                        <div class="faecher">
                            <div v-for="s in sportarten" :key="s.name"
                                :style="{ background: `rgb(var(--z-${s.c}))`, '--r': `${s.r}deg`, '--x': `${s.x}px` }">
                                <b>{{ s.name }}</b><span>{{ s.wert }}</span>
                            </div>
                        </div>
                        <p class="fuss">Jede Sportart. <span>Eine eigene Seite.</span></p>
                    </div>
                    <div v-reveal v-tilt="8" class="card lp-up" style="transition-delay: .16s">
                        <small>Suchen statt suchen</small>
                        <div class="suche">
                            <div class="feld">
                                <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6"><circle cx="11" cy="11" r="7" /><path stroke-linecap="round" d="m20 20-3.5-3.5" /></svg>
                                FTP
                            </div>
                            <div class="treffer"><span><small>Rad</small><b>Deine FTP</b></span><strong class="num nw">245 W</strong></div>
                        </div>
                        <p class="fuss">Tippen. <span>Da.</span></p>
                    </div>
                </div>
            </div>
        </section>

        <!-- km 18 · Freunde -->
        <section id="freunde" class="kap">
            <div class="wrap grid2">
                <div v-reveal class="rechts lp-up">
                    <p class="marke" data-km="18" style="--c: rgb(var(--z-long))">km 18 · Deine Freunde</p>
                    <h2><span>Sie sehen,</span><span>was kommt.</span><span class="gruen">Und feuern an.</span></h2>
                    <p class="text">
                        Freunde sehen deine nächste Einheit, wenn du es erlaubst, und feuern dich vorher an.
                        Verabredet euch zum Lauf: Zone3 trägt ihn bei allen in den Plan ein, jeder mit seinem
                        eigenen Tempo. Oder gründet eine Crew mit gemeinsamem Wochenziel.
                    </p>
                    <p class="satz">Plantreue zählt. <span class="leise">Nicht das Tempo.</span></p>
                    <p class="klein">Tagesform, Puls und was du mit dem Coach besprichst, bleiben immer bei dir.</p>
                </div>
                <div class="stapel">
                    <div v-reveal v-tilt="8" class="card freund lp-up">
                        <div class="rufe" aria-hidden="true">
                            <span v-for="r in rufe" :key="r.text" :style="{ background: `rgb(var(--z-${r.c}))`, ...r.style }">{{ r.text }}</span>
                        </div>
                        <div class="wer"><span class="gesicht">L</span><p>Lena<span>Steht morgen an</span></p></div>
                        <div class="einheit"><small>Tempolauf</small><b>Schwelle 3 × 10 min</b><span class="num">9,5 km · 52 min</span></div>
                        <span class="feuer">Anfeuern</span>
                    </div>
                    <div class="paar">
                        <div v-reveal class="card treff lp-up">
                            <small>Zusammen laufen</small><b>Sa 9:00 · Maschsee</b><p>Locker, 60 min · Tim und Lena dabei</p>
                            <div><span>Euer gemeinsames Tempo</span><strong class="num nw">5:40–6:10 /km</strong></div>
                        </div>
                        <div v-reveal class="card lp-up" style="transition-delay: .08s">
                            <div class="podest">
                                <div v-for="p in podest" :key="p.name" :style="{ background: `rgb(var(--z-${p.c}))`, height: `${p.h}%` }">
                                    <b class="num">{{ p.pct }}</b><span>{{ p.name }}</span><small>{{ p.text }}</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Funktioniert mit -->
        <section id="funktioniert-mit" class="kap">
            <div v-reveal class="wrap mitte lp-up">
                <p class="marke">Funktioniert mit</p>
                <h2><span>Deine Uhr bleibt.</span><span class="leise">Zone3 kommt dazu.</span></h2>
                <p class="text">
                    Egal, womit du läufst: Zone3 holt Läufe, Schlaf und HRV von deiner Uhr und legt den Plan
                    dorthin zurück, wo es geht.
                </p>
            </div>
            <div class="logos" aria-hidden="true">
                <div>
                    <template v-for="n in 2" :key="n">
                        <span v-for="(l, i) in logoband" :key="`${n}-${i}`" :class="{ gesperrt: l.gesperrt }">
                            <PartnerLogo v-if="l.logo" :brand="l.logo" :height="l.h" alt="" />
                            <template v-else>{{ l.text }}</template>
                        </span>
                    </template>
                </div>
            </div>
            <div class="wrap">
                <div class="dienste">
                    <ul>
                        <li v-for="d in dienste.links" :key="d.name">
                            <span>
                                <span class="name" :class="{ gesperrt: d.gesperrt }">
                                    <template v-if="d.logos"><PartnerLogo v-for="l in d.logos" :key="l[0]" :brand="l[0]" :height="l[1]" :alt="d.name" /></template>
                                    <template v-else>{{ d.name }}</template>
                                </span>
                                <span class="was">{{ d.was }}</span>
                            </span>
                            <i class="ok" aria-hidden="true">✓</i>
                        </li>
                    </ul>
                    <div class="handy" aria-hidden="true">
                        <div><ZoneIcon class="icon" /><Wordmark class="wm" /></div>
                    </div>
                    <ul>
                        <li v-for="d in dienste.rechts" :key="d.name">
                            <i class="ok" aria-hidden="true">✓</i>
                            <span>
                                <span class="name">
                                    <template v-if="d.logos">
                                        <PartnerLogo v-for="l in d.logos" :key="l[0]" :brand="l[0]" :height="l[1]" :alt="d.label || d.suffix ? '' : d.name" />
                                        <template v-if="d.label">{{ d.name }}</template>
                                        <template v-else-if="d.suffix"><span class="sr-only">ROUVY </span>{{ d.suffix }}</template>
                                    </template>
                                    <template v-else>{{ d.name }}</template>
                                </span>
                                <span class="was">{{ d.was }}</span>
                            </span>
                        </li>
                    </ul>
                </div>
                <p class="hinweis">Alle Namen und Logos gehören ihren Herstellern. Zone3 ist mit ihnen kompatibel, aber nicht verbunden.</p>
            </div>
        </section>

        <!-- App -->
        <section v-if="showApp" id="iphone-app" class="kap">
            <div class="wrap grid2 app">
                <div v-reveal class="lp-up">
                    <p class="marke" style="--c: rgb(var(--z-strength))">App für iPhone</p>
                    <h2><span>Dein Coach</span><span>in der Tasche<span class="dot">.</span></span></h2>
                    <p class="text">
                        Die Einheit von heute auf dem Sperrbildschirm, der Plan als Widget und jedes Training
                        auf deiner Uhr, bevor du die Schuhe bindest.
                    </p>
                    <ul class="extras"><li v-for="e in appExtras" :key="e">{{ e }}</li></ul>
                    <div class="store">
                        <AppStoreBadge :height="56" />
                        <p>Kostenlos<br />fürs iPhone</p>
                    </div>
                </div>
                <div>
                    <ul ref="bilder" class="bilder" data-landing-shots @scroll.passive="bilderStand">
                        <li v-for="b in appBilder" :key="b.src" class="shot">
                            <img :src="b.src" :alt="b.alt" width="600" height="1304" loading="lazy" decoding="async" />
                        </li>
                    </ul>
                    <p class="wisch">Wischen für mehr →</p>
                    <div v-show="!(amAnfang && amEnde)" class="pfeile">
                        <button type="button" aria-label="Vorheriges Bild" data-landing-shots-prev :disabled="amAnfang" @click="blaettern(-1)">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6" /></svg>
                        </button>
                        <button type="button" aria-label="Nächstes Bild" data-landing-shots-next :disabled="amEnde" @click="blaettern(1)">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6" /></svg>
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Über mich -->
        <section id="ueber-mich" class="kap">
            <div class="wrap grid2 ueber">
                <div v-reveal class="lp-up">
                    <p class="marke">Warum Zone3 kostenlos ist</p>
                    <h2><span>Gebaut,</span><span>weil es sie</span><span>nicht gab<span class="dot">.</span></span></h2>
                    <div class="jan">
                        <div class="bild" style="background-image: url(/images/jan/jan-lauf.jpg)" role="img" aria-label="Jan beim Hamburg-Marathon" />
                        <div class="ziel"><small>Mein Ziel</small><b>Halbmarathon unter 1:30</b></div>
                    </div>
                </div>
                <div v-reveal class="card zitat lp-up">
                    <p class="gross">„Ich habe lange nach der perfekten Trainings-App gesucht. Gefunden habe ich sie nicht. Also habe ich sie selbst gebaut.“</p>
                    <p>
                        Ich bin Jan, Läufer aus Hannover und Webentwickler. Ich wollte einen Plan, der sich nach
                        meiner Woche richtet, jede Einheit auf meine Uhr legt und ehrlich sagt, wie es um mein
                        Ziel steht. Daraus ist Zone3 geworden, und damit trainiere ich jeden Tag selbst auf
                        meine 1:30 hin.
                    </p>
                    <p>
                        Zone3 ist kein Start-up mit Investoren, sondern mein eigenes Projekt. Darum ist es
                        zurzeit kostenlos. Sollte sich das einmal ändern, sage ich es vorher offen an.
                    </p>
                    <div class="wer2">
                        <i style="background-image: url(/images/jan/jan-avatar.jpg)" />
                        <span>Jan<span>Läufer und Entwickler von Zone3</span></span>
                    </div>
                    <div v-if="showApp" class="bewerten">
                        <p><b aria-hidden="true">★★★★★</b>Gefällt dir Zone3? Eine Bewertung im App Store hilft mir sehr.</p>
                        <a :href="APP_STORE_URL + '?action=write-review'" target="_blank" rel="noopener noreferrer">Bewerten</a>
                    </div>
                    <p v-if="showDonate" class="spende">
                        Wer mag, hilft bei den Server- und KI-Kosten:
                        <a :href="DONATE_URL" target="_blank" rel="noopener noreferrer">Zone3 unterstützen</a>
                    </p>
                </div>
            </div>
        </section>

        <!-- km 21,1 · Los -->
        <section id="mitmachen" v-reveal class="los lp-finish" style="background-image: url(/images/moments/rennen.jpg)">
            <div class="wrap">
                <p class="marke" data-km="21.1" style="--c: rgb(var(--z-race))">km 21,1 · Ziel</p>
                <h2>Los<span class="dot">.</span></h2>
                <p class="gross">Deine Uhr. Dein Ziel. In zwei Minuten steht dein Plan.</p>
                <p class="mini">{{ uhren }} oder Apple Watch. Mit Apple oder deiner Mail anmelden. Fragen? Schreib mir einfach.</p>
                <div class="cta">
                    <Link v-if="user" :href="route('dashboard')" class="btn btn-1">Zum Dashboard</Link>
                    <Link v-else-if="canLogin" :href="route('login')" class="btn btn-1">Jetzt kostenlos starten</Link>
                    <a :href="KONTAKT.href" class="btn btn-2">{{ KONTAKT.label }}</a>
                </div>
                <div class="abzeichen"><AppStoreBadge :height="48" /></div>
                <p class="adr">{{ KONTAKT.adresse }}</p>
                <p class="fuss">Kostenlos · ohne Abo · im Browser und als iPhone-App · Apple Health über die iOS-App</p>
            </div>
        </section>

        <footer>
            <div class="wrap">
                <div class="marke-fuss">
                    <span>Zone3 · zone3.run</span>
                    <AppStoreBadge :height="40" />
                </div>
                <div class="links">
                    <a href="/ratgeber">Ratgeber</a>
                    <a href="/blog">Neu in Zone3</a>
                    <a href="/faq">FAQ</a>
                    <a v-if="showDonate" :href="DONATE_URL" target="_blank" rel="noopener noreferrer">Zone3 unterstützen</a>
                    <Link :href="route('privacy')">Datenschutz</Link>
                    <Link :href="route('terms')">Nutzungsbedingungen</Link>
                    <Link :href="route('impressum')">Impressum</Link>
                    <Link v-if="canLogin && !user" :href="route('login')">Anmelden</Link>
                </div>
                <!-- RepDB-Lizenz: der Link muss sichtbar auf der Website stehen. -->
                <a class="quelle" :href="RepDbCredit.url" target="_blank" rel="noopener noreferrer">{{ RepDbCredit.text }}</a>
            </div>
        </footer>
    </div>
</template>

<style scoped>
/* Farben nur aus den Tokens der App: Papier ohne, Nacht mit `html.dark`. */
.lb {
    --bg: rgb(var(--z-bg));
    --surface: rgb(var(--z-surface));
    --surface2: rgb(var(--z-surface-2));
    --line: rgb(var(--z-border));
    --line2: rgb(var(--z-border-strong));
    --ink: rgb(var(--z-ink));
    --ink2: rgb(var(--z-ink-2));
    --ink3: rgb(var(--z-ink-3));
    --accent: rgb(var(--z-accent));
    --accent-text: rgb(var(--z-accent-text));
    --brand: rgb(var(--z-brand));
    /* Dunkle Schrift auf Orange und auf jeder Sportfläche. */
    --on: rgb(var(--z-on-accent));
    /* Fotoflächen: fest dunkel, in Papier wie in Nacht. */
    --night: rgb(11 11 18);
    --out: cubic-bezier(0.23, 1, 0.32, 1);
    --inout: cubic-bezier(0.77, 0, 0.175, 1);

    position: relative;
    min-height: 100vh;
    overflow-x: hidden;
    overflow-x: clip;
    background: var(--bg);
    color: var(--ink);
}
.lb :deep(img), .lb svg { max-width: 100%; }

.wrap { width: 100%; max-width: 72rem; margin: 0 auto; padding: 0 20px; }
.num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }
.nw { white-space: nowrap; }
.dot { color: var(--brand); }
.card { background: var(--surface); border-radius: 28px; padding: 22px; min-width: 0; }
.leise { color: var(--ink3); }
.btn {
    display: inline-flex; height: 56px; align-items: center; justify-content: center;
    border-radius: 999px; padding: 0 30px; font-size: 17px; font-weight: 900; white-space: nowrap;
    transition: transform .2s var(--out), opacity .2s var(--out);
}
.btn:active { transform: scale(.98); }
.btn-1 { background: var(--accent); color: var(--on); box-shadow: 0 10px 40px -8px rgb(var(--z-accent) / .7); }
.btn-2 { background: rgb(255 255 255 / .16); color: white; box-shadow: inset 0 0 0 2px rgb(255 255 255 / .45); backdrop-filter: blur(12px); }
@media (hover: hover) and (pointer: fine) { .btn:hover { opacity: .9; } }

/* ── Kopf mit Laufleiste ── */
.nav {
    position: sticky; top: 0; z-index: 50;
    padding-top: env(safe-area-inset-top);
    background: rgb(var(--z-bg) / .88);
    backdrop-filter: blur(18px);
}
.nav-row { display: flex; height: 60px; align-items: center; justify-content: space-between; gap: 12px; }
.logo { display: flex; align-items: center; gap: 9px; color: var(--ink); }
.nav-links { display: flex; align-items: center; gap: 14px; }
.nav-links .neu { display: none; font-size: 14px; font-weight: 700; color: var(--ink2); }
.nav-btn {
    display: inline-flex; height: 40px; align-items: center; border-radius: 999px; padding: 0 18px;
    background: var(--ink); color: var(--bg); font-size: 14px; font-weight: 900; white-space: nowrap;
}
.strecke { display: flex; height: 24px; align-items: center; gap: 12px; }
.strecke .bahn { position: relative; flex: 1; height: 14px; }
.strecke .bahn i { position: absolute; left: 0; right: 0; top: 5px; height: 4px; border-radius: 99px; background: var(--line); }
.strecke .bahn b { position: absolute; left: 0; top: 5px; height: 4px; border-radius: 99px; background: var(--accent); }
.strecke .bahn u { position: absolute; top: 0; height: 14px; width: 14px; margin-left: -7px; border-radius: 99px; background: var(--accent); box-shadow: 0 0 0 3px var(--bg); }
.strecke > span { width: 5.9rem; text-align: right; font-size: 11px; font-weight: 900; color: var(--ink); }
.strecke > span em { font-style: normal; color: var(--ink3); }

/* ── Aufmacher ── */
.hero { position: relative; color: white; padding: 56px 0 96px; background: var(--night); overflow: hidden; }
.hero .bild { position: absolute; inset: 0; }
.hero .bild img { height: 100%; width: 100%; max-width: none; object-fit: cover; object-position: center 35%; transition: transform .6s var(--out); }
.hero .bild::after {
    content: ""; position: absolute; inset: 0;
    background: linear-gradient(180deg, rgb(11 11 18 / .62) 0%, rgb(11 11 18 / .3) 35%, rgb(11 11 18 / .8) 78%, rgb(11 11 18 / .94) 100%);
}
.hero .wrap { position: relative; display: flex; flex-direction: column; gap: 40px; }
.hero .links { min-width: 0; }
.pill {
    display: inline-flex; align-items: center; gap: 8px; border-radius: 999px; background: rgb(255 255 255 / .16);
    padding: 6px 14px 6px 6px; font-size: 13px; font-weight: 700; backdrop-filter: blur(12px);
}
.pill b {
    border-radius: 999px; background: rgb(var(--z-long)); color: var(--on); padding: 2px 8px;
    font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: .04em;
}
.claim { margin-top: 20px; font-size: 17px; font-weight: 700; color: rgb(255 255 255 / .85); }
h1 { margin-top: 8px; font-size: 11.4vw; line-height: .92; font-weight: 900; letter-spacing: -.055em; }
h1 > span { display: block; }
h1 .umriss { color: transparent; -webkit-text-stroke: 2px white; }
h1 .zeit {
    display: inline-block; background: var(--accent); color: var(--on);
    padding: .02em .16em .06em; border-radius: .14em; transform: rotate(-3deg); margin-left: .06em;
}
.lead { margin-top: 26px; max-width: 32rem; font-size: 18px; font-weight: 500; line-height: 1.35; color: rgb(255 255 255 / .9); }
.cta { margin-top: 30px; display: flex; flex-direction: column; gap: 12px; }
.unter { margin-top: 22px; display: flex; align-items: center; gap: 14px; font-size: 13px; line-height: 1.35; color: rgb(255 255 255 / .7); }
.prognose {
    align-self: center; position: relative; width: min(290px, 100%); height: 170px;
    display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center;
    border-radius: 999px; border: 3px dashed rgb(255 255 255 / .35); background: rgb(11 11 18 / .55); backdrop-filter: blur(12px);
}
.prognose .punkt {
    position: absolute; left: 0; top: 0; height: 16px; width: 16px; border-radius: 99px; background: var(--accent);
    box-shadow: 0 0 24px 6px rgb(var(--z-accent) / .6);
    offset-path: inset(0 round 999px); offset-anchor: center; offset-distance: 12%;
    animation: lb-orbit 6s linear infinite;
}
@keyframes lb-orbit { from { offset-distance: 0%; } to { offset-distance: 100%; } }
.prognose small { font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: .14em; color: rgb(255 255 255 / .7); }
.prognose strong { font-size: 46px; font-weight: 900; letter-spacing: -.04em; line-height: 1.05; }
.prognose em {
    font-style: normal; display: inline-block; margin-top: 2px; border-radius: 999px; background: rgb(var(--z-easy));
    color: var(--on); padding: 3px 10px; font-size: 12px; font-weight: 900; transform: rotate(-2deg);
}

/* Mit Rechner: am Telefon steht er unter dem Titel. `.links` gibt seine
   Kinder an die Spalte ab, `order` setzt den Rechner zwischen Titel und Text. */
.hero .wrap.mit-rechner { gap: 0; }
.hero .mit-rechner .links { display: contents; }
.hero .mit-rechner .links > * { order: 0; }
.hero .mit-rechner .links > .lead, .hero .mit-rechner .links > .cta, .hero .mit-rechner .links > .unter { order: 2; }
.hero .mit-rechner .rechner-platz { order: 1; margin-top: 26px; color: rgb(var(--z-ink)); }

/* ── Laufband ── */
.band { position: relative; z-index: 5; margin: -28px -20px; transform: rotate(-2.5deg); background: var(--accent); padding: 14px 0; overflow: hidden; }
.band > div { display: flex; width: max-content; animation: lb-lauf 28s linear infinite; }
.band span { display: flex; align-items: center; white-space: nowrap; font-size: 26px; font-weight: 900; text-transform: uppercase; letter-spacing: -.03em; color: var(--on); }
.band span::after { content: ""; display: inline-block; height: 12px; width: 12px; border-radius: 99px; background: var(--on); margin: 0 22px; }
@keyframes lb-lauf { to { transform: translateX(-50%); } }

/* ── Kapitel ── */
.kap { padding: 88px 0; scroll-margin-top: 84px; }
.los, .moment { scroll-margin-top: 44px; }
.grid2 { display: grid; gap: 44px; align-items: center; }
.grid2 > * { min-width: 0; }
.marke {
    display: inline-block; border-radius: 10px; padding: 6px 12px; font-size: 13px; font-weight: 900;
    text-transform: uppercase; letter-spacing: .04em; color: var(--on); background: var(--c, var(--accent)); transform: rotate(-3deg);
}
h2 { margin-top: 16px; font-size: clamp(2.5rem, 12vw, 5.4rem); line-height: .92; font-weight: 900; letter-spacing: -.055em; hyphens: auto; }
h2 > span { display: block; }
h2 > span.dot { display: inline; }
h2 .umriss { color: transparent; -webkit-text-stroke: 2px var(--ink); }
h2 .gruen { color: rgb(var(--z-easy-ink)); }
.text { margin-top: 24px; max-width: 28rem; font-size: 17px; line-height: 1.6; color: var(--ink2); }
.text.breit { max-width: 36rem; }
.satz { margin-top: 24px; font-size: 24px; font-weight: 900; letter-spacing: -.02em; line-height: 1.15; }
.satz i { font-style: normal; color: var(--accent-text); }
.stapel { display: grid; gap: 14px; }
.stapel > * { min-width: 0; }

/* 80/20 */
.acht { margin-top: 30px; max-width: 28rem; }
.acht .bar { display: flex; height: 16px; gap: 4px; }
.acht .bar i { border-radius: 99px; }
.acht .leg { margin-top: 8px; display: flex; justify-content: space-between; font-size: 13px; color: var(--ink2); }
.acht .leg b { color: var(--ink); font-weight: 900; }

/* Woche als Säulen */
.woche-kopf { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 10px; }
.woche-kopf b { font-size: 22px; font-weight: 900; letter-spacing: -.03em; }
.woche-kopf span { font-size: 14px; font-weight: 800; }
.saeulen { margin-top: 18px; display: flex; align-items: flex-end; gap: 8px; height: 130px; }
.saeulen div { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: 8px; height: 100%; }
.saeulen i { display: block; width: 100%; border-radius: 12px; background: var(--c); }
.saeulen i.offen { background: var(--soft); box-shadow: inset 0 0 0 2.5px var(--c); }
.saeulen i.frei { height: 22px; background: none; box-shadow: none; border: 2px dashed var(--line2); }
.saeulen span { font-size: 12px; font-weight: 800; color: var(--ink3); height: 22px; display: flex; align-items: center; }
.saeulen .heute span { width: 22px; justify-content: center; border-radius: 99px; background: var(--ink); color: var(--bg); }
.rennzeile { margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--line); display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; font-size: 14px; font-weight: 700; }
.rennzeile i { height: 14px; width: 14px; border-radius: 4px; background: rgb(var(--z-race)); flex: none; }
.rennzeile span { color: var(--ink2); font-weight: 600; }

/* Aufmacher-Karte wie Heute */
.heute-karte { position: relative; border-radius: 28px; overflow: hidden; background: var(--night); }
.heute-karte .foto { height: 150px; background: var(--night) center 30% / cover; }
.heute-karte .flaeche {
    position: relative; margin-top: -34px; padding: 46px 22px 22px; background: rgb(var(--z-tempo)); color: var(--on);
    clip-path: polygon(0 30px, 100% 0, 100% 100%, 0 100%);
}
.heute-karte .art { font-size: 13px; font-weight: 900; text-transform: uppercase; letter-spacing: .03em; }
.heute-karte h3 { margin-top: 4px; font-size: clamp(26px, 8.4vw, 34px); font-weight: 900; letter-spacing: -.04em; line-height: 1; hyphens: auto; }
.zahlen { margin-top: 16px; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.zahlen b { display: block; font-size: clamp(30px, 10vw, 40px); font-weight: 900; letter-spacing: -.04em; line-height: 1; }
.zahlen small { font-size: 12px; font-weight: 800; opacity: .75; }
.profil { margin-top: 16px; display: flex; align-items: flex-end; gap: 3px; height: 44px; }
.profil i { background: rgb(var(--z-on-accent) / .88); border-radius: 4px 4px 0 0; }
.heute-karte .sticker {
    position: absolute; right: 14px; top: 104px; z-index: 2; border-radius: 12px; background: white; color: var(--on);
    padding: 8px 12px; font-size: 13px; font-weight: 900; transform: rotate(-6deg); box-shadow: 0 8px 24px rgb(0 0 0 / .35);
}

/* Körper */
.koerper { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.bereit { grid-column: 1 / -1; display: flex; align-items: center; gap: 16px; }
.ready-ring { position: relative; height: 96px; width: 96px; flex: none; }
.ready-ring svg { height: 100%; width: 100%; transform: rotate(-90deg); }
.ready-ring b { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 32px; font-weight: 900; letter-spacing: -.04em; }
.bereit p { font-size: 15px; line-height: 1.4; color: var(--ink2); min-width: 0; }
.bereit p b { display: block; font-size: 20px; font-weight: 900; letter-spacing: -.02em; color: var(--ink); }
.wert { padding: 16px; }
.wert small { display: block; font-size: 13px; font-weight: 800; color: var(--k); }
.wert b { font-size: 34px; font-weight: 900; letter-spacing: -.04em; }
.wert b span { font-size: 13px; font-weight: 700; color: var(--ink3); letter-spacing: 0; margin-left: 3px; }
.wert em { display: block; font-style: normal; font-size: 12px; font-weight: 800; color: var(--ink3); }
.vorschlag .kopf { font-size: 13px; font-weight: 900; text-transform: uppercase; letter-spacing: .03em; color: var(--accent-text); }
.vorschlag .neu { margin-top: 12px; border-radius: 20px; background: rgb(var(--z-easy)); color: var(--on); padding: 16px; }
.vorschlag .neu s { font-size: 14px; font-weight: 800; opacity: .7; }
.vorschlag .neu b { display: block; font-size: 28px; font-weight: 900; letter-spacing: -.03em; line-height: 1.1; }
.vorschlag > p:not(.kopf) { margin-top: 12px; font-size: 15px; line-height: 1.5; color: var(--ink2); }
.zwei { margin-top: 14px; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.zwei span { display: flex; height: 46px; align-items: center; justify-content: center; border-radius: 999px; font-size: 15px; font-weight: 900; background: var(--surface2); }
.zwei span.ja { background: var(--accent); color: var(--on); }

/* Coach: Foto-Moment mit Schrägen */
.moment {
    position: relative; color: white; padding: 120px 0; background: var(--night) center / cover;
    clip-path: polygon(0 40px, 100% 0, 100% calc(100% - 40px), 0 100%);
}
.moment::before { content: ""; position: absolute; inset: 0; background: rgb(11 11 18 / .72); }
.moment .wrap { position: relative; }
.moment h2 .farbe { color: var(--accent); }
.moment .text { color: rgb(255 255 255 / .82); }
.chat { display: grid; gap: 8px; }
.chat p { max-width: 88%; border-radius: 22px; padding: 12px 16px; font-size: 16px; line-height: 1.45; }
.chat .ich { justify-self: end; background: var(--accent); color: var(--on); font-weight: 600; border-bottom-right-radius: 6px; }
.chat .er { justify-self: start; background: rgb(28 28 38); color: white; border-bottom-left-radius: 6px; }
.chat .sys { justify-self: center; max-width: 100%; background: none; padding: 2px 0; font-size: 12px; font-weight: 700; color: rgb(255 255 255 / .65); }
.chat .er.pkt { display: flex; gap: 5px; padding: 16px; }
.chat .er.pkt i { height: 8px; width: 8px; border-radius: 99px; background: rgb(255 255 255 / .6); }
.coachkopf { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; font-size: 14px; font-weight: 800; }
.coachkopf i {
    display: flex; height: 36px; width: 36px; align-items: center; justify-content: center; border-radius: 99px;
    background: rgb(var(--z-easy)); color: var(--on); font-style: normal; font-weight: 900;
}

/* Ich */
.drei { margin-top: 44px; display: grid; gap: 14px; }
.drei .card { display: flex; flex-direction: column; }
.drei small { font-size: 13px; font-weight: 900; text-transform: uppercase; letter-spacing: .03em; color: var(--ink3); }
.drei .fuss { margin-top: auto; font-size: 15px; font-weight: 800; }
.drei .fuss span { color: var(--ink3); }
.wring { position: relative; margin: 22px auto; height: 150px; width: 150px; }
.wring svg { height: 100%; width: 100%; transform: rotate(-90deg); }
.wring div { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.wring b { font-size: 30px; line-height: 1.05; font-weight: 900; letter-spacing: -.03em; }
.wring span { font-size: 10px; white-space: nowrap; color: var(--ink3); font-weight: 700; }
.faecher { position: relative; margin: 22px auto; height: 172px; width: 100%; }
.faecher div {
    position: absolute; bottom: 0; left: 50%; height: 150px; width: 112px; border-radius: 20px; padding: 12px; color: var(--on);
    transform: translateX(calc(-50% + var(--x))) rotate(var(--r)); transform-origin: bottom center;
    box-shadow: 0 6px 18px rgb(0 0 0 / .25); transition: transform .9s var(--inout);
}
.faecher b { display: block; font-size: 17px; font-weight: 900; line-height: 1.1; }
.faecher span { display: block; margin-top: 4px; font-size: 11px; font-weight: 800; line-height: 1.2; }
.suche { margin: 22px 0; display: grid; gap: 8px; }
.suche .feld { display: flex; align-items: center; gap: 8px; border-radius: 999px; background: var(--surface2); padding: 12px 18px; font-size: 17px; font-weight: 800; }
.suche .treffer {
    display: flex; align-items: center; justify-content: space-between; gap: 8px; border-radius: 20px;
    background: rgb(var(--z-bike)); color: var(--on); padding: 12px 16px; transform: rotate(-1.5deg);
}
.suche .treffer small { color: var(--on); display: block; }
.suche .treffer b { font-size: 17px; font-weight: 900; }
.suche .treffer strong { font-size: 26px; font-weight: 900; }

/* Freunde */
.freund { position: relative; padding-top: 104px; overflow: hidden; }
.rufe span {
    position: absolute; top: var(--t); border-radius: 999px; padding: 8px 14px; font-size: 14px; font-weight: 900;
    color: var(--on); white-space: nowrap; transform: rotate(var(--r));
}
.freund .wer { display: flex; align-items: center; gap: 12px; }
.gesicht {
    display: flex; height: 40px; width: 40px; flex: none; align-items: center; justify-content: center; border-radius: 99px;
    background: rgb(var(--z-strength)); color: var(--on); font-weight: 900;
}
.freund .wer p { flex: 1; min-width: 0; font-size: 15px; font-weight: 800; }
.freund .wer p span { display: block; font-size: 13px; font-weight: 600; color: var(--ink3); }
.einheit { margin-top: 14px; border-radius: 18px; background: var(--surface2); border-left: 8px solid rgb(var(--z-tempo)); padding: 12px 14px; }
.einheit small { font-size: 12px; font-weight: 900; text-transform: uppercase; color: rgb(var(--z-tempo-ink)); }
.einheit b { display: block; font-size: 19px; font-weight: 900; letter-spacing: -.02em; }
.einheit span { font-size: 14px; color: var(--ink2); font-weight: 600; }
.feuer { margin-top: 12px; display: flex; height: 48px; align-items: center; justify-content: center; border-radius: 999px; background: var(--accent); color: var(--on); font-size: 15px; font-weight: 900; }
.paar { display: grid; gap: 14px; }
.paar > * { min-width: 0; }
.treff small { font-size: 12px; font-weight: 900; text-transform: uppercase; color: rgb(var(--z-easy-ink)); }
.treff b { display: block; margin-top: 2px; font-size: 19px; font-weight: 900; letter-spacing: -.02em; }
.treff p { font-size: 14px; color: var(--ink2); }
.treff div { margin-top: 12px; border-radius: 16px; background: rgb(var(--z-easy)); color: var(--on); padding: 10px 14px; }
.treff div span { display: block; font-size: 12px; font-weight: 800; }
.treff div strong { font-size: 20px; font-weight: 900; }
.podest { display: flex; align-items: flex-end; gap: 8px; height: 100%; min-height: 150px; }
.podest div { flex: 1; min-width: 0; border-radius: 16px 16px 6px 6px; padding: 10px 2px; text-align: center; color: var(--on); }
.podest b { display: block; font-size: clamp(15px, 5vw, 22px); font-weight: 900; letter-spacing: -.03em; white-space: nowrap; }
.podest span { display: block; font-size: 13px; font-weight: 900; }
.podest small { display: block; font-size: 11px; font-weight: 700; white-space: nowrap; }
.klein { margin-top: 14px; max-width: 28rem; font-size: 13px; line-height: 1.55; color: var(--ink3); }

/* Funktioniert mit */
.mitte { text-align: center; }
.mitte .text { margin-left: auto; margin-right: auto; }
.logos { margin-top: 44px; overflow: hidden; }
.logos > div { display: flex; width: max-content; align-items: center; animation: lb-lauf 40s linear infinite; }
.logos span { display: flex; height: 48px; align-items: center; margin: 0 30px; font-size: 24px; font-weight: 900; white-space: nowrap; }
.logos span span { margin: 0; }
.gesperrt { letter-spacing: .14em; }
.dienste { margin-top: 48px; display: grid; gap: 22px; align-items: center; }
.dienste ul { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.dienste li { display: flex; align-items: center; gap: 10px; border-radius: 18px; background: var(--surface); padding: 12px 14px; min-width: 0; }
.dienste li > span { min-width: 0; }
.dienste .name { display: flex; flex-wrap: wrap; min-height: 32px; align-items: center; gap: 4px 8px; font-size: 15px; font-weight: 900; line-height: 1.1; }
.dienste .was { display: block; font-size: 12px; line-height: 1.35; color: var(--ink3); }
.dienste .ok { display: none; height: 32px; width: 32px; flex: none; align-items: center; justify-content: center; border-radius: 99px; background: var(--accent); color: var(--on); font-style: normal; font-weight: 900; }
.handy { margin: 0 auto; height: 220px; width: 112px; border-radius: 28px; background: var(--line2); padding: 5px; transform: rotate(4deg); }
.handy div { display: flex; height: 100%; flex-direction: column; align-items: center; justify-content: center; gap: 10px; border-radius: 23px; background: var(--accent); color: var(--on); }
.handy .icon { height: 44px; width: 44px; }
.handy .wm { height: 15px; width: auto; }
.hinweis { margin-top: 36px; text-align: center; font-size: 13px; color: var(--ink3); }

/* App */
.extras { margin-top: 22px; display: flex; flex-wrap: wrap; gap: 8px; }
.extras li { border-radius: 999px; background: var(--surface); padding: 7px 14px; font-size: 13px; font-weight: 800; }
.store { margin-top: 28px; display: flex; align-items: center; gap: 14px; font-size: 13px; line-height: 1.35; color: var(--ink3); }
.bilder { display: flex; gap: 12px; overflow-x: auto; margin: 0 -20px; padding: 16px 20px 22px; scrollbar-width: none; }
.bilder::-webkit-scrollbar { display: none; }
.shot { flex: none; width: 200px; border-radius: 26px; overflow: hidden; background: var(--surface2); }
.shot img { display: block; width: 100%; height: auto; }
.shot:nth-child(even) { transform: rotate(2deg); }
.shot:nth-child(odd) { transform: rotate(-2deg); }
.wisch { font-size: 13px; color: var(--ink3); }
.pfeile { display: none; gap: 10px; }
.pfeile button {
    display: flex; height: 48px; width: 48px; align-items: center; justify-content: center;
    border-radius: 999px; background: var(--ink); color: var(--bg);
    transition: transform .2s var(--out), opacity .2s var(--out);
}
.pfeile button svg { height: 22px; width: 22px; }
.pfeile button:active { transform: scale(.94); }
.pfeile button:disabled { opacity: .25; cursor: default; transform: none; }
.pfeile button:focus-visible { outline: 3px solid var(--accent); outline-offset: 3px; }
@media (hover: hover) and (pointer: fine) { .pfeile button:not(:disabled):hover { opacity: .85; } }

/* Über mich */
.jan { position: relative; margin-top: 30px; }
.jan .bild { aspect-ratio: 4 / 5; border-radius: 28px; background: var(--night) 30% 35% / cover; }
.jan .ziel { position: absolute; left: -6px; bottom: 22px; max-width: 92%; border-radius: 16px; background: rgb(var(--z-long)); color: var(--on); padding: 12px 16px; transform: rotate(-4deg); }
.jan .ziel small { display: block; font-size: 12px; font-weight: 900; text-transform: uppercase; }
.jan .ziel b { display: block; font-size: 26px; font-weight: 900; letter-spacing: -.03em; line-height: 1.05; }
.zitat .gross { font-size: 22px; font-weight: 800; line-height: 1.3; letter-spacing: -.01em; }
.zitat p + p { margin-top: 16px; font-size: 17px; line-height: 1.6; color: var(--ink2); }
.wer2 { margin-top: 24px; display: flex; align-items: center; gap: 12px; font-size: 15px; font-weight: 800; }
.wer2 i { height: 44px; width: 44px; border-radius: 99px; background: var(--surface2) center / cover; flex: none; }
.wer2 span span { display: block; font-size: 13px; font-weight: 600; color: var(--ink3); }
.bewerten { margin-top: 22px; display: flex; align-items: center; justify-content: space-between; gap: 14px; border-radius: 20px; background: var(--surface2); padding: 14px 16px; }
.zitat .bewerten p { margin: 0; font-size: 15px; line-height: 1.35; color: var(--ink2); min-width: 0; }
.bewerten b { display: block; color: rgb(var(--z-tempo-ink)); letter-spacing: .15em; }
.bewerten a { display: inline-flex; height: 42px; flex: none; align-items: center; border-radius: 999px; background: var(--accent); color: var(--on); padding: 0 16px; font-weight: 900; }
.zitat p.spende { margin-top: 22px; border-top: 1px solid var(--line); padding-top: 18px; font-size: 15px; color: var(--ink3); }
.spende a { font-weight: 800; color: var(--accent-text); }

/* Ziel */
.los {
    position: relative; color: white; text-align: center; padding: 200px 0 100px; background: var(--night) center 40% / cover;
    clip-path: polygon(0 40px, 100% 0, 100% 100%, 0 100%);
}
.los::before { content: ""; position: absolute; inset: 0; background: linear-gradient(180deg, rgb(11 11 18 / .55), rgb(11 11 18 / .82)); }
.los .wrap { position: relative; }
.los h2 { font-size: 34vw; line-height: .8; letter-spacing: -.07em; margin-top: 18px; }
/* Der Punkt im Logo bleibt blau, auch auf dem Foto in Papier. */
.los h2 .dot { color: rgb(10 132 255); }
.los .gross { margin: 26px auto 0; max-width: 32rem; font-size: 19px; font-weight: 600; }
.los .mini { margin: 8px auto 0; max-width: 32rem; font-size: 15px; color: rgb(255 255 255 / .75); line-height: 1.5; }
.los .cta { align-items: center; justify-content: center; }
.los .abzeichen { margin-top: 22px; display: flex; justify-content: center; }
.los .adr { margin-top: 18px; font-size: 15px; color: rgb(255 255 255 / .75); }
.los .fuss { margin-top: 36px; font-size: 13px; font-weight: 700; color: rgb(255 255 255 / .65); line-height: 1.5; }

footer { padding: 30px 0 calc(36px + env(safe-area-inset-bottom)); font-size: 13px; color: var(--ink3); }
footer .wrap { display: flex; flex-direction: column; align-items: center; gap: 14px; text-align: center; }
footer .marke-fuss { display: flex; flex-direction: column; gap: 10px; align-items: inherit; }
footer .links { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px 18px; font-weight: 600; }
footer .quelle { font-size: 12px; }
@media (hover: hover) and (pointer: fine) { footer a:hover { color: var(--ink); } }

/* ── Auftritte beim Scrollen (Klassen aus vReveal und vTilt) ── */
.lp-reveal.lp-up { opacity: 0; transform: translateY(40px); transition: opacity .8s var(--out), transform .9s var(--out); }
.lp-reveal.lp-up.is-in { opacity: 1; transform: none; }
.lp-reveal.lp-pop > * { opacity: 0; transform: scale(.85) translateY(16px); transition: opacity .6s var(--out), transform .7s var(--out); }
.lp-reveal.lp-pop.is-in > * { opacity: 1; transform: none; }
.lp-reveal.lp-pop.is-in > :nth-child(2) { transition-delay: .08s; }
.lp-reveal.lp-pop.is-in > :nth-child(3) { transition-delay: .16s; }
.lp-reveal.lp-pop.is-in > :nth-child(4) { transition-delay: .24s; }
.lp-reveal.lp-pop.is-in > :nth-child(5) { transition-delay: .32s; }
.lp-tilt {
    transform: perspective(900px) rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg));
    transition: transform .5s var(--out), opacity .8s var(--out);
    will-change: transform;
}
.lp-reveal.lp-up.lp-tilt.is-in { transform: perspective(900px) rotateX(var(--rx, 0deg)) rotateY(var(--ry, 0deg)); }
.lp-reveal.lp-up.lp-tilt:not(.is-in) { transform: translateY(40px); }
.lp-bar { transform: scaleY(0); transform-origin: bottom; transition: transform 1s var(--out); }
.is-in .lp-bar { transform: scaleY(1); }
.lp-grow-x { transform: scaleX(0); transform-origin: left; transition: transform 1.2s var(--out); }
.is-in .lp-grow-x { transform: scaleX(1); }
.lp-ring { stroke-dasharray: 0 100; transition: stroke-dasharray 1.6s var(--out) .2s; }
.is-in .lp-ring { stroke-dasharray: var(--ziel) 100; }
.lp-fan:not(.is-in) .faecher div { transform: translateX(-50%) rotate(0deg); }
.lp-chat > * { opacity: 0; transform: translateY(16px) scale(.96); transition: opacity .5s var(--out), transform .6s var(--out); }
.lp-chat.is-in > * { opacity: 1; transform: none; }
.lp-chat.is-in > :nth-child(1) { transition-delay: .1s; }
.lp-chat.is-in > :nth-child(2) { transition-delay: .9s; }
.lp-chat.is-in > :nth-child(3) { transition-delay: 1.5s; }
.lp-chat.is-in > :nth-child(4) { transition-delay: 2.1s; }
.lp-chat.is-in > :nth-child(5) { transition-delay: 2.7s; }
.lp-dot { animation: lb-dot 1.2s ease-in-out infinite; }
@keyframes lb-dot { 0%, 60%, 100% { opacity: .35; transform: none; } 30% { opacity: 1; transform: translateY(-3px); } }
.lp-finish h2 { opacity: 0; transform: scale(.7); transition: opacity .8s var(--out), transform 1.1s var(--out); }
.lp-finish.is-in h2 { opacity: 1; transform: none; }

@media (prefers-reduced-motion: reduce) {
    .band > div, .logos > div, .prognose .punkt, .lp-dot { animation: none !important; }
    .hero .bild img { transition: none; }
    .pfeile button { transition: none; }
    .pfeile button:active { transform: none; }
}

/* ── Desktop ── */
@media (min-width: 900px) {
    .podest b { font-size: clamp(15px, 1.25vw, 22px); }
    .nav-links .neu { display: inline; }
    .hero { padding: 110px 0 150px; }
    .hero .wrap { flex-direction: row; align-items: flex-end; justify-content: space-between; }
    h1 { font-size: 6.6rem; }
    h1 .umriss { -webkit-text-stroke-width: 3px; }
    .lead { font-size: 20px; }
    .cta { flex-direction: row; }
    .prognose { flex: none; width: 320px; height: 190px; margin-bottom: 30px; }
    /* Bis 1100 px bleibt der Rechner unter dem Titel, nur schmaler. */
    .hero .wrap.mit-rechner { flex-direction: column; align-items: flex-start; }
    .hero .mit-rechner .rechner-platz { max-width: 470px; margin-top: 34px; }
    .prognose strong { font-size: 50px; }
    .band span { font-size: 34px; }
    .kap { padding: 120px 0; }
    .grid2 { grid-template-columns: 1fr 1fr; gap: 80px; }
    .grid2 .rechts { order: 2; }
    .saeulen { height: 170px; }
    .heute-karte .foto { height: 190px; }
    .koerper { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .moment { padding: 170px 0; clip-path: polygon(0 80px, 100% 0, 100% calc(100% - 80px), 0 100%); }
    .drei { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .paar { grid-template-columns: 1fr 1fr; }
    .dienste { grid-template-columns: 1fr auto 1fr; gap: 40px; }
    .dienste ul { grid-template-columns: 1fr; }
    .dienste li { border-radius: 999px; padding: 10px 18px; width: 310px; }
    .dienste ul:first-child li { margin-left: auto; justify-content: space-between; }
    .dienste .ok { display: flex; }
    .handy { height: 360px; width: 180px; border-radius: 34px; padding: 6px; }
    .handy div { border-radius: 28px; }
    .handy .icon { height: 64px; width: 64px; }
    .grid2.app { grid-template-columns: minmax(0, 1fr) minmax(0, 1.1fr); }
    /* Der Innenabstand hält die gedrehten Ecken in der Reihe: eine Reihe,
       die seitlich scrollt, schneidet auch oben, unten und links ab. */
    /* Rechts reicht die Reihe über den Satzspiegel hinaus bis kurz vor den
       Bildrand (20 px Luft, auch für eine Bildlaufleiste): bei 1440 px
       stehen so drei Bilder ganz da statt zweieinhalb. */
    .bilder { margin: 0 calc(-1 * max(16px, (100vw - 72rem) / 2)) 0 -16px; padding: 20px 16px 26px; scroll-padding: 0 16px; }
    .shot { width: 220px; }
    .wisch { display: none; }
    .pfeile { display: flex; }
    .grid2.ueber { grid-template-columns: minmax(0, .9fr) minmax(0, 1.1fr); align-items: start; }
    .jan .bild { aspect-ratio: 3 / 4; }
    .zitat { padding: 32px; }
    .zitat .gross { font-size: 24px; }
    .los { padding: 300px 0 130px; clip-path: polygon(0 80px, 100% 0, 100% 100%, 0 100%); }
    .los h2 { font-size: 14rem; }
    footer .wrap { flex-direction: row; justify-content: space-between; text-align: left; }
    footer .marke-fuss { align-items: flex-start; }
    footer .links { justify-content: flex-start; }
}
@media (max-width: 359px) {
    .wrap { padding: 0 16px; }
    .bilder { margin: 0 -16px; padding-left: 16px; padding-right: 16px; }
    .card { padding: 18px; }
    .wert { padding: 14px; }
    .btn { font-size: 16px; padding: 0 22px; }
    .faecher div { width: 96px; }
    .bewerten { flex-direction: column; align-items: flex-start; }
    .dienste .name { font-size: 14px; }
    .podest b { font-size: 16px; }
    .podest small { font-size: 10px; }
    .strecke > span { width: 5.4rem; }
    .rufe span { font-size: 13px; padding: 7px 12px; }
}

/* Ab 1100 px (Board C1): Text links, Rechner rechts daneben. */
@media (min-width: 1100px) {
    .hero .wrap.mit-rechner {
        display: grid; grid-template-columns: minmax(0, 1fr) 430px; column-gap: 56px; align-items: start;
    }
    .hero .mit-rechner .links { display: block; }
    .hero .mit-rechner .rechner-platz { max-width: none; margin-top: 10px; }
    .hero .mit-rechner h1 { font-size: clamp(4.4rem, 7.4vw - 1.6rem, 6.2rem); }
}
</style>
