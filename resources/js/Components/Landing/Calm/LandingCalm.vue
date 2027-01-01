<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import AppStoreBadge from '@/Components/Brand/AppStoreBadge.vue';
import PartnerLogo from '@/Components/Brand/PartnerLogo.vue';
import GoalPicker from '@/Components/Landing/Calm/GoalPicker.vue';
import { isNativeApp } from '@/Composables/useNativeApp';
import { DONATE_URL } from '@/donate';
import { RepDbCredit } from '@/credits';
import { vReveal } from '@/Composables/useLandingMotion';

/**
 * Die ruhige Startseite (Jan, 01.01.2027: „Ich finde man versteht nicht so
 * richtig was man machen soll … Wir sollten es einfach und intuitiv bauen.“,
 * Mockup „Ruhige Startseite“ abgenommen: „Viel besser! Direkt für alle.“).
 *
 * Ein Versprechen, ein Knopf, eine Frage. Alles Weitere steht zugeklappt
 * unter „Mehr, wenn du willst“. `Welcome.vue` zeigt sie im Zweig `bold`
 * (Route `/`, `BigUpdate`), der alte Stand steht im anderen Zweig.
 *
 * Farben nur aus den Tokens (`--z-*`), die Seite folgt dem Gerät (Papier
 * ohne, Nacht mit `html.dark`). Fest dunkel sind nur die Fotoflächen und der
 * Coach. Wie überall in der Werbung nur die Dienste, die genannt werden
 * dürfen (siehe CLAUDE.md, „Funktioniert mit“); Polar und Apple Watch nur als
 * Name, Suunto erst nach der Freischaltung.
 */
const props = defineProps({
    canLogin:    { type: Boolean, default: false },
    rouvyDirect: { type: Boolean, default: false },
    suunto:      { type: Boolean, default: false },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);

// Spenden und die iPhone-App nur im Browser (Apple/Google, siehe donate.js).
const showDonate = !isNativeApp();
const showApp = !isNativeApp();

const uhren = computed(() => (props.suunto ? 'Garmin, COROS, Suunto' : 'Garmin, COROS'));
// Nur, was die App kann: Polar liest nur, die Apple Watch gibt es nur in der iPhone-App.
const watchNames = computed(() => (props.suunto ? 'Garmin, COROS, Suunto und die Apple Watch (in der iPhone-App)' : 'Garmin, COROS und die Apple Watch (in der iPhone-App)'));
const watchNamesOr = computed(() => (props.suunto ? 'Garmin, COROS, Suunto oder Apple Watch' : 'Garmin, COROS oder Apple Watch'));
const kontakt = 'mailto:jan.anders@zone3.run?subject=' + encodeURIComponent('Frage zu Zone3');

// Der Knopf oben führt direkt zur Anmeldung. Die gewählte Kachel zählt nur
// als Quelle (`?ref=start-<ziel>`), erst ein Tipp setzt sie (Jan: Antwort 4).
const picked = ref(null);
const startHref = computed(() => route('login') + (picked.value ? `?ref=start-${picked.value}` : ''));

// Der Sticker im Aufmacher wechselt das Ziel; bei „Bewegung reduzieren“ steht er.
const ZIELE = [
    ['deine ersten 5\u00A0km', 'easy'],
    ['dein Comeback', 'swim'],
    ['den Halbmarathon unter 2:00', 'tempo'],
    ['deinen ersten Marathon', 'race'],
    ['die eine Runde mehr im Backyard', 'bike'],
];
const ziel = ref(0);
let timer = null;
onMounted(() => {
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
    timer = setInterval(() => { ziel.value = (ziel.value + 1) % ZIELE.length; }, 2600);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="lc" data-landing-calm>
        <header class="nav">
            <div class="wrap">
                <a href="#top" class="marke" aria-label="Zone3">
                    <ZoneIcon class="h-8 w-8" />
                    <Wordmark class="h-[19px] w-auto" />
                </a>
                <Link v-if="user" :href="route('dashboard')" class="login">Dashboard</Link>
                <Link v-else-if="canLogin" :href="route('login')" class="login">Anmelden</Link>
            </div>
        </header>

        <!-- 1 · Aufmacher: ein Versprechen, ein Knopf -->
        <section id="top" class="hero">
            <div class="foto" aria-hidden="true">
                <img src="/images/login/hero.jpg" alt="" fetchpriority="high" />
            </div>
            <div class="wrap">
                <div class="links">
                    <span class="ziel-sticker" :style="{ '--sc': `var(--z-${ZIELE[ziel][1]})` }" data-landing-sticker>
                        <i>Für</i><span :key="ziel" class="w">{{ ZIELE[ziel][0] }}</span>
                    </span>
                    <h1>Lauf los<span class="dot">.</span><br /><span class="o">Wir planen</span><br />den Rest.</h1>
                    <p class="lead">Zone3 baut dir einen Trainingsplan, der in deine Woche passt, und legt deine Läufe auf deine Uhr.</p>
                    <div class="act">
                        <Link v-if="user" :href="route('dashboard')" class="btn">Zum Dashboard</Link>
                        <a v-else :href="startHref" class="btn" data-landing-cta>Kostenlos starten</a>
                        <div class="sub">
                            <AppStoreBadge :height="44" />
                            <span>Zurzeit kostenlos<br />Browser und iPhone</span>
                        </div>
                    </div>
                </div>
                <div class="screen" aria-hidden="true">
                    <span>So sieht dein Morgen aus</span>
                    <img src="/images/app-store/mutig/heute.jpg" alt="" loading="lazy" />
                </div>
            </div>
        </section>

        <!-- 2 · Eine Frage -->
        <section class="frage">
            <div class="wrap">
                <div class="kopf">
                    <div>
                        <span class="eyebrow" style="--c: var(--z-long)">Eine Frage</span>
                        <h2>Was hast du vor<span class="dot">?</span></h2>
                    </div>
                    <p class="t">Tipp an, was passt. Den Rest fragt Zone3 beim Start, in vier kurzen Schritten.</p>
                </div>
                <GoalPicker @pick="picked = $event" />
            </div>
        </section>

        <!-- 3 · So geht's -->
        <section class="so">
            <div class="wrap">
                <span class="eyebrow" style="--c: var(--z-swim)">So geht's</span>
                <h2>Drei Schritte<span class="dot">.</span> <span class="leise">Zwei Minuten.</span></h2>
                <div class="schritte">
                    <div v-reveal class="schritt lp-up">
                        <span class="n" aria-hidden="true">1</span>
                        <h3>Ziel und Zeit</h3>
                        <p>Dein Ziel, deine Tage, wie lange du pro Tag Zeit hast. Mehr nicht.</p>
                    </div>
                    <div v-reveal class="schritt lp-up" style="transition-delay: .08s">
                        <span class="n" aria-hidden="true">2</span>
                        <h3>Uhr verbinden</h3>
                        <p>Zone3 holt deine Läufe von der Uhr. {{ watchNames }} bekommen deine Einheiten zurück.</p>
                        <div class="logos">
                            <PartnerLogo brand="garmin" :height="20" />
                            <PartnerLogo brand="coros" :height="18" />
                            <PartnerLogo v-if="suunto" brand="suunto" :height="18" />
                            <span class="nm">POLAR</span>
                            <span class="nm2">Apple Watch</span>
                            <span class="ohne">oder ohne Uhr</span>
                        </div>
                    </div>
                    <div v-reveal class="schritt lp-up" style="transition-delay: .16s">
                        <span class="n" aria-hidden="true">3</span>
                        <h3>Morgens loslaufen</h3>
                        <p>Du siehst, was heute dran ist. Mit {{ watchNamesOr }} steht die Einheit schon auf der Uhr.</p>
                        <div class="karte" aria-hidden="true">
                            <div class="f" style="background-image: url(/images/moments/feld.jpg)" />
                            <span class="stk">Liegt auf deiner Uhr</span>
                            <div class="fl">
                                <p class="art">Lockerer Lauf · Z2</p>
                                <h4>Locker mit Steigerungen</h4>
                                <div class="z">
                                    <span><b class="num">6,5</b><small>km</small></span>
                                    <span><b class="num">40</b><small>min</small></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- 4 · Der Coach -->
        <section class="coach">
            <div class="wrap grid">
                <div v-reveal class="lp-up">
                    <span class="eyebrow" style="--c: var(--z-easy)">Dein Coach</span>
                    <h2>Schlecht geschlafen<span class="dot">?</span> <span class="leise">Er sieht es.</span></h2>
                    <p class="t">Passt die Einheit nicht zur Nacht oder zu deiner Woche, schlägt er etwas anderes vor. Und wenn du ihm schreibst, ändert er den Plan.</p>
                    <p class="satz">Er schlägt vor. <i>Du entscheidest.</i></p>
                </div>
                <div v-reveal class="chat lp-up" aria-hidden="true">
                    <div class="kopf"><i>A</i>Alex, dein Coach</div>
                    <p class="er">Nur 5:40&nbsp;h Schlaf und deine HRV liegt unter deinem Normalbereich. Magst du heute lieber locker laufen?</p>
                    <div class="vor"><small>Vorschlag für heute</small><s>5&nbsp;×&nbsp;800&nbsp;m</s><b>35&nbsp;min locker</b></div>
                    <p class="ich">Ja, passt. Die Intervalle dann Freitag?</p>
                    <p class="sys">Plan angepasst · Freitag</p>
                </div>
            </div>
        </section>

        <!-- 5 · Mehr, wenn du willst -->
        <section class="mehr">
            <div class="wrap">
                <div>
                    <span class="eyebrow" style="--c: var(--z-strength)">Mehr, wenn du willst</span>
                    <h2>Alles andere<span class="dot">.</span> <span class="leise">Aufgeklappt, wenn du magst.</span></h2>
                </div>
                <div data-landing-more>
                    <details style="--c: var(--z-long)">
                        <summary><i class="pt" />Freunde und Crews</summary>
                        <div class="in">Freunde sehen deine nächste Einheit, wenn du es erlaubst, und feuern dich vorher an. Verabredet euch zum Lauf oder gründet eine Crew mit gemeinsamem Wochenziel. Es zählt Plantreue, nicht Tempo.</div>
                    </details>
                    <details style="--c: var(--z-bike)">
                        <summary><i class="pt" />Rad und Kraft</summary>
                        <div class="in">Lockere Radeinheiten und Kraft kommen in den Plan, wenn du willst. Radeinheiten gehen an Zwift oder ROUVY, Kraft mit Bildern zu jeder Übung.</div>
                    </details>
                    <details v-if="showApp" style="--c: var(--z-strength)">
                        <summary><i class="pt" />iPhone-App</summary>
                        <div class="in">Die Einheit von heute als Widget und auf dem Sperrbildschirm, der Plan auf der Apple Watch, Schlaf und HRV aus Apple Health.</div>
                    </details>
                    <details style="--c: var(--z-race)">
                        <summary><i class="pt" />Alle Verbindungen</summary>
                        <div class="in">
                            <ul>
                                <li><b>{{ uhren }}</b> · Läufe, Schlaf, HRV; die Läufe des Plans auf die Uhr</li>
                                <li><b>Polar</b> · Läufe, Schlaf, HRV</li>
                                <li><b>Apple Watch und Apple Health</b> · in der iPhone-App</li>
                                <li v-if="rouvyDirect"><b>Zwift, ROUVY, MyWhoosh</b> · Radeinheiten, auch über intervals.icu</li>
                                <li v-else><b>Zwift, ROUVY, MyWhoosh</b> · Radeinheiten über intervals.icu</li>
                                <li><b>FIT-Datei</b> · jede Uhr, auch alte Läufe</li>
                                <li><b>Telegram</b> · der Coach im Messenger</li>
                            </ul>
                        </div>
                    </details>
                </div>
            </div>
        </section>

        <!-- 6 · Wer dahintersteckt -->
        <section class="wer">
            <div class="wrap">
                <span class="eyebrow">Wer dahintersteckt</span>
                <div class="grid">
                    <div v-reveal class="jan lp-up">
                        <div class="b" style="background-image: url(/images/jan/jan-lauf.jpg)" aria-hidden="true" />
                        <div>
                            <q>Ich habe die Trainings-App gesucht, die sich nach meiner Woche richtet. Gefunden habe ich sie nicht. Also habe ich sie gebaut.</q>
                            <p>Jan, Läufer aus Hannover. Kein Start-up, keine Investoren. Darum ist Zone3 zurzeit kostenlos; ändert sich das, sage ich es vorher.</p>
                        </div>
                    </div>
                    <div class="fakten">
                        <div class="fakt"><small>Preis</small><b>Zurzeit kostenlos</b></div>
                        <div class="fakt"><small>Wo</small><b>Browser und iPhone-App</b></div>
                        <div class="fakt"><small>Deine Daten</small><b>KI nur mit deinem Ja</b></div>
                        <div class="fakt"><small>Aussteigen</small><b>Konto jederzeit löschen</b></div>
                    </div>
                </div>
            </div>
        </section>

        <!-- 7 · Los -->
        <section id="mitmachen" class="los">
            <div class="foto" style="background-image: url(/images/moments/rennen.jpg)" aria-hidden="true" />
            <div class="wrap">
                <h2>Los<span class="dot">.</span></h2>
                <p>In zwei Minuten steht dein Plan.</p>
                <div class="act">
                    <Link v-if="user" :href="route('dashboard')" class="btn">Zum Dashboard</Link>
                    <a v-else :href="startHref" class="btn" data-landing-cta-end>Kostenlos starten</a>
                    <AppStoreBadge :height="48" />
                </div>
                <small>Mit Apple oder deiner E-Mail · Fragen? <a :href="kontakt">jan.anders@zone3.run</a></small>
            </div>
        </section>

        <footer>
            <div class="wrap">
                <div class="top">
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
                <a class="q" :href="RepDbCredit.url" target="_blank" rel="noopener noreferrer">{{ RepDbCredit.text }}</a>
            </div>
        </footer>
    </div>
</template>

<style scoped>
/* Farben nur aus den Tokens der App: Papier ohne, Nacht mit `html.dark`. */
.lc {
    --out: cubic-bezier(0.23, 1, 0.32, 1);
    /* Fotoflächen und Coach: fest dunkel, in Papier wie in Nacht. */
    --night: 11 11 18;
    background: rgb(var(--z-bg));
    color: rgb(var(--z-ink));
    overflow-x: clip;
    /* Kein Zoom auf der Startseite (Jan, 01.01.2027, Aufnahme am iPhone:
       Doppeltipp und Finger zoomten in die Überschrift und wieder heraus).
       Nur Wischen, kein Pinch, kein Doppeltipp-Zoom. */
    touch-action: pan-x pan-y;
    min-height: 100vh;
}
.wrap { max-width: 1180px; margin: 0 auto; padding: 0 20px; }
.dot { color: rgb(var(--z-brand)); }
.hero .dot, .coach .dot, .los .dot { color: rgb(10 132 255); }
.nw { white-space: nowrap; }
.num { font-variant-numeric: tabular-nums; font-feature-settings: "tnum"; }
section { padding: 72px 0; }

.btn {
    display: inline-flex; align-items: center; justify-content: center; height: 56px; padding: 0 30px;
    border-radius: 999px; font-size: 17px; font-weight: 900; white-space: nowrap;
    background: rgb(var(--z-accent)); color: rgb(var(--z-on-accent));
    box-shadow: 0 10px 30px rgb(var(--z-accent) / .35);
    transition: transform .2s var(--out);
}
.btn:active { transform: scale(.97); }
.eyebrow {
    display: inline-block; font-size: 12px; font-weight: 900; letter-spacing: .08em; text-transform: uppercase;
    padding: 5px 10px; border-radius: 8px; transform: rotate(-2deg);
    background: rgb(var(--c, var(--z-accent))); color: rgb(var(--z-on-accent));
}
h2 { font-size: 38px; line-height: 1; font-weight: 900; letter-spacing: -.045em; margin: 14px 0 12px; }
h2 .leise { color: rgb(var(--z-ink-3)); }
p.t { font-size: 17px; line-height: 1.5; color: rgb(var(--z-ink-2)); max-width: 34em; }

/* Kopf */
.nav { position: sticky; top: 0; z-index: 5; background: rgb(var(--z-bg) / .9); backdrop-filter: blur(14px); padding-top: env(safe-area-inset-top); }
.nav .wrap { display: flex; align-items: center; justify-content: space-between; height: 64px; }
.nav .marke { display: flex; align-items: center; gap: 8px; color: rgb(var(--z-ink)); }
.nav .login { font-weight: 800; font-size: 15px; color: rgb(var(--z-ink)); padding: 10px 16px; border-radius: 999px; background: rgb(var(--z-surface)); }

/* Aufmacher */
.hero { position: relative; color: white; background: rgb(var(--night)); padding: 0; min-height: 640px; display: flex; align-items: flex-end; overflow: hidden; }
.hero .foto { position: absolute; inset: 0; opacity: .62; }
.hero .foto img { width: 100%; height: 100%; max-width: none; object-fit: cover; object-position: center 30%; }
.hero::after { content: ""; position: absolute; inset: 0; background: linear-gradient(180deg, rgb(var(--night) / .1) 0%, rgb(var(--night) / .15) 35%, rgb(var(--night) / .92) 100%); }
.hero .wrap { position: relative; z-index: 1; width: 100%; padding-top: 96px; padding-bottom: 40px; display: grid; gap: 28px; }
.hero .links { min-width: 0; }
.ziel-sticker {
    display: inline-flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 900; padding: 8px 14px;
    border-radius: 12px; transform: rotate(-3deg); background: rgb(var(--sc, var(--z-easy))); color: rgb(var(--night));
    min-height: 38px; max-width: 100%; transition: background-color .4s var(--out);
}
.ziel-sticker i { font-style: normal; opacity: .55; font-weight: 800; }
.ziel-sticker .w { display: inline-block; animation: lc-einw .45s var(--out); }
@keyframes lc-einw { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
.hero h1 { font-size: 60px; line-height: .92; font-weight: 900; letter-spacing: -.055em; margin: 18px 0 16px; }
.hero h1 .o { color: transparent; -webkit-text-stroke: 2px white; }
.hero .lead { font-size: 18px; line-height: 1.45; color: rgb(255 255 255 / .86); max-width: 28em; }
.hero .act { display: flex; flex-direction: column; gap: 14px; margin-top: 26px; }
.hero .act .btn { width: 100%; }
.hero .sub { display: flex; align-items: center; gap: 12px; font-size: 13px; color: rgb(255 255 255 / .7); }
.hero .screen { display: none; }

/* Frage */
.frage { padding-bottom: 72px; }

/* Drei Schritte */
.so { padding-top: 0; }
.schritte { display: grid; gap: 14px; margin-top: 26px; }
.schritt { background: rgb(var(--z-surface)); border-radius: 26px; padding: 22px; position: relative; overflow: hidden; min-width: 0; }
.schritt .n { position: absolute; right: 14px; top: 4px; font-size: 84px; font-weight: 900; letter-spacing: -.06em; color: rgb(var(--z-surface-2)); line-height: 1; }
.schritt h3 { position: relative; font-size: 22px; font-weight: 900; letter-spacing: -.03em; }
.schritt p { position: relative; font-size: 15px; line-height: 1.45; color: rgb(var(--z-ink-2)); margin-top: 6px; max-width: 26em; }
.logos { position: relative; display: flex; flex-wrap: wrap; align-items: center; gap: 14px 18px; margin-top: 16px; }
.logos .nm { font-weight: 900; font-size: 15px; letter-spacing: .12em; }
.logos .nm2 { font-weight: 800; font-size: 15px; }
.logos .ohne { font-size: 13px; font-weight: 700; color: rgb(var(--z-ink-3)); border: 2px dashed rgb(var(--z-border)); border-radius: 999px; padding: 4px 10px; }
.karte { position: relative; margin-top: 16px; border-radius: 22px; overflow: hidden; background: rgb(var(--z-easy)); color: rgb(var(--night)); }
.karte .f { height: 110px; background: rgb(var(--night)) center / cover; }
.karte .fl { position: relative; padding: 14px 16px 16px; clip-path: polygon(0 14px, 100% 0, 100% 100%, 0 100%); margin-top: -14px; background: rgb(var(--z-easy)); }
.karte .art { color: rgb(var(--night)); font-size: 12px; font-weight: 900; text-transform: uppercase; letter-spacing: .06em; opacity: .7; padding-top: 8px; }
.karte h4 { font-size: 22px; font-weight: 900; letter-spacing: -.03em; }
.karte .z { display: flex; gap: 18px; margin-top: 8px; }
.karte .z b { font-size: 26px; font-weight: 900; letter-spacing: -.03em; }
.karte .z small { font-size: 12px; font-weight: 700; margin-left: 2px; }
.karte .stk { position: absolute; right: 12px; top: 12px; background: white; color: rgb(var(--night)); font-size: 12px; font-weight: 900; padding: 5px 9px; border-radius: 8px; transform: rotate(3deg); }

/* Coach: fest dunkel wie der Coach-Chat der App */
.coach { background: rgb(var(--night)); color: white; }
.coach h2 .leise { color: rgb(255 255 255 / .5); }
.coach p.t { color: rgb(255 255 255 / .78); }
.coach .grid { display: grid; gap: 26px; }
.coach .grid > * { min-width: 0; }
.chat { display: flex; flex-direction: column; gap: 8px; background: rgb(28 28 38); border-radius: 26px; padding: 18px; }
.chat .kopf { display: flex; align-items: center; gap: 8px; font-weight: 800; font-size: 14px; color: rgb(255 255 255 / .7); margin-bottom: 4px; }
.chat .kopf i { width: 26px; height: 26px; border-radius: 50%; background: rgb(var(--z-easy)); display: grid; place-items: center; color: rgb(var(--night)); font-style: normal; font-weight: 900; font-size: 13px; }
.chat p { max-width: 84%; padding: 10px 14px; border-radius: 20px; font-size: 15px; line-height: 1.4; }
.chat .ich { align-self: flex-end; background: rgb(var(--z-accent)); color: rgb(var(--night)); border-bottom-right-radius: 6px; }
.chat .er { background: rgb(44 44 56); border-bottom-left-radius: 6px; }
.chat .sys { align-self: center; max-width: none; font-size: 12px; font-weight: 700; color: rgb(255 255 255 / .5); padding: 2px; }
.chat .vor { align-self: flex-start; max-width: 90%; background: rgb(var(--z-easy)); color: rgb(var(--night)); border-radius: 18px; padding: 12px 14px; }
.chat .vor small { display: block; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: .06em; opacity: .7; }
.chat .vor s { opacity: .55; font-weight: 700; }
.chat .vor b { font-size: 18px; font-weight: 900; display: block; }
.satz { font-size: 22px; font-weight: 900; letter-spacing: -.03em; margin-top: 18px; }
.satz i { font-style: normal; color: rgb(var(--z-accent)); }

/* Mehr */
details { background: rgb(var(--z-surface)); border-radius: 20px; margin-top: 10px; }
summary { list-style: none; cursor: pointer; display: flex; align-items: center; gap: 12px; padding: 18px; font-size: 17px; font-weight: 800; }
summary::-webkit-details-marker { display: none; }
summary .pt { width: 12px; height: 12px; border-radius: 4px; background: rgb(var(--c)); flex: none; }
summary::after { content: "+"; margin-left: auto; font-size: 24px; font-weight: 500; color: rgb(var(--z-ink-3)); transition: transform .25s var(--out); }
details[open] summary::after { transform: rotate(45deg); }
details .in { padding: 0 18px 18px 42px; font-size: 15px; line-height: 1.5; color: rgb(var(--z-ink-2)); }
details .in ul { list-style: none; display: grid; gap: 6px; margin-top: 6px; }
details .in li b { color: rgb(var(--z-ink)); }

/* Wer */
.wer { padding-top: 0; }
.wer .grid { display: grid; gap: 18px; margin-top: 20px; }
.jan { display: flex; gap: 16px; align-items: flex-start; background: rgb(var(--z-surface)); border-radius: 26px; padding: 20px; min-width: 0; }
.jan .b { width: 84px; height: 104px; flex: none; border-radius: 18px; background: rgb(var(--night)) center / cover; transform: rotate(-3deg); }
.jan q { display: block; font-size: 19px; font-weight: 800; letter-spacing: -.02em; line-height: 1.25; quotes: "„" "“"; }
.jan p { font-size: 14px; color: rgb(var(--z-ink-3)); margin-top: 8px; line-height: 1.45; }
.fakten { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.fakt { background: rgb(var(--z-surface)); border-radius: 20px; padding: 14px; min-width: 0; }
.fakt small { display: block; font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: rgb(var(--z-ink-3)); }
.fakt b { display: block; font-size: 16px; font-weight: 800; margin-top: 4px; line-height: 1.3; hyphens: auto; }

/* Los */
.los { position: relative; color: white; background: rgb(var(--night)); text-align: center; padding: 96px 0 80px; }
.los .foto { position: absolute; inset: 0; background: center / cover; opacity: .45; }
.los .wrap { position: relative; }
.los h2 { font-size: 96px; margin: 0; }
.los p { font-size: 18px; color: rgb(255 255 255 / .85); margin: 10px auto 26px; max-width: 22em; }
.los .act { display: flex; flex-direction: column; align-items: center; gap: 16px; }
.los small { display: inline-block; margin-top: 18px; font-size: 13px; color: rgb(255 255 255 / .85); background: rgb(var(--night) / .6); border-radius: 999px; padding: 6px 14px; text-shadow: 0 1px 2px rgb(0 0 0 / .6); }
.los small a { color: inherit; text-decoration: underline; text-underline-offset: 2px; }

/* Fuß */
footer { padding: 34px 0 calc(40px + env(safe-area-inset-bottom)); font-size: 14px; color: rgb(var(--z-ink-3)); }
footer .top { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
footer .links { display: flex; flex-wrap: wrap; gap: 10px 18px; }
footer .links a { color: rgb(var(--z-ink-2)); font-weight: 600; }
footer .q { display: block; margin-top: 16px; font-size: 12px; }
@media (hover: hover) and (pointer: fine) { footer a:hover { color: rgb(var(--z-ink)); } }

/* Erscheinen beim Scrollen (vReveal) */
.lp-reveal.lp-up { opacity: 0; transform: translateY(40px); transition: opacity .8s var(--out), transform .9s var(--out); }
.lp-reveal.lp-up.is-in { opacity: 1; transform: none; }

/* Desktop */
@media (min-width: 900px) {
    .wrap { padding: 0 40px; }
    section { padding: 110px 0; }
    h2 { font-size: 64px; }
    p.t { font-size: 19px; }
    .hero { min-height: 760px; align-items: center; }
    .hero .wrap { grid-template-columns: 1.2fr .8fr; align-items: center; padding-top: 60px; }
    .hero h1 { font-size: 108px; }
    .hero .act { flex-direction: row; align-items: center; gap: 22px; }
    .hero .act .btn { width: auto; }
    .hero .screen { display: block; justify-self: end; width: 300px; border-radius: 40px; overflow: visible; transform: rotate(4deg); position: relative; }
    .hero .screen img { display: block; width: 100%; border-radius: 40px; box-shadow: 0 40px 90px rgb(0 0 0 / .55); }
    .hero .screen span { position: absolute; z-index: 1; left: -18px; top: 40px; background: rgb(var(--z-long)); color: rgb(var(--night)); font-weight: 900; font-size: 14px; padding: 7px 12px; border-radius: 10px; transform: rotate(-8deg); }
    .frage .kopf { display: flex; align-items: flex-end; justify-content: space-between; gap: 40px; }
    .frage { padding-bottom: 110px; }
    .so, .wer { padding-top: 0; }
    .schritte { grid-template-columns: repeat(3, 1fr); gap: 18px; }
    .coach .grid { grid-template-columns: 1fr 1fr; align-items: center; gap: 60px; }
    .mehr .wrap { display: grid; grid-template-columns: .8fr 1.2fr; gap: 60px; align-items: start; }
    .wer .grid { grid-template-columns: 1.1fr .9fr; }
    .los h2 { font-size: 160px; }
}
@media (max-width: 340px) {
    .hero h1 { font-size: 50px; }
    h2 { font-size: 32px; }
    .los h2 { font-size: 80px; }
}
@media (prefers-reduced-motion: reduce) {
    .btn, .ziel-sticker, summary::after { transition: none; }
    .ziel-sticker .w { animation: none; }
    .lp-reveal.lp-up { opacity: 1; transform: none; transition: none; }
}
</style>
