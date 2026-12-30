<script setup>
/**
 * „Lauf teilen“ auf der Aktivitätsseite (Jan, 10.11.2026, Mockup
 * „Zone3 Kacheln und Lauf teilen“): Vorschau groß, darunter die Vorlagen
 * und „Eigenes“ für ein Foto aus der Mediathek. Gezeichnet wird im Browser
 * (`useRunStory`); das eigene Foto verlässt das Gerät nicht.
 *
 * Seit 14.12.2026 (Mockup 8 „Zone3 Einheiten teilen“): mit Soll/Ist eine
 * Vorlage „Soll/Ist“ (Plan gegen Gelaufen mit Umsetzungswert), „In der Crew
 * posten“ für eine geplante Einheit, Sichern und Teilen nebeneinander.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { DEFAULT_PHOTO, TEMPLATES, drawRunStory } from '@/Composables/useRunStory';
import { shareStory } from '@/Composables/useStoryImage';
import { useBold } from '@/Composables/useBold';
import { drawPlanVsActual, downloadBlob } from '@/Composables/useSessionStory';
import { isNativeApp } from '@/Composables/useNativeApp';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import DetailStoryWizard from '@/Components/Share/DetailStoryWizard.vue';
import DetailTileArt from '@/Components/Share/DetailTileArt.vue';
import { usePreview } from '@/Composables/usePreview';

// Mutige Farben im Bild nur in der Vorschau (Jan, 23.12.2026).
const storyBold = useBold();

const props = defineProps({
    show: { type: Boolean, default: false },
    data: { type: Object, required: true },
    /** Soll/Ist der Aktivität (`WorkoutExecution`), sonst null. */
    execution: { type: Object, default: null },
    /** Die geplante Einheit dahinter: dann „In der Crew posten“. */
    crewPost: { type: Boolean, default: false },
    /** Daten für „Mit Details“ ({ activity, paceZones, linkedSession, execution, chart }), sonst null. */
    detail: { type: Object, default: null },
});

// „Mit Details“ erst in der Vorschau (Jan, 30.12.2026).
const preview_ = usePreview();
const withDetails = computed(() => preview_.value && !!props.detail);
const wizardOpen = ref(false);
const emit = defineEmits(['close', 'crew']);

// Ohne passendes Foto (Gehen, Wandern, Sonstiges) beginnt das Blatt bei den Zahlen.
const startTemplate = () => (props.execution ? 'plan' : (props.data.noPhoto ? 'numbers' : 'photo'));
const template = ref(startTemplate());
const ownPhoto = ref(null);     // Object-URL des eigenen Fotos
const preview  = ref(null);     // Object-URL der Vorschau
const blob     = ref(null);
const busy     = ref(false);
const note     = ref(null);
const fileInput = ref(null);

const available = computed(() => {
    const list = TEMPLATES.filter(t => t.key !== 'route' || (props.data.coords?.length ?? 0) > 1)
        .filter(t => t.key !== 'photo' || !props.data.noPhoto || ownPhoto.value);
    if (!props.execution) return list;
    const at = list.findIndex(t => t.key === 'sticker');
    const plan = { key: 'plan', label: 'Soll/Ist' };
    return at < 0 ? [...list, plan] : [...list.slice(0, at), plan, ...list.slice(at)];
});

function verdict(score) {
    if (score == null) return null;
    if (score >= 80) return 'wie geplant';
    if (score >= 60) return 'fast wie geplant';
    return null;
}

function drawPlan() {
    const e = props.execution;
    return drawPlanVsActual({
        title: props.data.title,
        planned_parts: e.planned,
        actual_parts: e.actual,
        score: e.score ?? null,
        verdict: verdict(e.score),
        color: props.data.color ?? null,
        bold: storyBold.value,
        stats: [props.data.big.unit ? { value: `${props.data.big.value} ${props.data.big.unit}` } : { value: props.data.big.value },
            ...props.data.stats.map(st => ({ value: st.unit ? `${st.value} ${st.unit}` : st.value }))].slice(0, 3),
    });
}

let run = 0;
async function render() {
    if (!props.show) return;
    const mine = ++run;
    busy.value = true;
    note.value = null;
    try {
        const b = template.value === 'plan'
            ? await drawPlan()
            : await drawRunStory(template.value, { ...props.data, bold: storyBold.value }, ownPhoto.value);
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

watch(() => [props.show, template.value, ownPhoto.value], render, { immediate: true });

function pick(key) {
    template.value = key;
}

function choosePhoto() {
    fileInput.value?.click();
}

function onPhoto(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    ownPhoto.value = URL.createObjectURL(file);
    template.value = 'photo';
}

function useTemplatePhoto() {
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    ownPhoto.value = null;
    template.value = 'photo';
}

async function share() {
    if (!blob.value) return;
    const how = await shareStory(blob.value, fileName());
    if (how === 'downloaded') note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

function fileName() {
    return { sticker: 'zone3-sticker.png', plan: 'zone3-soll-ist.png' }[template.value] ?? 'zone3-lauf.png';
}

/** Sichern: in der App über das Teilen-Menü („Bild sichern“), im Browser als Download. */
async function save() {
    if (!blob.value) return;
    if (isNativeApp()) {
        await shareStory(blob.value, fileName());
        return;
    }
    downloadBlob(blob.value, fileName());
    note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

onBeforeUnmount(() => {
    if (preview.value) URL.revokeObjectURL(preview.value);
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
});

const isSticker = computed(() => template.value === 'sticker');
</script>

<template>
    <AppSheet :show="show" tall :title="`${data.noun ?? 'Lauf'} teilen`" @close="emit('close')">
        <div class="flex flex-col items-center" data-testid="share-run-sheet" :data-photo="data.photo || (data.noPhoto ? '' : DEFAULT_PHOTO)">
            <!-- Vorschau: 9:16, beim Sticker das Schachbrett für „durchsichtig“ -->
            <div class="relative w-[190px] overflow-hidden rounded-[14px]"
                :class="isSticker ? 'aspect-[27/16] w-[260px] bg-[repeating-conic-gradient(#3a3a3c_0_25%,#2c2c2e_0_50%)] bg-[length:14px_14px]' : 'aspect-[9/16] bg-surface-2'">
                <img v-if="preview" :src="preview" alt="Vorschau des Story-Bilds" class="h-full w-full object-cover" />
                <div v-if="busy" class="absolute inset-0 flex items-center justify-center bg-black/20">
                    <ZoneSpinner class="h-6 w-6 text-white" />
                </div>
            </div>
            <p v-if="isSticker" class="mt-3 max-w-xs text-center text-[13px] leading-snug text-ink-3">
                Durchsichtig zum Aufkleben: im Teilen-Menü „Kopieren“ wählen und in der Instagram-Story einfügen.
            </p>
        </div>

        <p class="mb-2 mt-5 text-[13px] font-semibold text-ink-3">Vorlage</p>
        <div class="no-scrollbar -mx-4 flex gap-2.5 overflow-x-auto px-4 pb-1 pt-1" role="radiogroup" aria-label="Vorlage">
            <button v-if="withDetails" type="button" data-testid="detail-tile"
                class="flex shrink-0 flex-col items-center gap-1.5 active:scale-95" @click="wizardOpen = true">
                <span class="relative h-[92px] w-[62px]">
                    <DetailTileArt class="h-full w-full rounded-[10px]" :color="data.color" />
                    <span class="absolute -right-1.5 -top-1.5 rounded-full border-2 border-surface bg-sport-interval px-1.5 py-px text-[9px] font-extrabold tracking-[0.04em] text-on-accent">NEU</span>
                </span>
                <span class="text-[11px] font-semibold text-ink">Mit Details</span>
            </button>
            <button v-for="t in available" :key="t.key" type="button" role="radio" :aria-checked="template === t.key"
                class="flex shrink-0 flex-col items-center gap-1.5 active:scale-95" @click="t.key === 'photo' && ownPhoto ? useTemplatePhoto() : pick(t.key)">
                <span class="flex h-[92px] w-[62px] items-center justify-center overflow-hidden rounded-[10px]"
                    :class="[template === t.key && !(t.key === 'photo' && ownPhoto) ? 'ring-[2.5px] ring-accent ring-offset-2 ring-offset-surface' : '',
                        { photo: 'bg-surface-2', route: 'bg-[#0B0E12]', plan: 'bg-[#0B0B0F]', numbers: 'bg-white', sticker: 'bg-[repeating-conic-gradient(#3a3a3c_0_25%,#2c2c2e_0_50%)] bg-[length:12px_12px]' }[t.key]]">
                    <img v-if="t.key === 'photo'" :src="data.photo || DEFAULT_PHOTO" alt="" class="h-full w-full object-cover" />
                    <svg v-else-if="t.key === 'route'" class="h-10 w-10" viewBox="0 0 40 40" aria-hidden="true"><path d="M6 28 C10 16 18 14 22 9 S34 8 33 18 S24 30 14 31Z" fill="none" stroke="#2997ff" stroke-width="2.4" /></svg>
                    <span v-else-if="t.key === 'plan'" class="flex w-10 flex-col gap-1" aria-hidden="true">
                        <span class="flex h-3 items-end gap-0.5 opacity-80"><span class="h-1.5 w-2 rounded-sm bg-success" /><span class="h-3 flex-1 rounded-sm bg-warn" /><span class="h-1.5 w-2 rounded-sm bg-success" /></span>
                        <span class="flex h-3 items-end gap-0.5"><span class="h-1.5 w-2 rounded-sm bg-success" /><span class="h-3 flex-1 rounded-sm bg-warn" /><span class="h-1.5 w-2 rounded-sm bg-success" /></span>
                        <span class="text-[13px] font-extrabold leading-none text-white">{{ execution?.score ?? '–' }}</span>
                    </span>
                    <span v-else-if="t.key === 'numbers'" class="font-rounded text-[17px] font-extrabold text-black">{{ data.big.value }}</span>
                    <span v-else class="text-center text-[10px] font-bold leading-tight text-white">ohne<br>Grund</span>
                </span>
                <span class="text-[11px]" :class="template === t.key && !(t.key === 'photo' && ownPhoto) ? 'font-semibold text-ink' : 'text-ink-3'">{{ t.label }}</span>
            </button>

            <button type="button" class="flex shrink-0 flex-col items-center gap-1.5 active:scale-95" @click="choosePhoto"
                :aria-label="ownPhoto ? 'Anderes eigenes Foto wählen' : 'Eigenes Foto wählen'">
                <span class="flex h-[92px] w-[62px] items-center justify-center overflow-hidden rounded-[10px]"
                    :class="ownPhoto && template === 'photo' ? 'ring-[2.5px] ring-accent ring-offset-2 ring-offset-surface' : 'border-[1.5px] border-dashed border-line-strong'">
                    <img v-if="ownPhoto" :src="ownPhoto" alt="" class="h-full w-full object-cover" />
                    <svg v-else class="h-6 w-6 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3" /><circle cx="12" cy="12" r="3.2" /><path d="M8 5l1.5-2h5L16 5" /></svg>
                </span>
                <span class="text-[11px]" :class="ownPhoto && template === 'photo' ? 'font-semibold text-ink' : 'text-accent'">Eigenes</span>
            </button>
            <input ref="fileInput" type="file" accept="image/*" class="hidden" @change="onPhoto" />
        </div>

        <p v-if="template === 'route'" class="mt-3 text-[13px] leading-snug text-ink-3">Start und Ziel sind um 200 m gekürzt, damit niemand deine Haustür abliest.</p>
        <p v-if="note" class="mt-3 text-[13px] text-ink-2">{{ note }}</p>

        <div v-if="crewPost" class="mt-5 overflow-hidden rounded-card bg-surface-2">
            <button type="button" data-testid="crew-post"
                class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-3"
                @click="emit('crew')">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[#AF52DE] text-white" aria-hidden="true">
                    <svg class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><circle cx="9" cy="8" r="3.2" /><path stroke-linecap="round" d="M3.5 19c.6-3 2.8-4.6 5.5-4.6s4.9 1.6 5.5 4.6" /><circle cx="17" cy="9" r="2.5" /><path stroke-linecap="round" d="M16 14.6c2.4 0 4 1.4 4.5 4" /></svg>
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-[17px] text-ink">An Freunde oder in der Crew posten</span>
                    <span class="block text-[13px] text-ink-3">Mit deinem Satz, ohne Bild</span>
                </span>
                <svg class="h-3.5 w-2 shrink-0 text-ink-3" viewBox="0 0 8 14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m1 1 6 6-6 6" /></svg>
            </button>
        </div>

        <div class="mt-5 flex gap-2.5">
            <AppButton class="flex-1" variant="secondary" :disabled="!blob || busy" @click="save">Sichern</AppButton>
            <AppButton class="flex-1" :disabled="!blob || busy" @click="share">Teilen</AppButton>
        </div>
    </AppSheet>
    <DetailStoryWizard v-if="withDetails" :show="show && wizardOpen" :source="detail" @close="wizardOpen = false" />
</template>
