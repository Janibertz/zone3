<script setup>
/**
 * Der Rückblick als Vollbild-Story im Stil von Spotify Wrapped (seit
 * 18.12.2026, Prototyp „Zone3 Rückblick 2026“, von Jan abgenommen): Folien
 * zum Durchtippen über schillernden Höhenlinien, für alle Sportarten.
 * Die Zahlen rechnet `WrappedService`, die Seite zeichnet nur. Den Satz des
 * Coaches holt sie per POST, sonst ruft der Seitenaufbau kein Modell.
 *
 * Rechts tippen = weiter, links = zurück, halten = Pause, Pfeiltasten auch.
 */
import { Head, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import axios from 'axios';
import ContourField from '@/Components/Wrapped/ContourField.vue';
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { drawWrappedStory } from '@/Composables/useWrappedStory';
import { shareStory } from '@/Composables/useStoryImage';
import '@/Components/Wrapped/wrapped.css';

const props = defineProps({
    initialStats:     { type: Object, default: null },
    availablePeriods: { type: Object, default: () => ({ years: [], months: [] }) },
    coach:            { type: Object, default: null },
});

const s = computed(() => props.initialStats ?? {});
const isYear = computed(() => s.value.period !== 'month');
const label = computed(() => s.value.period_label ?? '');
const name = computed(() => s.value.name || 'Du');
const coachName = computed(() => props.coach?.name ?? 'Dein Coach');
const nf = (n) => Number(n ?? 0).toLocaleString('de-DE');
const photo = (key) => `/images/moments/${key}.jpg`;

// ── Coach-Satz: einmal anstoßen, dann nachfragen ──

const review = ref(null);
const reviewState = ref('loading'); // loading | ready | none
let reviewTimer = null;
let reviewTries = 0;

async function loadReview() {
    try {
        const { data } = await axios.post(route('wrapped.review'), {
            period: s.value.period, year: s.value.year, month: s.value.month,
        });
        if (data.review?.quote) {
            review.value = data.review;
            reviewState.value = 'ready';
            return;
        }
        if (data.pending && ++reviewTries < 30) {
            reviewTimer = setTimeout(loadReview, 3000);
            return;
        }
    } catch {
        // Ohne Satz geht der Rückblick ohne diese Folie weiter.
    }
    reviewState.value = 'none';
}

// ── Folien ──

const TYPES = [
    ['morning', 'Morgenmensch'], ['long', 'Langstrecke'], ['allround', 'Allrounder'],
    ['tempo', 'Tempojäger'], ['steady', 'Uhrwerk'], ['weekend', 'Wochenendheld'],
];

const slides = computed(() => {
    const d = s.value;
    if (!d.has_data) return [{ key: 'intro', scene: 'globe', dur: 0 }];
    const out = [{ key: 'intro', scene: 'globe', dur: 0 }];
    if (d.first) out.push({ key: 'first', scene: 'ripple', dur: 6500 });
    if (d.quiz) out.push({ key: 'quiz', scene: 'three', dur: 0 });
    out.push({ key: 'totals', scene: 'fill', dur: 7000 });
    if (d.mix?.rows?.length) out.push({ key: 'mix', scene: 'islands', dur: 7500 });
    if (d.type) out.push({ key: 'type', scene: 'top', dur: 8000 });
    if (d.top?.length) out.push({ key: 'top', scene: 'low', dur: 0 });
    if (d.moment) out.push({ key: 'moment', scene: 'soft', dur: 7000 });
    if (d.book) out.push({ key: 'book', scene: 'book', dur: 7500 });
    if (d.form) out.push({ key: 'form', scene: 'rise', dur: 7500 });
    if (reviewState.value !== 'none') out.push({ key: 'coach', scene: 'ring', dur: 8000 });
    out.push({ key: 'share', scene: 'globe', dur: 0 });
    return out;
});

const idx = ref(0);
const current = computed(() => slides.value[idx.value] ?? slides.value[0]);
const progress = ref(0);
const pulse = ref(0);
const sectionEls = ref([]);

let start = 0;
let paused = false;
let pausedAt = 0;
let extraDur = 0; // Schätzfrage: nach der Antwort 4,5 s
let raf = 0;

function durOf(slide) {
    if (slide.key === 'quiz') return extraDur;
    // Der Coach wartet, bis sein Satz da ist.
    if (slide.key === 'coach' && reviewState.value !== 'ready') return 0;
    return slide.dur;
}

function show(i) {
    idx.value = Math.max(0, Math.min(slides.value.length - 1, i));
    pulse.value++;
    progress.value = 0;
    extraDur = 0;
    quiz.choice = null;
    paused = false;
    start = performance.now();
    nextTick(() => {
        const el = sectionEls.value[idx.value];
        el?.querySelectorAll('[data-to]').forEach((n) => {
            n.textContent = '0';
            setTimeout(() => countUp(n), 400);
        });
        const cards = el?.querySelector('.cards');
        if (cards) { cards.scrollLeft = 0; cardIdx.value = 0; }
    });
}

function tick(now) {
    const slide = current.value;
    const dur = durOf(slide);
    if (dur && !paused) {
        const p = (now - start) / dur;
        progress.value = Math.min(1, p);
        if (p >= 1 && idx.value < slides.value.length - 1) show(idx.value + 1);
    } else if (!dur) {
        // Wartet die Folie, beginnt ihre Zeit, sobald sie läuft.
        if (!paused) start = now;
    }
    raf = requestAnimationFrame(tick);
}

function countUp(el) {
    const to = Number(el.dataset.to);
    const st = performance.now();
    const d = 1600;
    const step = (n) => {
        const p = Math.min(1, (n - st) / d);
        const e = 1 - Math.pow(1 - p, 4);
        el.textContent = Math.round(to * e).toLocaleString('de-DE');
        if (p < 1) requestAnimationFrame(step);
    };
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) el.textContent = to.toLocaleString('de-DE');
    else requestAnimationFrame(step);
}

function fillOf(k) {
    if (k < idx.value) return '100%';
    if (k > idx.value) return '0%';
    return `${progress.value * 100}%`;
}

// ── Tippen, halten, Tasten ──

let hold = null;
let held = false;

function onDown(e) {
    if (e.target.closest('.stop, .x, button')) return;
    held = false;
    hold = setTimeout(() => { held = true; paused = true; pausedAt = performance.now(); }, 220);
}

function onUp(e) {
    clearTimeout(hold);
    if (held) {
        start += performance.now() - pausedAt;
        paused = false;
        held = false;
        return;
    }
    const zone = e.target.closest('.tap');
    if (zone && !e.target.closest('.stop')) show(idx.value + Number(zone.dataset.go));
}

function onKey(e) {
    if (e.key === 'ArrowRight') show(idx.value + 1);
    if (e.key === 'ArrowLeft') show(idx.value - 1);
    if (e.key === 'Escape') close();
}

function onVisibility() {
    if (document.hidden) { paused = true; pausedAt = performance.now(); }
    else if (paused && !held) { start += performance.now() - pausedAt; paused = false; }
}

function close() {
    if (window.history.length > 1) window.history.back();
    else router.visit(route('dashboard'));
}

// ── Zeitraum ──

const monthPicker = ref(!isYear.value);

function pickYear(y) {
    router.get(route('wrapped.index'), { jahr: y });
}

function pickMonth(m) {
    router.get(route('wrapped.index'), { jahr: m.year, monat: m.month });
}

const months = computed(() => props.availablePeriods.months ?? []);
const years = computed(() => props.availablePeriods.years ?? []);

// ── Texte je Folie ──

const words = (text) => String(text ?? '').trim().split(/\s+/).filter(Boolean);
const wd = (i) => `${(0.25 + i * 0.07).toFixed(2)}s`;

const introLine = computed(() => {
    const rows = s.value.mix?.rows ?? [];
    if (!rows.length) return 'Alles, was du bewegt hast.';
    return `${rows.map((r) => r.label).join(', ')}. Alles, was du bewegt hast.`;
});

const quiz = reactive({ choice: null });
const quizDone = computed(() => quiz.choice !== null);
const quizRight = computed(() => quiz.choice === s.value.quiz?.answer);

function answer(i) {
    if (quizDone.value) return;
    quiz.choice = i;
    pulse.value++;
    extraDur = 4500;
    start = performance.now();
}

const quizReveal = computed(() => {
    const q = s.value.quiz;
    if (!q) return '';
    return quizRight.value
        ? `Genau richtig. ${q.fact}`
        : `Knapp daneben: es waren ${nf(q.hours)} Stunden. ${q.fact}`;
});

const typeIcon = (i) => {
    const e = [0, 1, 2].map((k) => {
        const rx = 6 + k * 6;
        const ry = rx * (0.55 + i * 0.08);
        return `<ellipse cx="20" cy="20" rx="${rx}" ry="${ry}" transform="rotate(${i * 30} 20 20)"/>`;
    }).join('');
    return `<svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="2.4">${e}</svg>`;
};

const coverLines = Array.from({ length: 9 }, (_, k) => ({
    rx: 20 + k * 18,
    ry: 14 + k * 13,
    color: ['#0A84FF', '#BF5AF2', '#FF375F', '#30D158'][k % 4],
}));

// Die Kurve der Form: x über den Zeitraum, schneller = höher.
const formChart = computed(() => {
    const pts = s.value.form?.points ?? [];
    if (pts.length < 2) return null;
    const secs = pts.map((p) => p.sec);
    const min = Math.min(...secs);
    const max = Math.max(...secs);
    const span = Math.max(1, max - min);
    const P = pts.map((p) => [6 + p.x * 324, 22 + ((p.sec - min) / span) * 98]);
    let d = `M${P[0][0].toFixed(1)} ${P[0][1].toFixed(1)}`;
    for (let i = 0; i < P.length - 1; i++) {
        const p0 = P[i - 1] ?? P[i];
        const p1 = P[i];
        const p2 = P[i + 1];
        const p3 = P[i + 2] ?? p2;
        const c1 = [p1[0] + (p2[0] - p0[0]) / 6, p1[1] + (p2[1] - p0[1]) / 6];
        const c2 = [p2[0] - (p3[0] - p1[0]) / 6, p2[1] - (p3[1] - p1[1]) / 6];
        d += ` C${c1[0].toFixed(1)} ${c1[1].toFixed(1)} ${c2[0].toFixed(1)} ${c2[1].toFixed(1)} ${p2[0].toFixed(1)} ${p2[1].toFixed(1)}`;
    }
    return { d, end: P[P.length - 1] };
});

// ── Top-Karten ──

const cardIdx = ref(0);

function onCardsScroll(e) {
    const el = e.target;
    const first = el.firstElementChild;
    if (!first) return;
    cardIdx.value = Math.round(el.scrollLeft / (first.offsetWidth + 14));
}

function tilt(e) {
    const c = e.currentTarget;
    const r = c.getBoundingClientRect();
    const x = (e.clientX - r.left) / r.width;
    const y = (e.clientY - r.top) / r.height;
    c.style.transform = `rotateY(${(x - 0.5) * 14}deg) rotateX(${(0.5 - y) * 14}deg)`;
    c.style.setProperty('--mx', `${x * 100}%`);
    c.style.setProperty('--my', `${y * 100}%`);
}

function untilt(e) {
    e.currentTarget.style.transform = '';
}

// ── Teilen ──

const shareCells = computed(() => {
    const sh = s.value.share ?? {};
    return [
        { value: nf(sh.km), label: 'Kilometer' },
        { value: nf(sh.hours), label: 'Stunden' },
        { value: sh.type ?? '', label: 'Trainingstyp' },
        { value: sh.last?.value ?? '', label: sh.last?.label ?? '' },
    ];
});

const sharing = ref(false);

async function share() {
    if (sharing.value) return;
    sharing.value = true;
    try {
        const blob = await drawWrappedStory({
            name: name.value,
            label: label.value,
            big: isYear.value ? String(s.value.year) : label.value,
            cells: shareCells.value,
        });
        await shareStory(blob, `zone3-rueckblick-${s.value.year}${s.value.month ? '-' + s.value.month : ''}.png`);
    } finally {
        sharing.value = false;
    }
}

onMounted(() => {
    show(0);
    raf = requestAnimationFrame(tick);
    window.addEventListener('keydown', onKey);
    document.addEventListener('visibilitychange', onVisibility);
    if (s.value.has_data) loadReview();
    else reviewState.value = 'none';
});

onBeforeUnmount(() => {
    cancelAnimationFrame(raf);
    clearTimeout(reviewTimer);
    clearTimeout(hold);
    window.removeEventListener('keydown', onKey);
    document.removeEventListener('visibilitychange', onVisibility);
});
</script>

<template>
    <Head :title="`Rückblick ${label}`" />

    <div class="wr wr-stage" lang="de">
        <div class="wr-phone" @pointerdown="onDown" @pointerup="onUp" @pointercancel="onUp">
            <ContourField class="wr-canvas" :scene="current.scene" :pulse="pulse" :burst="quizDone && current.key === 'quiz' ? 1.4 : 0.6"
                :dim="current.key === 'moment' ? 0.35 : 1" />
            <div class="wr-grain" />

            <div class="top">
                <div class="bars"><i v-for="(sl, k) in slides" :key="sl.key"><b :style="{ width: fillOf(k) }" /></i></div>
                <div class="hdr">
                    <Wordmark class="text-white" />
                    <button type="button" class="x" aria-label="Schließen" @click="close">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>
            </div>

            <div class="tap l" data-go="-1" />
            <div class="tap rt" data-go="1" />

            <section v-for="(sl, k) in slides" :key="sl.key" :ref="(el) => (sectionEls[k] = el)" class="s"
                :class="{ on: k === idx, done: sl.key === 'quiz' && quizDone }" :aria-hidden="k !== idx">

                <!-- Start -->
                <template v-if="sl.key === 'intro'">
                    <p class="eye r" style="--d:.2s">{{ name }}, dein {{ isYear ? 'Jahr' : 'Monat' }} ist da.</p>
                    <h1 class="big iri r" :style="{ '--d': '.35s', fontSize: isYear ? '128px' : '64px' }">{{ isYear ? s.year : label.split(' ')[0] }}</h1>
                    <h2 v-if="s.has_data" style="margin-top:14px">
                        <template v-for="(w, i) in words(introLine)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template>
                    </h2>
                    <template v-else>
                        <h2 style="margin-top:14px">
                            <template v-for="(w, i) in words(`Für ${label} gibt es noch kein Training.`)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template>
                        </h2>
                        <p class="r" style="--d:1s">Sobald du trainierst, füllt sich dein Rückblick.</p>
                    </template>
                    <div class="stop r" style="--d:1.4s">
                        <div class="chips">
                            <button v-for="y in years" :key="y" type="button" class="chip" :class="{ on: isYear && !monthPicker && y === s.year }"
                                @click="monthPicker = false; pickYear(y)">Jahr {{ y }}</button>
                            <button type="button" class="chip" :class="{ on: monthPicker || !isYear }" @click="monthPicker = !monthPicker">
                                Einzelner Monat
                            </button>
                        </div>
                        <div v-if="monthPicker && months.length" class="chips">
                            <button v-for="m in months" :key="m.value" type="button" class="chip"
                                :class="{ on: !isYear && m.year === s.year && m.month === s.month }" @click="pickMonth(m)">{{ m.label }}</button>
                        </div>
                        <button v-if="s.has_data" type="button" class="btn" @click="show(idx + 1)">Los geht’s</button>
                    </div>
                </template>

                <!-- Erste Einheit -->
                <template v-else-if="sl.key === 'first'">
                    <p class="eye r" style="--d:.1s">Alles begann am</p>
                    <h1><template v-for="(w, i) in words(s.first.when)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h1>
                    <p class="r" style="--d:1.1s">{{ s.first.text }}</p>
                    <div class="tile r" style="--d:1.5s">
                        <img :src="photo(s.first.photo)" alt="">
                        <div><b>{{ s.first.title }}</b><span>{{ s.first.line }}</span></div>
                        <div class="eq"><i /><i /><i /></div>
                    </div>
                </template>

                <!-- Schätzfrage -->
                <template v-else-if="sl.key === 'quiz'">
                    <p class="eye r" style="--d:.1s">Kurze Frage, bevor es losgeht</p>
                    <h1><template v-for="(w, i) in words(`Wie viele Stunden hast du ${isYear ? s.year : 'im ' + label.split(' ')[0]} trainiert?`)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h1>
                    <div class="opts stop r" style="--d:1s">
                        <button v-for="(o, i) in s.quiz.options" :key="i" type="button" class="opt"
                            :class="{ ok: quizDone && i === s.quiz.answer, no: quizDone && i === quiz.choice && i !== s.quiz.answer }"
                            @click.stop="answer(i)">{{ nf(o) }} Std.</button>
                    </div>
                    <div class="reveal"><p>{{ quizReveal }}</p></div>
                </template>

                <!-- Summe -->
                <template v-else-if="sl.key === 'totals'">
                    <p class="eye r" style="--d:.1s">Zusammen ergibt das</p>
                    <div class="big r" style="--d:.25s"><span :data-to="s.totals.km">0</span><small>km</small></div>
                    <p class="r" style="--d:.9s">{{ s.totals.compare }}</p>
                    <div class="grid r" style="--d:1.3s;margin-top:26px">
                        <div><b :data-to="s.totals.hours">0</b><span class="k2">Stunden</span></div>
                        <div><b :data-to="s.totals.sessions">0</b><span class="k1">Einheiten</span></div>
                        <div><b :data-to="s.totals.active_days">0</b><span class="k3">aktive Tage</span></div>
                        <div><b :data-to="s.totals.elevation">0</b><span class="k4">Höhenmeter</span></div>
                    </div>
                </template>

                <!-- Mix -->
                <template v-else-if="sl.key === 'mix'">
                    <p class="eye r" style="--d:.1s">Dein Mix</p>
                    <h1><template v-for="(w, i) in words(s.mix.headline)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h1>
                    <div class="rows">
                        <div v-for="(r, i) in s.mix.rows.slice(0, 5)" :key="r.key" class="row r" :style="{ '--d': `${(0.9 + i * 0.2).toFixed(1)}s` }">
                            <div class="lab">{{ r.label }} <span>{{ r.line }}</span></div>
                            <div class="bar"><b :style="{ '--w': r.width + '%', background: r.color }" /></div>
                        </div>
                    </div>
                    <p v-if="s.mix.note" class="r" :style="{ '--d': `${(0.9 + Math.min(5, s.mix.rows.length) * 0.2 + 0.2).toFixed(1)}s` }">{{ s.mix.note }}</p>
                </template>

                <!-- Trainingstyp -->
                <template v-else-if="sl.key === 'type'">
                    <div class="types">
                        <div v-for="([key, tl], i) in TYPES" :key="key" class="ty" :class="{ me: key === s.type.key }"
                            :style="{ '--d': `${(0.1 + i * 0.12).toFixed(2)}s` }">
                            <span v-html="typeIcon(i)" style="display:contents" />{{ tl }}
                        </div>
                    </div>
                    <p class="eye r" style="--d:2.6s">Dein Trainingstyp {{ label }}</p>
                    <h1 class="r iri" style="--d:2.75s;font-size:44px">{{ s.type.label }}</h1>
                    <p class="r" style="--d:3.1s">{{ s.type.reason }}</p>
                </template>

                <!-- Top 5 -->
                <template v-else-if="sl.key === 'top'">
                    <p class="eye r" style="--d:.1s">Deine Top {{ s.top.length }}</p>
                    <h2><template v-for="(w, i) in words(`Die Momente, die ${isYear ? 'dein Jahr' : 'deinen Monat'} ausgemacht haben.`)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h2>
                    <div class="cards stop r" style="--d:.9s" @scroll.passive="onCardsScroll">
                        <div v-for="(c, i) in s.top" :key="i" class="card" @pointermove="tilt" @pointerleave="untilt">
                            <img :src="photo(c.photo)" alt="">
                            <div class="no"><span>#{{ i + 1 }}</span><span>{{ c.title }}</span></div>
                            <div>
                                <div class="val">{{ c.value }}<small v-if="c.unit"> {{ c.unit }}</small></div>
                                <div class="what">{{ c.what }}</div>
                                <div class="when">{{ c.when }}</div>
                            </div>
                            <div class="shine" />
                        </div>
                    </div>
                    <div class="dots r" style="--d:1s"><i v-for="(c, i) in s.top" :key="i" :class="{ on: i === cardIdx }" /></div>
                </template>

                <!-- Lieblingsmoment -->
                <template v-else-if="sl.key === 'moment'">
                    <div class="photo"><img :src="photo(s.moment.photo)" alt=""></div>
                    <p class="eye r" style="--d:.4s">Dein Lieblingsmoment</p>
                    <h1><template v-for="(w, i) in words(s.moment.headline)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h1>
                    <p class="r" style="--d:1.3s">{{ s.moment.text }}</p>
                </template>

                <!-- Buch -->
                <template v-else-if="sl.key === 'book'">
                    <div class="book r" style="--d:0s">
                        <div class="cover">
                            <svg viewBox="0 0 190 262" preserveAspectRatio="none">
                                <ellipse v-for="(l, i) in coverLines" :key="i" cx="150" cy="210" :rx="l.rx" :ry="l.ry" :stroke="l.color" stroke-opacity=".55" fill="none" stroke-width="1.2" />
                            </svg>
                            <span>{{ s.book.cover }}</span><b>{{ s.book.title }}</b><span>{{ s.book.subtitle }}</span>
                        </div>
                    </div>
                    <p class="eye r" style="--d:1.2s">{{ isYear ? 'Dein Jahr' : 'Dein Monat' }} als Buch</p>
                    <div class="ch">
                        <div v-for="(c, i) in s.book.chapters" :key="i" class="r" :style="{ '--d': `${(1.4 + i * 0.2).toFixed(1)}s` }"><i>{{ c.range }}</i>{{ c.title }}</div>
                    </div>
                </template>

                <!-- Form -->
                <template v-else-if="sl.key === 'form'">
                    <p class="eye r" style="--d:.1s">Deine Form</p>
                    <h2><template v-for="(w, i) in words(s.form.headline)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></h2>
                    <svg v-if="formChart" class="chart" viewBox="0 0 338 150" width="100%">
                        <defs><linearGradient id="wr-gl"><stop offset="0" stop-color="#0A84FF" /><stop offset=".5" stop-color="#BF5AF2" /><stop offset="1" stop-color="#30D158" /></linearGradient></defs>
                        <path class="ln" :d="formChart.d" pathLength="600" stroke="url(#wr-gl)" />
                        <circle :cx="formChart.end[0]" :cy="formChart.end[1]" r="7" fill="#30D158" />
                        <text x="6" y="146">{{ s.form.axis[0] }}</text><text x="160" y="146">{{ s.form.axis[1] }}</text><text x="306" y="146">{{ s.form.axis[2] }}</text>
                    </svg>
                    <div class="pair r" style="--d:2.2s"><s>{{ s.form.from }}</s><b>{{ s.form.to }}</b></div>
                    <p class="r" style="--d:2.5s">{{ s.form.text }}</p>
                </template>

                <!-- Coach -->
                <template v-else-if="sl.key === 'coach'">
                    <div class="av r" style="--d:.1s">
                        <CoachAvatar v-if="coach" :coach="coach" />
                        <ZoneIcon v-else />
                    </div>
                    <p class="eye r" style="--d:.4s">{{ coachName }} über {{ isYear ? 'dein Jahr' : 'deinen Monat' }}</p>
                    <template v-if="review">
                        <div class="quote"><template v-for="(w, i) in words(review.quote)" :key="i"><span class="w" :style="{ '--d': wd(i) }">{{ w }}</span>{{ ' ' }}</template></div>
                        <p v-if="review.next" class="r" :style="{ '--d': `${(0.4 + words(review.quote).length * 0.07).toFixed(1)}s` }">{{ review.next }}</p>
                    </template>
                    <div v-else class="r" style="--d:.6s;display:flex;align-items:center;gap:10px;color:rgba(255,255,255,.7)">
                        <ZoneSpinner class="h-5 w-5" /> {{ coachName }} überlegt
                    </div>
                </template>

                <!-- Teilen -->
                <template v-else-if="sl.key === 'share'">
                    <p class="eye r" style="--d:.1s">Das war {{ label }}.</p>
                    <div class="share r" style="--d:.3s">
                        <div>
                            <Wordmark class="wm" />
                            <div class="who">{{ name }} · Rückblick {{ label }}</div>
                            <div class="grid">
                                <div v-for="(c, i) in shareCells" :key="i"><b :class="{ long: String(c.value).length > 8 }">{{ c.value }}</b><span :class="`k${i + 1}`">{{ c.label }}</span></div>
                            </div>
                        </div>
                    </div>
                    <div class="stop r" style="--d:.8s">
                        <button type="button" class="btn" :disabled="sharing" @click="share">
                            <ZoneSpinner v-if="sharing" class="h-4 w-4" />Als Story teilen
                        </button>
                        <button type="button" class="btn ghost" @click="show(0)">Nochmal ansehen</button>
                    </div>
                </template>
            </section>
        </div>
    </div>
</template>
