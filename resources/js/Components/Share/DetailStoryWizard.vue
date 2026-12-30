<script setup>
/**
 * „Mit Details“: ein Teilen-Bild in drei Schritten (Jan, 30.12.2026, Mockup
 * „Zone3 Teilen mit Details“). 1 Was soll drauf (bis 4 Zahlen, bis 2 Grafiken),
 * 2 Look und Format, 3 Vorschau mit Sichern und Teilen. Gezeichnet wird im
 * Browser (`useDetailStory`), die Fakten kommen aus `useActivityDetail`.
 * Das eigene Foto verlässt das Gerät nicht. „Zone3.“ steht immer im Bild
 * (Jan: „Das darf man nicht abwählen können“).
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import {
    GRAPHIC_DOTS, GRAPHIC_KEYS, GRAPHIC_LABELS, MAX_GRAPHICS, MAX_NUMBERS, NUMBER_KEYS,
    detailFacts, startSelection,
} from '@/Composables/useActivityDetail';
import { FORMATS, LOOKS, drawDetailStory, formatHeight } from '@/Composables/useDetailStory';
import { shareStory } from '@/Composables/useStoryImage';
import { downloadBlob } from '@/Composables/useSessionStory';
import { isNativeApp } from '@/Composables/useNativeApp';

const STORE_KEY = 'zone3-detail-story';

const props = defineProps({
    show: { type: Boolean, default: false },
    /** { activity, paceZones, linkedSession, execution, chart } – null, solange es lädt. */
    source: { type: Object, default: null },
    /** Konnte nicht geladen werden. */
    failed: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);

const facts = computed(() => (props.source ? detailFacts(props.source) : null));

function readStore() {
    try {
        const raw = localStorage.getItem(STORE_KEY);
        return raw ? JSON.parse(raw) : null;
    } catch { return null; }
}

const step      = ref(1);
const numbers   = ref([]);
const graphics  = ref([]);
const look      = ref('color');
const format    = ref('story');
const showPace  = ref(true);
const remember  = ref(true);
const ownPhoto  = ref(null);
const preview   = ref(null);
const blob      = ref(null);
const busy      = ref(false);
const note      = ref(null);
const thumbs    = ref({});
const fileInput = ref(null);

function start() {
    if (!facts.value) return;
    const raw = readStore();
    const off = raw?.remember === false;
    const stored = off ? null : raw;
    const sel = startSelection(facts.value, stored);
    numbers.value = sel.numbers;
    graphics.value = sel.graphics;
    look.value = stored?.look && stored.look !== 'photo' && LOOKS.some(l => l.key === stored.look) ? stored.look : 'color';
    format.value = FORMATS.some(f => f.key === stored?.format) ? stored.format : 'story';
    showPace.value = stored?.showPace ?? true;
    remember.value = !off;
    step.value = 1;
    note.value = null;
}

watch(() => [props.show, facts.value], ([open]) => { if (open) start(); }, { immediate: true });

const numberKeys  = computed(() => NUMBER_KEYS.filter(k => facts.value?.numbers[k]));
const graphicKeys = computed(() => GRAPHIC_KEYS.filter(k => facts.value?.graphics[k]));

/** Zahl oder Grafik an/aus, in fester Reihenfolge, höchstens `max`. */
function toggle(kind, key) {
    const list = kind === 'numbers' ? numbers : graphics;
    const order = kind === 'numbers' ? NUMBER_KEYS : GRAPHIC_KEYS;
    const max = kind === 'numbers' ? MAX_NUMBERS : MAX_GRAPHICS;
    const cur = list.value;
    if (cur.includes(key)) { list.value = cur.filter(k => k !== key); return; }
    if (cur.length >= max) return;
    list.value = order.filter(k => cur.includes(k) || k === key);
}

const options = computed(() => ({
    numbers: numbers.value,
    graphics: graphics.value,
    look: look.value,
    format: format.value,
    showPace: showPace.value,
    photo: look.value === 'photo' ? ownPhoto.value : null,
}));

let run = 0;
async function render() {
    if (!props.show || !facts.value) return;
    const mine = ++run;
    busy.value = true;
    note.value = null;
    try {
        const b = await drawDetailStory(facts.value, options.value);
        if (mine !== run) return;
        if (preview.value) URL.revokeObjectURL(preview.value);
        blob.value = b;
        preview.value = URL.createObjectURL(b);
    } catch {
        if (mine === run) note.value = 'Das Bild konnte nicht erstellt werden.';
    } finally {
        if (mine === run) busy.value = false;
    }
}
watch(() => [props.show, facts.value, options.value], render, { immediate: true, deep: true });

// Kleine Bilder je Look im zweiten Schritt, immer im Story-Format.
let thumbRun = 0;
async function renderThumbs() {
    if (step.value !== 2 || !facts.value) return;
    const mine = ++thumbRun;
    const next = {};
    for (const l of LOOKS) {
        if (l.key === 'photo' && !ownPhoto.value) continue;
        try {
            const b = await drawDetailStory(facts.value, { ...options.value, look: l.key, format: 'story', photo: ownPhoto.value });
            if (mine !== thumbRun) return;
            next[l.key] = URL.createObjectURL(b);
        } catch { /* ohne Bild bleibt die Fläche */ }
    }
    Object.values(thumbs.value).forEach(u => URL.revokeObjectURL(u));
    thumbs.value = next;
}
watch(() => [step.value, numbers.value, graphics.value, showPace.value, ownPhoto.value], renderThumbs, { deep: true });

// Gemerkt wird je Gerät, nie das Foto.
watch(() => [remember.value, numbers.value, graphics.value, look.value, format.value, showPace.value], () => {
    if (!props.show || !facts.value) return;
    try {
        if (!remember.value) { localStorage.setItem(STORE_KEY, JSON.stringify({ remember: false })); return; }
        localStorage.setItem(STORE_KEY, JSON.stringify({
            numbers: numbers.value, graphics: graphics.value,
            look: look.value === 'photo' ? 'color' : look.value,
            format: format.value, showPace: showPace.value,
        }));
    } catch { /* privates Fenster */ }
}, { deep: true });

function pickLook(key) {
    if (key === 'photo' && !ownPhoto.value) { fileInput.value?.click(); return; }
    look.value = key;
}

function onPhoto(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    ownPhoto.value = URL.createObjectURL(file);
    look.value = 'photo';
}

function back() {
    if (step.value > 1) step.value -= 1;
    else emit('close');
}

const fileName = computed(() => (look.value === 'sticker' ? 'zone3-details-sticker.png' : 'zone3-details.png'));

async function share() {
    if (!blob.value) return;
    const how = await shareStory(blob.value, fileName.value);
    if (how === 'downloaded') note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

/** Sichern: in der App über das Teilen-Menü („Bild sichern“), im Browser als Download. */
async function save() {
    if (!blob.value) return;
    if (isNativeApp()) {
        await shareStory(blob.value, fileName.value);
        return;
    }
    downloadBlob(blob.value, fileName.value);
    note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

const height = computed(() => formatHeight(format.value));
const aspect = computed(() => `1080 / ${height.value}`);
const isSticker = computed(() => look.value === 'sticker');
const device = computed(() => {
    if (typeof navigator === 'undefined') return 'deinem Gerät';
    const ua = navigator.userAgent;
    if (/iPhone/.test(ua)) return 'deinem iPhone';
    if (/iPad/.test(ua)) return 'deinem iPad';
    if (/Android/.test(ua)) return 'deinem Handy';
    return 'deinem Gerät';
});

onBeforeUnmount(() => {
    if (preview.value) URL.revokeObjectURL(preview.value);
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    Object.values(thumbs.value).forEach(u => URL.revokeObjectURL(u));
});

const nextLabel = computed(() => (step.value === 1 ? 'Weiter: Look' : 'Weiter: Vorschau'));
</script>

<template>
    <Teleport to="body">
        <Transition enter-active-class="transition duration-300 ease-sheet" enter-from-class="translate-y-full"
            leave-active-class="transition duration-200 ease-out-strong" leave-to-class="translate-y-full">
            <div v-if="show" class="fixed inset-0 z-[70] flex flex-col bg-canvas text-ink" role="dialog" aria-modal="true"
                aria-label="Bild mit Details bauen" data-testid="detail-wizard" :data-step="step">
                <!-- Kopf -->
                <div class="shrink-0 px-4 pt-safe">
                    <div class="grid h-12 grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2">
                        <button type="button" class="flex items-center gap-1 justify-self-start text-[17px] text-accent active:opacity-60" @click="back">
                            <svg class="h-4 w-2.5" viewBox="0 0 10 16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2 2 8l6 6" /></svg>
                            Zurück
                        </button>
                        <span class="text-[17px] font-bold">Bild bauen</span>
                        <span class="justify-self-end text-[15px] font-semibold tabular-nums text-ink-3">{{ step }}/3</span>
                    </div>
                    <div class="flex gap-1.5 pb-3" aria-hidden="true">
                        <span v-for="n in 3" :key="n" class="h-1 flex-1 rounded-full" :class="n <= step ? 'bg-ink' : 'bg-surface-3'" />
                    </div>
                </div>

                <div v-if="!facts" class="flex flex-1 flex-col items-center justify-center gap-3 px-8 text-center">
                    <template v-if="failed">
                        <p class="text-[17px] font-semibold">Die Daten konnten nicht geladen werden.</p>
                        <button type="button" class="text-[17px] text-accent" @click="emit('close')">Schließen</button>
                    </template>
                    <ZoneSpinner v-else class="h-7 w-7 text-ink-3" />
                </div>

                <div v-else class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                    <div class="mx-auto w-full max-w-[560px] px-5 pb-36">
                        <!-- Vorschau -->
                        <div class="flex flex-col items-center pt-1">
                            <div class="relative overflow-hidden rounded-[12px] shadow-[0_8px_30px_rgb(0_0_0/0.25)]"
                                :class="[step === 3 ? 'w-[min(78vw,300px,calc((100dvh-300px)*0.5625))]' : (step === 2 ? 'w-[140px]' : 'w-[130px]'),
                                    isSticker ? 'bg-[repeating-conic-gradient(#3a3a3c_0_25%,#2c2c2e_0_50%)] bg-[length:12px_12px]' : 'bg-surface-2']"
                                :style="{ aspectRatio: aspect }">
                                <img v-if="preview" :src="preview" alt="Vorschau des Bilds" class="h-full w-full object-contain" data-testid="detail-preview" />
                                <div v-if="busy" class="absolute inset-0 flex items-center justify-center bg-black/20">
                                    <ZoneSpinner class="h-6 w-6 text-white" />
                                </div>
                            </div>
                        </div>

                        <!-- Schritt 1: Inhalt -->
                        <div v-if="step === 1" class="mt-5 flex flex-col gap-[18px]">
                            <h2 class="text-[24px] font-black tracking-[-0.035em]">Was soll drauf?</h2>
                            <div class="flex flex-col gap-2.5">
                                <div class="flex items-baseline justify-between">
                                    <span class="text-[13px] font-extrabold tracking-[0.06em] text-ink-3">ZAHLEN</span>
                                    <span class="text-[12px] text-ink-3">bis {{ MAX_NUMBERS }}</span>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <button v-for="k in numberKeys" :key="k" type="button" :aria-pressed="numbers.includes(k)" :data-number="k"
                                        class="inline-flex min-h-[40px] items-center gap-1.5 rounded-full px-3.5 text-[14px] font-bold transition-colors active:scale-95 disabled:opacity-40"
                                        :class="numbers.includes(k) ? 'bg-ink text-canvas' : 'bg-surface text-ink'"
                                        :disabled="!numbers.includes(k) && numbers.length >= MAX_NUMBERS"
                                        @click="toggle('numbers', k)">
                                        <svg v-if="numbers.includes(k)" class="h-3 w-3" viewBox="0 0 12 12" aria-hidden="true"><path d="M2 6.5 5 9l5-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
                                        {{ facts.numbers[k].label }}
                                    </button>
                                </div>
                            </div>
                            <div v-if="graphicKeys.length" class="flex flex-col gap-2.5">
                                <div class="flex items-baseline justify-between">
                                    <span class="text-[13px] font-extrabold tracking-[0.06em] text-ink-3">GRAFIK</span>
                                    <span class="text-[12px] text-ink-3">bis {{ MAX_GRAPHICS }}</span>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <button v-for="k in graphicKeys" :key="k" type="button" :aria-pressed="graphics.includes(k)" :data-graphic="k"
                                        class="inline-flex min-h-[40px] items-center gap-1.5 rounded-full px-3.5 text-[14px] font-bold transition-colors active:scale-95 disabled:opacity-40"
                                        :class="graphics.includes(k) ? 'bg-ink text-canvas' : 'bg-surface text-ink'"
                                        :disabled="!graphics.includes(k) && graphics.length >= MAX_GRAPHICS"
                                        @click="toggle('graphics', k)">
                                        <svg v-if="graphics.includes(k)" class="h-3 w-3" viewBox="0 0 12 12" aria-hidden="true"><path d="M2 6.5 5 9l5-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
                                        <span class="h-2 w-2 shrink-0 rounded-full" :style="{ background: GRAPHIC_DOTS[k] }" aria-hidden="true" />
                                        {{ k === 'pace' && facts.numbers.pace?.label === 'Tempo' ? 'Tempo-Verlauf' : GRAPHIC_LABELS[k] }}
                                    </button>
                                </div>
                                <p v-if="graphics.includes('route')" class="text-[13px] leading-snug text-ink-3">Start und Ziel sind um 200 m gekürzt, damit niemand deine Haustür abliest.</p>
                            </div>
                        </div>

                        <!-- Schritt 2: Look -->
                        <div v-else-if="step === 2" class="mt-5 flex flex-col gap-5">
                            <h2 class="text-[24px] font-black tracking-[-0.035em]">Wie soll es aussehen?</h2>
                            <div class="grid grid-cols-4 gap-2" role="radiogroup" aria-label="Look">
                                <button v-for="l in LOOKS" :key="l.key" type="button" role="radio" :aria-checked="look === l.key" :data-look="l.key"
                                    class="flex min-w-0 flex-col items-center gap-2 active:scale-95" @click="pickLook(l.key)">
                                    <span class="flex aspect-[9/16] w-full max-w-[70px] items-center justify-center overflow-hidden rounded-[8px]"
                                        :class="[look === l.key ? 'outline outline-[3px] outline-offset-[3px] outline-ink' : '',
                                            l.key === 'sticker' ? 'bg-[repeating-conic-gradient(#3a3a3c_0_25%,#2c2c2e_0_50%)] bg-[length:8px_8px]' : 'bg-surface-2',
                                            l.key === 'photo' && !ownPhoto ? 'border-[1.5px] border-dashed border-line-strong bg-transparent' : '']">
                                        <img v-if="thumbs[l.key]" :src="thumbs[l.key]" alt="" class="h-full w-full object-contain" />
                                        <svg v-else-if="l.key === 'photo'" class="h-6 w-6 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3" /><circle cx="12" cy="12" r="3.2" /><path d="M8 5l1.5-2h5L16 5" /></svg>
                                    </span>
                                    <span class="w-full truncate text-center text-[13px]" :class="look === l.key ? 'font-bold text-ink' : 'font-semibold text-ink-3'">{{ l.label }}</span>
                                </button>
                            </div>
                            <input ref="fileInput" type="file" accept="image/*" class="hidden" @change="onPhoto" />
                            <p v-if="look === 'photo'" class="-mt-2 text-[13px] leading-snug text-ink-3">
                                Dein Foto bleibt auf dem Gerät.
                                <button type="button" class="text-accent" @click="fileInput?.click()">Anderes Foto</button>
                            </p>
                            <p v-if="isSticker" class="-mt-2 text-[13px] leading-snug text-ink-3">Durchsichtig zum Aufkleben: im Teilen-Menü „Kopieren“ wählen und in der Instagram-Story einfügen.</p>

                            <div class="flex flex-col gap-2.5">
                                <span class="text-[13px] font-extrabold tracking-[0.06em] text-ink-3">FORMAT</span>
                                <div class="flex gap-1 rounded-[13px] bg-surface p-1" role="radiogroup" aria-label="Format">
                                    <button v-for="f in FORMATS" :key="f.key" type="button" role="radio" :aria-checked="format === f.key" :data-format="f.key"
                                        class="h-9 min-w-0 flex-1 truncate rounded-[10px] px-1 text-[14px] font-bold transition-colors"
                                        :class="format === f.key ? 'bg-ink text-canvas' : 'text-ink'" @click="format = f.key">{{ f.label }}</button>
                                </div>
                            </div>

                            <div>
                                <div v-if="facts.numbers.pace?.tempo !== false || graphics.includes('laps') || graphics.includes('pace')"
                                    class="flex items-center justify-between gap-3 border-b border-line py-3">
                                    <span class="min-w-0 text-[15px] font-bold">Tempo zeigen</span>
                                    <Toggle v-model="showPace" label="Tempo zeigen" />
                                </div>
                                <div class="flex items-center justify-between gap-3 border-b border-line py-3">
                                    <span class="min-w-0">
                                        <span class="block text-[15px] font-bold">Auswahl merken</span>
                                        <span class="mt-0.5 block text-[12px] text-ink-3">nächstes Mal startet das Bild so</span>
                                    </span>
                                    <Toggle v-model="remember" label="Auswahl merken" />
                                </div>
                            </div>
                        </div>

                        <!-- Schritt 3: Vorschau -->
                        <div v-else class="mt-4 text-center">
                            <p class="text-[13px] text-ink-3">1080 × {{ height }} · gezeichnet auf {{ device }}</p>
                            <p v-if="isSticker" class="mx-auto mt-2 max-w-xs text-[13px] leading-snug text-ink-3">Durchsichtig zum Aufkleben: im Teilen-Menü „Kopieren“ wählen.</p>
                        </div>

                        <p v-if="note" class="mt-3 text-center text-[13px] text-ink-2">{{ note }}</p>
                    </div>
                </div>

                <!-- Unten fest -->
                <div v-if="facts" class="pointer-events-none absolute inset-x-0 bottom-0 bg-gradient-to-t from-canvas from-30% to-transparent px-5 pb-safe-sheet pt-4">
                    <div class="pointer-events-auto mx-auto w-full max-w-[560px]">
                        <button v-if="step < 3" type="button" data-testid="detail-next"
                            class="flex h-[54px] w-full items-center justify-center rounded-full bg-ink text-[17px] font-extrabold text-canvas active:scale-[0.98] disabled:opacity-40"
                            :disabled="!numbers.length && !graphics.length" @click="step += 1">{{ nextLabel }}</button>
                        <div v-else class="flex gap-2.5">
                            <button type="button" data-testid="detail-save" :disabled="!blob || busy"
                                class="flex h-[54px] min-w-0 flex-1 items-center justify-center gap-2 rounded-full bg-surface text-[16px] font-extrabold text-ink active:scale-[0.98] disabled:opacity-40" @click="save">
                                <svg class="h-[18px] w-[18px] shrink-0" viewBox="0 0 18 18" aria-hidden="true"><path d="M9 2v10M4.5 8 9 12.5 13.5 8M3 15.5h12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
                                Sichern
                            </button>
                            <button type="button" data-testid="detail-share" :disabled="!blob || busy"
                                class="flex h-[54px] min-w-0 flex-1 items-center justify-center gap-2 rounded-full bg-ink text-[16px] font-extrabold text-canvas active:scale-[0.98] disabled:opacity-40" @click="share">
                                <svg class="h-[18px] w-[18px] shrink-0" viewBox="0 0 18 18" aria-hidden="true"><path d="M9 11V2M5.5 5.5 9 2l3.5 3.5M4 9v6.5h10V9" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" /></svg>
                                Teilen
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
