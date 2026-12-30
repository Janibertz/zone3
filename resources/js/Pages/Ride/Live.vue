<script setup>
/**
 * Zone3 Ride, Live-Ansicht am iPhone (Jan, 24.12.2026, Boards 9 bis 11 im
 * Ride-Mockup): die Fahrt läuft am Laptop, das iPhone desselben Kontos zeigt
 * die Werte und steuert. Trainer und Pulsgurt bleiben am Laptop verbunden;
 * hier wird nichts gemessen und nichts gespeichert.
 */
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { clock } from '@/Composables/useFormat';
import { locate, totalSeconds } from '@/ride/timeline';
import { useRideLive } from '@/ride/useRideLive';
import { useFitFile } from '@/ride/fitFile';

const fitFile = useFitFile();

const props = defineProps({
    live: { type: Object, default: null },
    urls: { type: Object, required: true },
});

const { live, refresh } = useRideLive({ url: props.urls.state, initial: props.live, withPlan: true });

/** Farbe der Fläche je Zone, mit der Schrift, die darauf lesbar ist. */
const ZONE = {
    1: { fill: '#8E8E93', ink: '#0B0B12' },
    2: { fill: '#2BD67B', ink: '#0B0B12' },
    3: { fill: '#0A84FF', ink: '#FFFFFF' },
    4: { fill: '#FFC21A', ink: '#0B0B12' },
    5: { fill: '#FF4D6D', ink: '#0B0B12' },
};
const KIND_WORD = { warmup: 'Einfahren', work: 'Belastung', rest: 'Pause', cooldown: 'Ausfahren' };

const running = computed(() => ['riding', 'paused'].includes(live.value?.phase));
const done = computed(() => live.value?.phase === 'done');
/*
 * Pause und Weiter zeigt das iPhone sofort. Bis der Laptop sie abholt (bis zu
 * einer Sekunde), meldet der Server noch den alten Stand; der würde die Knöpfe
 * zurückdrehen, und „Schwerer“ wäre in dieser Sekunde gesperrt (30.12.2026).
 */
const expected = shallowRef(null); // flach: „pending“ ändert sich im computed, ohne neu auszulösen
const phase = computed(() => {
    const e = expected.value;
    const now = live.value?.phase;
    // Hat der Server sie einmal bestätigt, gilt wieder nur er (eine Pause am Laptop kommt sofort durch).
    if (e && (now === e.phase || !e.pending)) {
        e.pending = false;

        return now;
    }
    if (e && now !== e.phase && Date.now() - e.at < 4000 && ['riding', 'paused'].includes(now)) return e.phase;

    return now;
});
const paused = computed(() => phase.value === 'paused');
const plan = computed(() => live.value?.plan ?? []);
const total = computed(() => totalSeconds(plan.value));
const position = computed(() => locate(plan.value, live.value?.elapsed ?? 0));
const segment = computed(() => plan.value[position.value.index] ?? null);
const next = computed(() => plan.value[position.value.index + 1] ?? null);
const tone = computed(() => ZONE[segment.value?.zone] ?? ZONE[2]);

const nameOf = (s) => s?.label || KIND_WORD[s?.kind] || 'Abschnitt';
const headline = computed(() => {
    const s = segment.value;
    if (!s) return '';

    return s.block && s.blocks > 1 ? `${nameOf(s)} · Block ${s.block} von ${s.blocks}` : nameOf(s);
});

const free = computed(() => !!segment.value?.free || live.value?.steering === false);
const percent = computed(() => (live.value?.ftp ? Math.round((live.value.target / live.value.ftp) * 100) : 0));

const hit = computed(() => {
    const s = segment.value;
    const l = live.value;
    if (!s || !l?.target || !l.ftp) return '';
    const low = Math.min(Math.round(s.low * l.ftp * l.bias), Math.round(l.target * 0.97));
    const high = Math.max(Math.round(s.high * l.ftp * l.bias), Math.round(l.target * 1.03));
    if (l.power < low) return 'zu wenig';

    return l.power > high ? 'drüber' : 'im Ziel';
});

const span = (seconds) => (seconds < 60 ? `${seconds} s` : `${Math.max(1, Math.round(seconds / 60))} min`);

const until = computed(() => {
    const n = next.value;
    if (!n) return { top: 'bis ins Ziel', bottom: 'dann ist es geschafft' };
    const top = { rest: 'bis zur Pause', work: 'bis zum nächsten Block', cooldown: 'bis zum Ausfahren', warmup: 'bis es weitergeht' }[n.kind] ?? 'bis es weitergeht';

    return { top, bottom: `danach ${span(n.seconds)} ${n.kind === 'rest' ? 'locker' : nameOf(n)}` };
});

/** Ein kurzer Zuruf, nur an festen Stellen der Fahrt. */
const sticker = computed(() => {
    if (paused.value) return 'Pause';
    const s = segment.value;
    if (s?.kind === 'work' && s.blocks > 1 && s.block === s.blocks) return 'Letzter Block';
    const half = total.value / 2;
    const at = live.value?.elapsed ?? 0;

    return total.value > 600 && at >= half && at < half + 90 ? 'Halbzeit geschafft' : '';
});

const peak = computed(() => Math.max(...plan.value.map((s) => Math.max(s.from, s.to)), 0.01));
const barHeight = (s) => `${Math.max(14, Math.round((Math.max(s.from, s.to) / peak.value) * 100))}%`;
const progress = computed(() => (total.value > 0 ? Math.min(100, ((live.value?.elapsed ?? 0) / total.value) * 100) : 0));

/* Abschnittswechsel: die letzten fünf Sekunden gehören dem, was kommt. */
const change = computed(() => {
    const n = next.value;
    if (!n || phase.value !== 'riding' || position.value.left > 5 || position.value.left < 1 || (segment.value?.seconds ?? 0) <= 10) return null;
    const share = (n.from + n.to) / 2;
    const now = (segment.value.from + segment.value.to) / 2;

    return {
        count: position.value.left,
        span: span(n.seconds),
        watts: n.free ? null : Math.round(n.from * live.value.ftp * (n.fixed ? 1 : live.value.bias)),
        line: [n.block && n.blocks > 1 ? `Block ${n.block} von ${n.blocks}` : nameOf(n), n.cadence ? `Tritt um die ${n.cadence}` : ''].filter(Boolean).join(' · '),
        sticker: share > now ? 'Drei Töne, dann härter' : 'Drei Töne, dann leichter',
        now: nameOf(segment.value),
    };
});

/* ---------- Steuern ---------- */

const commandError = ref('');
let queue = Promise.resolve();

/** Befehle gehen der Reihe nach raus; ein schneller zweiter Tipp geht nicht verloren. */
function send(action) {
    queue = queue.then(() => post(action));

    return queue;
}

async function post(action) {
    commandError.value = '';
    try {
        await axios.post(props.urls.command, { action });
        if (action === 'pause') expected.value = { phase: 'paused', at: Date.now(), pending: true };
        if (action === 'resume') expected.value = { phase: 'riding', at: Date.now(), pending: true };
    } catch (e) {
        commandError.value = e.response?.data?.message ?? 'Der Laptop hat den Befehl nicht bekommen.';
    }
}

/* ---------- Nach der Fahrt ---------- */

const result = computed(() => live.value?.result ?? null);
const blockPeak = computed(() => Math.max(1, ...(result.value?.blocks ?? []).map((b) => b.watts)));
const BLOCK_WORDS = ['', 'Der Block', 'Die zwei Blöcke', 'Die drei Blöcke', 'Die vier Blöcke', 'Die fünf Blöcke', 'Die sechs Blöcke'];
const blocksTitle = computed(() => BLOCK_WORDS[result.value?.blocks?.length] ?? `Die ${result.value?.blocks?.length} Blöcke`);
const scoreTone = computed(() => {
    const score = result.value?.score ?? 100;

    return score >= 80 ? '#C6F432' : score >= 60 ? '#FFC21A' : '#FF4D6D';
});

async function leave(to) {
    try {
        await axios.post(props.urls.clear);
    } catch {
        // die Auswertung fällt nach einer Viertelstunde von selbst weg
    }
    router.visit(to);
}

function back() {
    router.visit(props.urls.back);
}

/* ---------- Bildschirm bleibt an ---------- */

let wakeLock = null;
async function keepAwake() {
    try {
        wakeLock = await navigator.wakeLock?.request('screen');
    } catch {
        wakeLock = null;
    }
}
const onVisible = () => document.visibilityState === 'visible' && keepAwake();

onMounted(() => {
    keepAwake();
    document.addEventListener('visibilitychange', onVisible);
    refresh();
});
onBeforeUnmount(() => {
    wakeLock?.release?.().catch(() => {});
    document.removeEventListener('visibilitychange', onVisible);
});
</script>

<template>
    <Head title="Live · Zone3 Ride" />

    <div class="relative min-h-[100dvh] overflow-hidden bg-[#0B0B12] text-white" data-ride-live :data-phase="phase ?? 'none'">
        <!-- ====================== Abschnittswechsel ====================== -->
        <div v-if="running && change" class="relative mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col overflow-hidden bg-[#FF7A1A] px-5 pb-safe text-[#0B0B12]" data-ride-live-change>
            <div class="pointer-events-none absolute -right-[90px] top-[120px] h-[360px] w-[360px] rounded-full bg-[#0B0B12] opacity-[0.08]" aria-hidden="true"></div>
            <div class="pt-safe">
                <p class="pt-[18px] text-[12px] font-extrabold uppercase tracking-[0.06em]">Gleich geht es los</p>
            </div>
            <p class="relative mt-[10px] text-[300px] font-black leading-[0.9] tracking-[-0.08em] tabular-nums">{{ change.count }}</p>
            <p class="relative text-[40px] font-black leading-[1.02] tracking-[-0.03em]">
                {{ change.span }}<template v-if="change.watts"><br>bei {{ change.watts }} W</template><template v-else><br>frei gefahren</template>
            </p>
            <p class="mt-[10px] text-[16px] font-bold">{{ change.line }}</p>
            <p class="mt-[22px] self-start -rotate-[5deg] rounded-[8px] bg-[#0B0B12] px-3 py-2 text-[14px] font-black text-white motion-reduce:rotate-0">{{ change.sticker }}</p>
            <div class="mb-[34px] mt-auto flex items-center justify-between rounded-[22px] bg-[#0B0B12] px-4 py-[14px] text-white">
                <div>
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Jetzt noch</p>
                    <p class="text-[24px] font-black tabular-nums">{{ change.now }} · {{ live.power }} W</p>
                </div>
                <div v-if="live.heart_rate" class="text-right">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Puls</p>
                    <p class="text-[24px] font-black tabular-nums text-[#FF4D6D]">{{ live.heart_rate }}</p>
                </div>
            </div>
        </div>

        <!-- ====================== Live ====================== -->
        <div v-else-if="running" class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col pb-safe" data-ride-live-stage>
            <div class="relative px-5 pb-[54px] [clip-path:polygon(0_0,100%_0,100%_86%,0_100%)]" :style="{ background: paused ? '#3A3A45' : tone.fill, color: paused ? '#FFFFFF' : tone.ink }">
                <div class="pt-safe">
                    <div class="flex items-center justify-between gap-3 pt-[14px]">
                        <button type="button" class="-ml-2 flex h-11 shrink-0 items-center px-2 text-[15px] font-extrabold active:opacity-60" aria-label="Zurück" @click="back">‹</button>
                        <p class="min-w-0 flex-1 truncate text-[12px] font-extrabold uppercase tracking-[0.06em]" data-ride-live-headline>{{ headline }}</p>
                        <p class="flex shrink-0 items-center gap-[6px] rounded-full bg-[#0B0B12] px-[10px] py-[6px] text-[12px] font-extrabold text-white">
                            <span class="h-2 w-2 rounded-full bg-[#2BD67B]"></span>Laptop verbunden
                        </p>
                    </div>
                </div>
                <p class="mt-[14px] text-[136px] font-black leading-[0.92] tracking-[-0.06em] tabular-nums" data-ride-live-power>
                    {{ live.power }}<span class="text-[30px] font-extrabold tracking-normal"> W</span>
                </p>
                <p class="mt-1 text-[16px] font-bold" data-ride-live-target>
                    <template v-if="free">Frei gefahren · Steigung {{ live.grade.toLocaleString('de-DE', { minimumFractionDigits: 1 }) }} %</template>
                    <template v-else>Ziel {{ live.target }} W · {{ percent }} % FTP<template v-if="hit && !paused"> · {{ hit }}</template></template>
                </p>
                <p v-if="sticker" class="absolute right-4 top-[calc(env(safe-area-inset-top)+104px)] rotate-[8deg] rounded-[8px] bg-[#C6F432] px-[11px] py-[7px] text-[13px] font-black text-[#0B0B12] motion-reduce:rotate-0" data-ride-live-sticker>{{ sticker }}</p>
            </div>

            <div class="flex items-baseline justify-between px-5 pt-1">
                <p class="text-[68px] font-black leading-none tracking-[-0.04em] tabular-nums" data-ride-live-left>{{ clock(position.left) }}</p>
                <p class="text-right text-[14px] font-semibold text-[#A1A1AA]">{{ until.top }}<br>{{ until.bottom }}</p>
            </div>

            <div class="flex gap-[10px] px-5 pt-3">
                <div class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Puls</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums text-[#FF4D6D]">{{ live.heart_rate ?? '–' }}<span class="text-[11px] font-semibold text-[#A1A1AA]"> bpm</span></p>
                </div>
                <div class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Tritt</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums">{{ live.cadence ?? '–' }}<span class="text-[11px] font-semibold text-[#A1A1AA]"> rpm</span></p>
                </div>
                <div class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Zeit</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums">{{ clock(live.elapsed) }}</p>
                </div>
            </div>

            <div class="px-5 pt-[18px]">
                <div class="relative">
                    <div class="flex h-[62px] items-end gap-[3px]" aria-hidden="true">
                        <div v-for="(s, i) in plan" :key="s.i" class="rounded-t-[4px]"
                            :style="{ flex: s.seconds, height: barHeight(s), background: (ZONE[s.zone] ?? ZONE[2]).fill, opacity: i < position.index ? 0.35 : 1 }"></div>
                    </div>
                    <div class="absolute -top-[6px] bottom-0 w-[2px] bg-white" :style="{ left: `${progress}%` }" aria-hidden="true"></div>
                </div>
                <div class="mt-[6px] flex justify-between text-[12px] font-semibold tabular-nums text-[#A1A1AA]">
                    <span>0:00</span><span>noch {{ clock(Math.max(0, total - live.elapsed)) }}</span><span>{{ clock(total) }}</span>
                </div>
            </div>

            <div class="mt-auto px-5 pb-[34px] pt-6">
                <p v-if="commandError" class="mb-2 text-center text-[13px] font-bold text-[#FF4D6D]" role="alert">{{ commandError }}</p>
                <div class="flex items-center gap-[10px]">
                    <button type="button" :disabled="paused || !!segment?.fixed"
                        class="min-h-[76px] flex-1 rounded-[22px] bg-[#1C1C26] text-[18px] font-extrabold transition active:scale-[0.97] disabled:opacity-40" data-ride-live-easier @click="send('easier')">
                        Leichter<span class="block text-[12px] font-semibold text-[#A1A1AA]">{{ free ? '− 0,5 %' : '− 5 %' }}</span>
                    </button>
                    <button type="button" :aria-label="paused ? 'Weiter' : 'Pause'"
                        class="h-[76px] w-[76px] shrink-0 rounded-full bg-[#FF7A1A] text-[22px] font-black text-[#0B0B12] transition active:scale-[0.95]" data-ride-live-pause @click="send(paused ? 'resume' : 'pause')">
                        {{ paused ? '▶' : 'II' }}
                    </button>
                    <button type="button" :disabled="paused || !!segment?.fixed"
                        class="min-h-[76px] flex-1 rounded-[22px] bg-[#1C1C26] text-[18px] font-extrabold transition active:scale-[0.97] disabled:opacity-40" data-ride-live-harder @click="send('harder')">
                        Schwerer<span class="block text-[12px] font-semibold text-[#A1A1AA]">{{ free ? '+ 0,5 %' : '+ 5 %' }}</span>
                    </button>
                </div>
                <p class="mt-3 text-center text-[12px] font-semibold text-[#A1A1AA]">Bildschirm bleibt an · Laptop fährt, iPhone steuert</p>
            </div>
        </div>

        <!-- ====================== Nach der Fahrt ====================== -->
        <div v-else-if="done && result" class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col pb-safe" data-ride-live-done>
            <div class="px-5 pb-[60px] text-[#0B0B12] [clip-path:polygon(0_0,100%_0,100%_84%,0_100%)]" :style="{ background: scoreTone }">
                <div class="pt-safe">
                    <p class="pt-[18px] text-[12px] font-extrabold uppercase tracking-[0.06em]">Geschafft · {{ clock(result.seconds) }}</p>
                </div>
                <h1 class="mt-2 text-[44px] font-black leading-none tracking-[-0.035em] hyphens-auto" lang="de">{{ live.title }}</h1>
                <p v-if="result.score !== null" class="mt-[18px] inline-block -rotate-[5deg] rounded-[10px] bg-[#0B0B12] px-[14px] py-2 text-[30px] font-black motion-reduce:rotate-0" :style="{ color: scoreTone }" data-ride-live-score>Soll/Ist {{ result.score }}</p>
            </div>

            <div class="flex gap-[10px] px-5 pt-[6px]">
                <div v-if="result.watts" class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Leistung Ø</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums">{{ result.watts }}<span class="text-[11px] font-semibold text-[#A1A1AA]"> W</span></p>
                </div>
                <div v-if="result.heart_rate" class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Puls Ø</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums text-[#FF4D6D]">{{ result.heart_rate }}<span class="text-[11px] font-semibold text-[#A1A1AA]"> bpm</span></p>
                </div>
                <div v-if="result.cadence" class="min-w-0 flex-1 rounded-[18px] bg-[#1C1C26] px-[14px] py-3">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">Tritt Ø</p>
                    <p class="whitespace-nowrap text-[28px] font-black tracking-[-0.03em] tabular-nums">{{ result.cadence }}<span class="text-[11px] font-semibold text-[#A1A1AA]"> rpm</span></p>
                </div>
            </div>

            <div v-if="result.blocks.length" class="px-5 pt-4">
                <div class="rounded-[18px] bg-[#1C1C26] px-4 py-[14px]">
                    <p class="text-[12px] font-bold text-[#A1A1AA]">{{ blocksTitle }}</p>
                    <div class="mt-[10px] flex h-[70px] items-end gap-2" aria-hidden="true">
                        <div v-for="(b, i) in result.blocks" :key="i" class="flex-1 rounded-[8px] bg-[#FF4D6D]"
                            :style="{ height: `${Math.max(12, Math.round((b.watts / blockPeak) * 100))}%`, opacity: b.score >= 80 ? 1 : 0.6 }"></div>
                    </div>
                    <div class="mt-[6px] flex gap-2 text-[13px] font-extrabold tabular-nums">
                        <span v-for="(b, i) in result.blocks" :key="i" class="flex-1 text-center" :class="b.score >= 80 ? '' : 'text-[#A1A1AA]'">{{ b.watts }}</span>
                    </div>
                </div>
            </div>

            <div class="mt-auto flex flex-col gap-[10px] px-5 pb-[34px] pt-6">
                <button type="button" class="min-h-[56px] rounded-[16px] bg-[#FF7A1A] text-[17px] font-extrabold text-[#0B0B12] active:opacity-80" data-ride-live-activity @click="leave(result.url)">Zur Aktivität</button>
                <a v-if="result.fit_url" :href="result.fit_url" download class="flex min-h-[52px] items-center justify-center rounded-[16px] bg-[#1C1C26] text-[16px] font-bold active:opacity-80" data-ride-fit @click="fitFile.open($event, result.fit_url)">{{ fitFile.state.busy ? 'Datei wird geholt …' : fitFile.state.ready ? 'Datei ist bereit: jetzt sichern' : 'FIT-Datei laden' }}</a>
                <p v-if="fitFile.state.error" class="text-center text-[13px] font-bold text-[#FF4D6D]" role="alert">{{ fitFile.state.error }}</p>
            </div>
        </div>

        <!-- ====================== Keine Fahrt ====================== -->
        <div v-else class="mx-auto flex min-h-[100dvh] w-full max-w-[520px] flex-col px-5 pb-safe" data-ride-live-empty>
            <div class="pt-safe">
                <button type="button" class="-ml-2 mt-[14px] flex h-11 items-center px-2 text-[15px] font-bold text-[#A1A1AA] active:opacity-60" @click="back">‹ Zurück</button>
            </div>
            <h1 class="mt-6 text-[38px] font-black leading-[1.05] tracking-[-0.035em]">{{ live?.phase === 'ended' ? 'Die Fahrt ist vorbei.' : 'Gerade läuft keine Fahrt.' }}</h1>
            <p class="mt-3 text-[16px] font-semibold text-[#A1A1AA]">Starte am Laptop eine Radeinheit mit „Jetzt fahren“. Diese Seite zeigt sie dann von selbst, mit demselben Konto und ohne Koppeln.</p>
        </div>
    </div>
</template>
