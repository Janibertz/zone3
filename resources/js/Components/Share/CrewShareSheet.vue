<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { shareStory } from '@/Composables/useStoryImage';
import { usePreview } from '@/Composables/usePreview';
import { drawCrewStory, downloadBlob } from '@/Composables/useSessionStory';
import { isNativeApp } from '@/Composables/useNativeApp';

// Mutige Farben im Bild nur in der Vorschau (Jan, 23.12.2026).
const storyBold = usePreview();

/**
 * Das Wochenziel der Crew als Story-Bild (Idee C, Konzept „Einheiten teilen“).
 * Nur Name, Anteil, Ziel und Zahl der Mitglieder; keine Namen, keine Gründe.
 */
const props = defineProps({
    show:  { type: Boolean, default: false },
    name:  { type: String, required: true },
    /** `Crews::page()['week']` */
    week:  { type: Object, required: true },
    members: { type: Number, default: 0 },
    range: { type: String, default: '' },
});
const emit = defineEmits(['close']);

const blob = ref(null);
const preview = ref(null);
const busy = ref(false);
const note = ref(null);
const file = 'zone3-crew.png';

async function render() {
    if (!props.show || props.week.pct === null) return;
    busy.value = true;
    note.value = null;
    try {
        const b = await drawCrewStory({
            name: props.name,
            pct: props.week.pct,
            target: props.week.target,
            reached: !!props.week.reached,
            members: props.members,
            week: props.range ? `Woche vom ${props.range}` : 'Diese Woche',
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
    const how = await shareStory(blob.value, file);
    if (how === 'downloaded') note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

async function save() {
    if (!blob.value) return;
    if (isNativeApp()) return share();
    downloadBlob(blob.value, file);
    note.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}
</script>

<template>
    <AppSheet :show="show" tall title="Euer Wochenziel" @close="emit('close')">
        <div class="flex flex-col items-center" data-testid="crew-share">
            <div class="relative aspect-[9/16] w-[228px] overflow-hidden rounded-[16px] bg-[#0B0B0F]">
                <img v-if="preview" :src="preview" alt="Vorschau des Story-Bilds eurer Crew" class="h-full w-full object-cover" />
                <div v-if="busy" class="absolute inset-0 flex items-center justify-center">
                    <ZoneSpinner class="h-6 w-6 text-white" />
                </div>
            </div>
            <p class="mt-3 max-w-xs text-center text-[13px] leading-snug text-ink-3">Nur der Name der Crew und euer Anteil. Keine Namen, keine Gründe.</p>
        </div>
        <p v-if="note" class="mt-3 text-[13px] text-ink-2">{{ note }}</p>
        <div class="mt-5 flex gap-2.5">
            <AppButton class="flex-1" variant="secondary" :disabled="!blob || busy" @click="save">Sichern</AppButton>
            <AppButton class="flex-1" :disabled="!blob || busy" @click="share">Teilen</AppButton>
        </div>
    </AppSheet>
</template>
