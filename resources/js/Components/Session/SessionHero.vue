<script setup>
/**
 * Kopf der Einheit-Details (Mockup „Zone3 Einheit-Details neu“, von Jan
 * abgenommen 20.12.2026): eine Farbfläche im Typ der Einheit mit Zone,
 * Titel, drei großen Zahlen und dem Höhenprofil. Planseite und das Blatt
 * von Heute/Kalender zeigen denselben Kopf, für jede Art Einheit.
 *
 * Kein Text darf aus der Fläche laufen (Jan): Titel brechen um, Chips
 * kürzen, die Zahlen rutschen bei schmalem Bildschirm in die nächste Zeile.
 */
import { computed } from 'vue';
import { fmtNum } from '@/Composables/useFormat';
import { paceValue, sessionType, stepProfile, swimSummary, withDayPart, zoneSpan } from '@/Composables/useSessionTypes';

const props = defineProps({
    session: { type: Object, required: true },
    steps: { type: Array, default: null },
    /** Zustand neben dem Typ, z. B. „Verpasst“ oder „Eingeplant“. */
    badge: { type: String, default: null },
});

const STRENGTH = ['strength', 'core', 'mobility'];
const BIKE = ['Ride', 'VirtualRide', 'GravelRide', 'MountainBikeRide', 'EBikeRide'];

const isStrength = computed(() => STRENGTH.includes(props.session.type));
const isSwim = computed(() => props.session.sport_type === 'Swim');
const isBike = computed(() => BIKE.includes(props.session.sport_type));

/** Eine Farbe je Typ, kräftig genug für weiße Schrift (Kontrast ≥ 4,5:1). */
const color = computed(() => {
    const t = props.session.type;
    if (isSwim.value) return '#0A5EB0';
    if (isBike.value) return '#0E7C86';
    if (STRENGTH.includes(t)) return '#48484A';
    return {
        long_run: '#5856D6', back_to_back_long: '#5856D6', time_on_feet: '#5856D6',
        tempo_run: '#C45C00',
        interval: '#D70015',
        easy_run: '#248A3D', progressive_run: '#248A3D', night_run: '#248A3D',
        race_prep: '#0071E3', test_run: '#0071E3', yard_simulation: '#0071E3',
        rest: '#636366',
    }[t] ?? '#0071E3';
});

const chip = computed(() => {
    const s = props.session;
    const zone = isStrength.value ? null : zoneSpan(s, props.steps);
    return withDayPart(s.sport_label || sessionType(s.type).label, s) + (zone ? ` · Zone ${zone}` : '');
});

/** Die Pace des härtesten Abschnitts, sonst die der Einheit. */
const pace = computed(() => {
    const s = props.session;
    if (s.status !== 'completed') {
        const work = (props.steps ?? [])
            .filter((x) => x.type === 'work' && paceValue(x.pace_target))
            .sort((a, b) => (Number(b.zone) || 0) - (Number(a.zone) || 0))[0];
        if (work) return paceValue(work.pace_target);
    }
    return paceValue(s.pace_target);
});

const numbers = computed(() => {
    const s = props.session;
    const out = [];
    if (s.type === 'rest') return out;
    if (isStrength.value) {
        const ex = s.exercises ?? [];
        if (s.duration_min) out.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
        if (ex.length) {
            out.push({ label: 'Übungen', value: String(ex.length) });
            out.push({ label: 'Sätze', value: String(ex.reduce((n, e) => n + (Number(e.sets) || 0), 0)) });
        }
        return out;
    }
    const swim = s.status !== 'completed' ? swimSummary(props.steps) : null;
    if (swim) {
        out.push({ label: 'Strecke', value: fmtNum(swim.meters, 0), unit: 'm' });
        if (s.duration_min) out.push({ label: 'Dauer', value: `~${s.duration_min}`, unit: 'min' });
        if (swim.pace) out.push({ label: 'Tempo /100 m', value: swim.pace });
        return out;
    }
    if (s.distance_km && !isBike.value) out.push({ label: 'Distanz', value: fmtNum(s.distance_km), unit: 'km' });
    if (s.duration_min) out.push({ label: 'Dauer', value: String(s.duration_min), unit: 'min' });
    if (pace.value && !isBike.value && !isSwim.value) out.push({ label: 'Pace /km', value: pace.value, small: pace.value.length > 5 });
    return out;
});

const bars = computed(() => (isStrength.value ? [] : stepProfile(props.steps ?? [])));
</script>

<template>
    <div class="relative isolate overflow-hidden rounded-[30px] px-5 pb-[18px] pt-5 text-white" :style="{ background: color }">
        <svg class="pointer-events-none absolute inset-0 -z-10 h-full w-full opacity-[.18]" viewBox="0 0 300 200" preserveAspectRatio="none" aria-hidden="true">
            <path d="M-20 160 C 60 60, 140 220, 320 40" stroke="#fff" stroke-width="40" fill="none" stroke-linecap="round" />
        </svg>

        <div class="flex flex-wrap items-center gap-1.5">
            <span class="max-w-full truncate rounded-[20px] bg-white/20 px-[11px] py-[5px] text-[13px] font-extrabold">{{ chip }}</span>
            <span v-if="badge" class="max-w-full truncate rounded-[20px] bg-black/25 px-[11px] py-[5px] text-[13px] font-extrabold">{{ badge }}</span>
        </div>

        <h2 class="mb-4 mt-3 hyphens-auto break-words text-[30px] font-black leading-[1.04] tracking-[-0.04em] sm:text-[34px]" lang="de">
            {{ session.title }}
        </h2>

        <div v-if="numbers.length" class="flex flex-wrap gap-x-[18px] gap-y-3">
            <div v-for="n in numbers" :key="n.label" class="min-w-0 whitespace-nowrap">
                <p class="text-[12px] font-bold opacity-80">{{ n.label }}</p>
                <p class="font-rounded font-black tabular-nums"
                    :class="n.small ? 'text-[22px] leading-[34px] tracking-[-0.03em] sm:text-[23px]' : 'text-[30px] leading-[34px] tracking-[-0.045em] sm:text-[34px]'">{{ n.value }}<span
                    v-if="n.unit" class="ml-[3px] text-[14px] font-bold tracking-normal opacity-75">{{ n.unit }}</span></p>
            </div>
        </div>

        <div v-if="bars.length" class="mt-[18px] flex h-[58px] items-end" :style="{ gap: bars.length > 30 ? '1px' : '3px' }" aria-hidden="true">
            <i v-for="(b, i) in bars" :key="i" class="block min-w-px rounded-b-[3px] rounded-t-[7px]"
                :style="{ flex: b.flex, height: `${b.height * 100}%`, background: b.zone <= 2 ? 'rgb(255 255 255 / .45)' : 'rgb(255 255 255 / .85)' }" />
        </div>
    </div>
</template>
