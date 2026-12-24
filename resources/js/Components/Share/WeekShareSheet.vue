<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { shareStory } from '@/Composables/useStoryImage';
import { sessionType } from '@/Composables/useSessionTypes';
import { usePreview } from '@/Composables/usePreview';
import { drawWeekStory, downloadBlob } from '@/Composables/useSessionStory';
import { isNativeApp } from '@/Composables/useNativeApp';

// Mutige Farben im Bild nur in der Vorschau (Jan, 23.12.2026).
const storyBold = usePreview();

/**
 * Die Woche als Story-Bild (Ideen A und B, Mockup 9 „Zone3 Einheiten
 * teilen“, Jan 14.12.2026). Eine Ansicht für beides: ist schon etwas
 * erledigt, ist es der Rückblick („Drei von fünf geschafft.“), sonst die
 * Vorschau („Diese Woche: fünf Einheiten.“). Gezeichnet im Browser aus
 * derselben Woche wie die Karte auf Heute (`TrainingWeek`), ohne Modell.
 * Tempo, Puls oder Gründe stehen nie darauf.
 */
const props = defineProps({
    show: { type: Boolean, default: false },
    week: { type: Object, default: null },
    /** „Woche 6 von 19 · Aufbau“ */
    context: { type: String, default: null },
    /** Die Rennkarte von Heute, für die Zeile unten. */
    race: { type: Object, default: null },
});
const emit = defineEmits(['close']);

const WORDS = ['keine', 'eine', 'zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben', 'acht', 'neun', 'zehn'];
const word = (n) => WORDS[n] ?? String(n);
const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1);
const ZONE_OF = { interval: 5, race_prep: 5, tempo_run: 4, threshold: 4, strength: 1, core: 1, mobility: 1 };

const items = computed(() => (props.week?.days ?? []).flatMap((d) => d.items)
    .filter((it) => it.type !== 'rest' && !it.appointment && !it.unplanned));
const done = computed(() => items.value.filter((it) => it.status === 'completed').length);
const hours = computed(() => {
    const min = Math.round(items.value.filter((it) => it.status === 'completed').reduce((t, it) => t + (it.duration_min ?? 0), 0));
    return `${Math.trunc(min / 60)}:${String(min % 60).padStart(2, '0')}`;
});

const headline = computed(() => {
    const n = items.value.length;
    if (!done.value) return `Diese Woche: ${word(n)} ${n === 1 ? 'Einheit' : 'Einheiten'}.`;
    return `${cap(word(done.value))} von ${word(n)} geschafft.`;
});

const days = computed(() => (props.week?.days ?? []).map((d, i) => {
    const list = d.items.filter((it) => it.type !== 'rest');
    const main = list.find((it) => it.run) ?? list[0] ?? null;
    const minutes = list.reduce((t, it) => t + (it.duration_min || (it.distance_km ? it.distance_km * 6 : 0)), 0)
        || (d.run_km > 0 ? d.run_km * 6 : 0);
    return {
        letter: 'MDMDFSS'[i],
        minutes,
        done: d.state === 'done' || list.some((it) => it.status === 'completed'),
        zone: main ? (ZONE_OF[main.type] ?? 2) : 2,
        color: main ? sessionType(main.type, main.sport_type).hex : null,
        pause: d.state === 'pause',
    };
}));

const stats = computed(() => {
    const out = [{ value: (props.week?.run_km ?? 0).toLocaleString('de-DE', { maximumFractionDigits: 1 }), label: 'km' }];
    if (done.value) {
        out.push({ value: hours.value, label: 'Stunden' });
        if (items.value.length) out.push({ value: `${Math.round(done.value / items.value.length * 100)} %`, label: 'Plantreue' });
    } else if (props.week?.planned_km) {
        out[0] = { value: props.week.planned_km.toLocaleString('de-DE', { maximumFractionDigits: 1 }), label: 'km geplant' };
    }
    return out;
});

const footer = computed(() => {
    const r = props.race;
    if (!r || r.open || !r.name || r.days == null) return null;
    return `${r.name} · noch ${r.days} ${r.days === 1 ? 'Tag' : 'Tage'}`;
});

const blob = ref(null);
const preview = ref(null);
const busy = ref(false);
const note = ref(null);

async function render() {
    if (!props.show || !props.week) return;
    busy.value = true;
    note.value = null;
    try {
        const b = await drawWeekStory({
            mode: done.value ? 'review' : 'preview',
            eyebrow: props.context ?? 'Meine Woche',
            headline: headline.value,
            days: days.value,
            stats: stats.value,
            footer: footer.value,
            bold: storyBold.value,
        });
        if (preview.value) URL.revokeObjectURL(preview.value);
        blob.value = b;
        preview.value = URL.createObjectURL(b);
    } catch {
        note.value = 'Das Bild konnte nicht erstellt werden.';
    } finally {
        busy.value = false;
    }
}

watch(() => props.show, render, { immediate: true });
onBeforeUnmount(() => { if (preview.value) URL.revokeObjectURL(preview.value); });

async function share() {
    if (!blob.value) return;
    const how = await shareStory(blob.value, 'zone3-woche.png');
    if (how === 'downloaded') note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

async function save() {
    if (!blob.value) return;
    if (isNativeApp()) return share();
    downloadBlob(blob.value, 'zone3-woche.png');
    note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}
</script>

<template>
    <AppSheet :show="show" tall title="Deine Woche" @close="emit('close')">
        <div class="flex flex-col items-center" data-testid="week-share">
            <div class="relative aspect-[9/16] w-[228px] overflow-hidden rounded-[16px] bg-[#0B0B0F]">
                <img v-if="preview" :src="preview" alt="Vorschau des Story-Bilds deiner Woche" class="h-full w-full object-cover" />
                <div v-if="busy" class="absolute inset-0 flex items-center justify-center">
                    <ZoneSpinner class="h-6 w-6 text-white" />
                </div>
            </div>
            <p class="mt-3 max-w-xs text-center text-[13px] leading-snug text-ink-3">Ohne Tempo, Puls und Gründe. Nur was du geplant und geschafft hast.</p>
        </div>
        <p v-if="note" class="mt-3 text-[13px] text-ink-2">{{ note }}</p>
        <div class="mt-5 flex gap-2.5">
            <AppButton class="flex-1" variant="secondary" :disabled="!blob || busy" @click="save">Sichern</AppButton>
            <AppButton class="flex-1" :disabled="!blob || busy" @click="share">Teilen</AppButton>
        </div>
    </AppSheet>
</template>
