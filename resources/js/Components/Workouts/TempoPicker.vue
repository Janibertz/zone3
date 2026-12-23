<script setup>
/**
 * Tempo-Wahl eines Abschnitts im Builder (Mockup „Workouts überarbeiten“,
 * Jan 08.12.2026): Zone · Renntempo · An der Schwelle. Schreibt direkt in
 * den Abschnitt (`pace_mode`, `pace_zone`, `race`, `threshold_offset`) und
 * hält `pace_zone` passend, damit Zeile, Band und Profil die richtige Farbe
 * zeigen. Das Tempo rechnet der Server; hier steht nur, was es heute wäre.
 */
import { computed } from 'vue';
import { pace } from '@/Composables/useFormat';
import { RACES, OFFSET_MIN, OFFSET_MAX, tempoMode, tempoZone, tempoSeconds, offsetLabel } from '@/Composables/useWorkoutTempo';

const props = defineProps({
    item:  { type: Object, required: true },
    tempo: { type: Object, default: () => ({}) },
    // Wiederholungsschritte tragen „keine Zone“ als eigene Wahl.
    allowNone: { type: Boolean, default: true },
});

const MODES = [
    { id: 'zone',      label: 'Zone' },
    { id: 'race',      label: 'Renntempo' },
    { id: 'threshold', label: 'Schwelle ±' },
];

const mode = computed(() => tempoMode(props.item));
const hasForm = computed(() => !!props.tempo?.threshold);

function sync() {
    if (mode.value !== 'zone') props.item.pace_zone = tempoZone(props.item);
}

function setMode(id) {
    const it = props.item;
    if (id === mode.value) return;
    if (id === 'zone') {
        it.pace_mode = 'zone';
        it.pace_zone = tempoZone(it) || 4;
        delete it.race;
        delete it.threshold_offset;
        return;
    }
    it.pace_mode = id;
    if (id === 'race') {
        it.race ??= '10k';
        delete it.threshold_offset;
    } else {
        it.threshold_offset ??= 0;
        delete it.race;
    }
    sync();
}

function setZone(z) { props.item.pace_zone = z; }
function setRace(id) { props.item.race = id; sync(); }
function step(delta) {
    const next = Math.max(OFFSET_MIN, Math.min(OFFSET_MAX, Number(props.item.threshold_offset ?? 0) + delta));
    props.item.threshold_offset = next;
    sync();
}

const today = computed(() => {
    const sec = tempoSeconds(props.item, props.tempo);
    return sec ? pace(sec) : null;
});

const others = computed(() => {
    if (!hasForm.value) return [];
    const t = props.tempo;
    const rows = [4, 5].map(z => ({ label: `Zone ${z}`, value: pace(t.zones?.[z]) }));
    for (const r of RACES) rows.push({ label: r.short, value: pace(t.races?.[r.id]) });
    return rows.filter(r => r.value);
});

const offset = computed(() => Number(props.item.threshold_offset ?? 0));
</script>

<template>
    <div class="min-w-0 space-y-3">
        <p class="text-[13px] font-semibold text-ink-3">Tempo</p>
        <div class="flex rounded-[9px] bg-surface-2 p-0.5" role="tablist" aria-label="Tempo">
            <button v-for="m in MODES" :key="m.id" type="button" role="tab" :aria-selected="mode === m.id"
                class="h-8 flex-1 whitespace-nowrap rounded-[7px] px-1 text-[14px] transition-colors"
                :class="mode === m.id ? 'bg-surface font-semibold text-ink shadow-sm' : 'text-ink-2'"
                @click="setMode(m.id)">{{ m.label }}</button>
        </div>

        <!-- Zone -->
        <div v-if="mode === 'zone'" class="flex flex-wrap gap-1.5">
            <button v-if="allowNone" type="button" class="h-9 rounded-full px-3 text-[14px]"
                :class="Number(item.pace_zone ?? 0) === 0 ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink'"
                @click="setZone(0)">keine</button>
            <button v-for="z in [1, 2, 3, 4, 5]" :key="z" type="button" class="h-9 min-w-[44px] rounded-full px-3 text-[14px] tabular-nums"
                :class="Number(item.pace_zone) === z ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink'"
                @click="setZone(z)">Zone {{ z }}</button>
        </div>

        <!-- Renntempo -->
        <div v-else-if="mode === 'race'" class="grid grid-cols-2 gap-1.5">
            <button v-for="r in RACES" :key="r.id" type="button" class="flex h-11 min-w-0 items-center justify-between gap-2 rounded-field px-3 text-[14px]"
                :class="item.race === r.id ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink'"
                @click="setRace(r.id)">
                <span class="truncate">{{ r.short }}</span>
                <span v-if="tempo?.races?.[r.id]" class="tabular-nums opacity-80">{{ pace(tempo.races[r.id]) }}</span>
            </button>
        </div>

        <!-- Schwelle ± -->
        <div v-else class="flex items-center justify-between">
            <span class="text-[15px] text-ink">Schwelle</span>
            <div class="flex items-center gap-2.5">
                <button type="button" aria-label="5 Sekunden schneller" class="h-9 w-11 rounded-[9px] bg-surface-2 text-[20px] text-accent disabled:opacity-30"
                    :disabled="offset <= OFFSET_MIN" @click="step(-5)">−</button>
                <span class="min-w-[72px] text-center font-rounded text-[22px] font-extrabold tabular-nums text-ink">{{ offsetLabel(offset) }}</span>
                <button type="button" aria-label="5 Sekunden langsamer" class="h-9 w-11 rounded-[9px] bg-surface-2 text-[20px] text-accent disabled:opacity-30"
                    :disabled="offset >= OFFSET_MAX" @click="step(5)">+</button>
            </div>
        </div>

        <p v-if="hasForm && today && (mode !== 'zone' || Number(item.pace_zone ?? 0) > 0)"
            class="rounded-[10px] bg-surface-2 px-3 py-2.5 text-[14px] leading-5 text-ink-2">
            Heute <b class="text-ink">{{ today }} /km</b> (Schwelle {{ pace(tempo.threshold) }}).
            <template v-if="mode === 'threshold'">Wird deine Schwelle schneller oder langsamer, wandert dieses Tempo mit.</template>
            <template v-else-if="mode === 'race'">Aus deiner heutigen Form, nicht aus deiner Zielzeit. Es wandert mit deiner Form.</template>
            <template v-else>Wandert mit deiner Form.</template>
        </p>
        <p v-else-if="!hasForm" class="text-[13px] leading-5 text-ink-3">
            Sobald Zone3 deine Schwelle kennt, steht hier dein Tempo.
        </p>

        <template v-if="others.length && mode !== 'zone'">
            <p class="text-[13px] font-semibold text-ink-3">So sähen die anderen Wahlen aus</p>
            <div class="grid grid-cols-2 gap-1.5 text-[13px] text-ink-2">
                <span v-for="o in others" :key="o.label" class="whitespace-nowrap">{{ o.label }} · {{ o.value }} /km</span>
            </div>
        </template>
    </div>
</template>
