<script setup>
/**
 * „Dein Plan steht“ mit Passt und Ändern (Schritt 6, nur mit Vorschau):
 * drei Karten — deine Läufe, womit der Plan startet, deine Schwelle. Die
 * Karten rechnet der Server (`FirstPlan::readings()`, nur mit Vorschau),
 * hier wird gezeichnet und geschickt.
 *
 * - „Passt“ schließt die Karte, rechnet nichts.
 * - Startumfang ändern rechnet die Woche ab morgen neu (eigener Grund, zählt
 *   nicht zu den drei am Tag); die Karte wartet, bis der Plan steht, und lädt
 *   dann die Seite neu.
 * - Schwelle ändern zieht nur die Tempi nach und sagt ehrlich, wenn eine
 *   schnellere Quelle weiter gilt.
 *
 * Nichts davon ist Pflicht: „Zum ersten Lauf“ geht auch ohne (Jan).
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { hours, keepUnits } from '@/Composables/useFormat';

const props = defineProps({
    event:    { type: Object, required: true },
    readings: { type: Array, default: () => [] },
    bold:     { type: Boolean, default: false },
});

const cards   = ref(props.readings);
const open    = ref(null);      // Schlüssel der Karte, die gerade geändert wird
const busy    = ref(false);
const error   = ref('');
const note    = ref('');        // Satz nach der Schwelle („Deine Bestzeit gilt weiter …“)
const failed  = ref(null);      // Karte, deren Neuberechnung gescheitert ist
const updating = ref(false);
const minutes = ref(0);
const level   = ref(null);
const pace    = ref('');

watch(() => props.readings, (r) => { cards.value = r; });

let timer = null;
const openedMinutes = ref(null);   // Stand beim Öffnen: ohne Änderung gibt es nichts zu übernehmen
onBeforeUnmount(() => clearInterval(timer));

function clock(min) {
    const h = hours(Math.max(0, min) * 60);
    return `${h.value}\u00A0${h.unit}`;
}

function startChange(card) {
    error.value = '';
    note.value  = '';
    open.value  = card.key;
    const c = card.change ?? {};
    if (c.kind === 'minutes') { minutes.value = c.minutes; openedMinutes.value = c.minutes; }
    if (c.kind === 'level') level.value = c.level;
    if (c.kind === 'pace') pace.value = c.pace ?? '';
}

// Schritte auf dem Raster der gezeigten Woche (Basis ± k · 15), die Grenzen
// als letzter Punkt: von 2:36 (60 %) geht es wieder auf 2:45, 3:00 … 4:20,
// nicht auf 2:51 … 4:21 (FirstPlan::startAllowed() prüft dasselbe).
function step(card, dir) {
    const c = card.change;
    const base = c.base ?? c.minutes;
    const k = dir > 0
        ? Math.floor((minutes.value - base) / c.step) + 1
        : Math.ceil((minutes.value - base) / c.step) - 1;
    minutes.value = Math.min(c.max, Math.max(c.min, base + k * c.step));
}

const canLower = computed(() => {
    const c = cards.value.find(k => k.key === 'start')?.change;
    return c && minutes.value > c.min;   // der letzte Schritt endet genau auf der Grenze
});
const canRaise = computed(() => {
    const c = cards.value.find(k => k.key === 'start')?.change;
    return c && minutes.value < c.max;
});

// Nur die erste Meldung, auf Deutsch. Laravel hängt an `message` „(and 1
// more error)“ an, und ein 429 kommt als „Too Many Attempts.“.
function message(e, fallback) {
    const res  = e?.response;
    const data = res?.data ?? {};
    if (res?.status === 429) return 'Zu viele Versuche. Warte eine Minute und versuch es dann noch einmal.';
    if (data.errors) return Object.values(data.errors).flat()[0] ?? fallback;
    const text = data.message ?? data.error;
    if (!text || /^(The |Too Many|Server Error|Unauthenticated|This action|Forbidden|Not Found)/.test(text)) return fallback;   // englische Standardtexte
    return text.replace(/\s*\(and \d+ more errors?\)$/, '');
}

async function ok(card) {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await axios.post(route('plan.first.check', props.event.id), { key: card.key });
        cards.value = data.readings;
    } catch (e) {
        error.value = message(e, 'Das hat nicht geklappt.');
    } finally {
        busy.value = false;
    }
}

async function saveStart(card) {
    busy.value = true;
    error.value = '';
    const body = card.change.kind === 'level' ? { level: level.value } : { minutes: minutes.value };
    try {
        const { data } = await axios.post(route('plan.first.start', props.event.id), body);
        cards.value = data.readings;
        open.value = null;
        failed.value = null;
        if (data.replanning) wait(card.key);
    } catch (e) {
        error.value = message(e, 'Das hat nicht geklappt.');
    } finally {
        busy.value = false;
    }
}

async function saveThreshold() {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await axios.post(route('plan.first.threshold', props.event.id), { pace: pace.value });
        cards.value = data.readings;
        open.value = null;
        note.value = data.still_applies?.message ?? '';
        router.reload({ only: ['week', 'rows', 'sentence'] });
    } catch (e) {
        error.value = message(e, 'Das hat nicht geklappt.');
    } finally {
        busy.value = false;
    }
}

// Die Woche rechnet in der Queue neu. Nachfragen, bis sie steht (höchstens
// fünf Minuten), dann die Seite mit der neuen Woche laden.
function wait(key) {
    updating.value = true;
    const startedAt = Date.now();
    clearInterval(timer);
    timer = setInterval(async () => {
        if (Date.now() - startedAt > 5 * 60 * 1000) {
            clearInterval(timer);
            updating.value = false;
            return;
        }
        try {
            const { data } = await axios.get(route('events.plan.generate-status', props.event.id));
            if (data.status === 'failed') {
                // Nichts neu laden und nichts „Geändert“ nennen: die Woche
                // steht, wie sie war.
                clearInterval(timer);
                updating.value = false;
                failed.value = key;
            } else if (data.status === 'ready') {
                clearInterval(timer);
                router.reload({ onFinish: () => { updating.value = false; } });
            }
        } catch {
            // weiter fragen
        }
    }, 2500);
}

const cardClass = computed(() => props.bold ? 'rounded-[24px] bg-surface px-4 py-3.5' : 'rounded-card bg-surface px-4 py-3.5');
</script>

<template>
    <div class="flex flex-col gap-2.5" data-first-readings>
        <p v-if="failed" class="rounded-[16px] bg-surface-2 px-3.5 py-2.5 text-[14px] font-semibold text-danger" role="alert" data-reading-failed>
            Die Anpassung hat gerade nicht geklappt. Tipp noch einmal auf „Ändern“, stell deinen Wert neu ein und übernimm ihn.
        </p>
        <p v-if="updating" class="rounded-[16px] bg-accent-soft px-3.5 py-2.5 text-[14px] font-semibold text-accent-ink" role="status" data-reading-updating>
            Dein Plan wird angepasst, das dauert ein bis zwei Minuten.
        </p>

        <section v-for="card in cards" :key="card.key" :class="cardClass" :data-reading="card.key" :data-reading-state="card.state ?? 'open'">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0" lang="de">
                    <h3 class="text-[13px] font-bold text-ink-3">{{ card.title }}</h3>
                    <p class="mt-0.5 break-words text-[20px] font-black leading-tight tracking-[-0.02em] text-ink">{{ keepUnits(card.value) }}</p>
                </div>
                <span v-if="card.state && failed !== card.key" class="mt-0.5 flex shrink-0 items-center gap-1 whitespace-nowrap text-[13px] font-bold text-success-ink">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7" /></svg>
                    {{ card.state === 'changed' ? 'Geändert' : card.state === 'kept' ? 'Gilt weiter' : 'Passt' }}
                </span>
            </div>
            <p v-if="card.detail" class="mt-1 break-words text-[14px] leading-snug text-ink-2 hyphens-auto" lang="de">{{ keepUnits(card.detail) }}</p>
            <p v-if="card.key === 'threshold' && note" class="mt-2 rounded-[12px] bg-surface-2 px-3 py-2 text-[13px] leading-snug text-ink-2" data-reading-note>{{ keepUnits(note) }}</p>

            <!-- Ändern: Startumfang in Minuten -->
            <div v-if="open === card.key && card.change?.kind === 'minutes'" class="mt-3">
                <div class="flex items-center justify-between gap-2 rounded-[14px] bg-surface-2 p-1.5">
                    <button type="button" class="grid h-11 w-11 shrink-0 place-items-center rounded-[10px] bg-surface text-[22px] font-black disabled:opacity-40"
                        :disabled="!canLower" aria-label="15 Minuten weniger" @click="step(card, -1)">−</button>
                    <span class="min-w-0 text-center text-[18px] font-black tabular-nums" data-reading-minutes>{{ clock(minutes) }}</span>
                    <button type="button" class="grid h-11 w-11 shrink-0 place-items-center rounded-[10px] bg-surface text-[22px] font-black disabled:opacity-40"
                        :disabled="!canRaise" aria-label="15 Minuten mehr" @click="step(card, 1)">+</button>
                </div>
                <p class="mt-1.5 text-[12px] leading-snug text-ink-3">Zwischen {{ clock(card.change.min) }} und {{ clock(card.change.max) }} in der ersten vollen Woche. Von dort steigert der Plan wie gewohnt.</p>
            </div>

            <!-- Ändern: Startumfang ohne Läufe -->
            <div v-else-if="open === card.key && card.change?.kind === 'level'" class="mt-3 flex flex-wrap gap-1.5" role="radiogroup" aria-label="Wie viel läufst du zurzeit pro Woche?">
                <button v-for="o in card.change.options" :key="o.key" type="button" role="radio" :aria-checked="level === o.key"
                    class="h-10 rounded-full px-3.5 text-[14px] font-bold"
                    :class="level === o.key ? 'bg-ink text-canvas' : 'bg-surface-2 text-ink'"
                    :data-reading-level="o.key" @click="level = o.key">{{ o.label }}</button>
            </div>

            <!-- Ändern: Schwelle -->
            <div v-else-if="open === card.key && card.change?.kind === 'pace'" class="mt-3">
                <label class="block text-[13px] font-semibold text-ink-3" :for="`reading-pace-${event.id}`">Schwelle pro km (etwa dein Tempo für eine Stunde)</label>
                <input :id="`reading-pace-${event.id}`" v-model="pace" type="text" inputmode="decimal" placeholder="4:30" autocomplete="off"
                    class="mt-1 h-11 w-full rounded-[12px] border-0 bg-surface-2 px-3 text-[16px] font-bold tabular-nums text-ink" data-reading-pace>
            </div>

            <p v-if="open === card.key && error" class="mt-2 text-[13px] font-semibold text-danger" role="alert">{{ error }}</p>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <template v-if="open === card.key">
                    <button type="button" class="h-10 rounded-full bg-accent px-4 text-[15px] font-bold text-on-accent disabled:opacity-50" :disabled="busy || (card.change?.kind === 'minutes' && minutes === openedMinutes) || (card.change?.kind === 'level' && !level)"
                        data-reading-save @click="card.key === 'threshold' ? saveThreshold() : saveStart(card)">Übernehmen</button>
                    <button type="button" class="h-10 rounded-full px-3 text-[15px] font-bold text-accent" @click="open = null; error = ''">Abbrechen</button>
                </template>
                <template v-else>
                    <button v-if="!card.state" type="button" class="h-10 rounded-full bg-ink px-4 text-[15px] font-bold text-canvas disabled:opacity-50" :disabled="busy"
                        data-reading-ok @click="ok(card)">Passt</button>
                    <button v-if="card.change" type="button" class="h-10 rounded-full px-3 text-[15px] font-bold text-accent" :disabled="busy || updating"
                        data-reading-change @click="startChange(card)">Ändern</button>
                    <Link v-if="card.fix" :href="card.fix.href" class="flex h-10 items-center px-3 text-[15px] font-bold text-accent" data-reading-fix>{{ card.fix.label }}</Link>
                </template>
            </div>
        </section>
        <p v-if="!open && error" class="text-[13px] font-semibold text-danger" role="alert">{{ error }}</p>
    </div>
</template>
