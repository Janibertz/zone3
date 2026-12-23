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
import { heroParts } from '@/Composables/useSessionHero';

const props = defineProps({
    session: { type: Object, required: true },
    steps: { type: Array, default: null },
    /** Zustand neben dem Typ, z. B. „Verpasst“ oder „Eingeplant“. */
    badge: { type: String, default: null },
});

const parts = computed(() => heroParts(props.session, props.steps));
const color = computed(() => parts.value.color);
const ink = computed(() => parts.value.ink);
const dark = computed(() => parts.value.ink !== '#FFFFFF');
const chip = computed(() => parts.value.chip);
const numbers = computed(() => parts.value.numbers);
const bars = computed(() => parts.value.bars);
</script>

<template>
    <div class="relative isolate overflow-hidden rounded-[30px] px-5 pb-[18px] pt-5" :style="{ background: color, color: ink }">
        <svg class="pointer-events-none absolute inset-0 -z-10 h-full w-full opacity-[.22]" viewBox="0 0 300 200" preserveAspectRatio="none" aria-hidden="true">
            <path d="M-20 160 C 60 60, 140 220, 320 40" stroke="#fff" stroke-width="40" fill="none" stroke-linecap="round" />
        </svg>

        <div class="flex flex-wrap items-center gap-1.5">
            <span class="max-w-full truncate rounded-[20px] px-[11px] py-[5px] text-[13px] font-extrabold" :class="dark ? 'bg-black/[.12]' : 'bg-white/20'">{{ chip }}</span>
            <span v-if="badge" class="max-w-full truncate rounded-[20px] bg-black/80 px-[11px] py-[5px] text-[13px] font-extrabold text-white">{{ badge }}</span>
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
                :style="{ flex: b.flex, height: `${b.height * 100}%`, background: dark ? (b.zone <= 2 ? 'rgb(11 11 18 / .32)' : 'rgb(11 11 18 / .82)') : (b.zone <= 2 ? 'rgb(255 255 255 / .45)' : 'rgb(255 255 255 / .85)') }" />
        </div>
    </div>
</template>
