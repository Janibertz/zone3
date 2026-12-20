<script setup>
/**
 * Verpflegung in den Details einer Einheit (Mockup „Zone3 Verpflegung“,
 * Bildschirme „Details lang“ und „Hitze“, von Jan abgenommen 20.12.2026).
 * Was dasteht, entscheidet der Server (`App\Services\Nutrition\Fueling`);
 * die Karte zeichnet nur. Ohne Verpflegung steht nichts da.
 */
import { ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    sessionId: { type: Number, default: null },
});

const fueling = ref(null);
let asked = 0;

async function load(id) {
    fueling.value = null;
    if (!id) return;
    const mine = ++asked;
    try {
        const { data } = await axios.get(route('training-sessions.fueling', id));
        if (mine === asked) fueling.value = data.fueling ?? null;
    } catch {
        // Ohne Antwort keine Karte: die Verpflegung ist ein Hinweis, kein Muss.
    }
}

watch(() => props.sessionId, load, { immediate: true });
</script>

<template>
    <section v-if="fueling" aria-label="Verpflegung" class="flex flex-col gap-3 sm:max-w-lg">

        <!-- Heiß: rote Fläche mit Temperatur und Trinkmenge -->
        <div v-if="fueling.kind === 'heat'" class="relative overflow-hidden rounded-[26px] bg-[#B3261E] p-5 text-white">
            <svg width="220" height="120" viewBox="0 0 220 120" class="pointer-events-none absolute -right-5 -top-1.5 opacity-[.22]" aria-hidden="true">
                <path d="M0 30 Q 27 10 55 30 T 110 30 T 165 30 T 220 30M0 60 Q 27 40 55 60 T 110 60 T 165 60 T 220 60M0 90 Q 27 70 55 90 T 110 90 T 165 90 T 220 90" fill="none" stroke="#fff" stroke-width="8" stroke-linecap="round" />
            </svg>
            <p class="relative text-[13px] font-extrabold uppercase tracking-[.08em]">{{ fueling.label }}</p>
            <p v-if="fueling.temp !== null" class="relative mt-1.5 font-rounded text-[64px] font-black leading-none tracking-[-0.05em]">{{ fueling.temp }}°</p>
            <div class="relative mt-3.5 flex flex-col gap-2">
                <p class="text-[26px] font-black tracking-[-0.03em]">{{ fueling.drink }}<span class="text-[15px] font-semibold"> pro Stunde</span></p>
                <p class="text-[15px] leading-[1.4]">{{ fueling.text }}</p>
                <p class="text-[13px] opacity-85">{{ fueling.source }}</p>
            </div>
        </div>

        <!-- Kohlenhydrate klein unter der Hitze-Karte -->
        <div v-if="fueling.kind === 'heat'" class="flex items-center gap-3 rounded-[22px] bg-[#C2410C] px-[18px] py-4 text-white">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" class="shrink-0" aria-hidden="true"><path d="M8 3h8M9 3v3l-3 4v10a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V10l-3-4V3" /><path d="M6 13h12" /></svg>
            <div>
                <p class="font-rounded text-[24px] font-black tracking-[-0.03em]">{{ fueling.carbs.amount }}</p>
                <p class="text-[14px] font-semibold">{{ fueling.carbs.text }}</p>
                <p v-if="fueling.carbs.more" class="mt-0.5 text-[13px] opacity-90">{{ fueling.carbs.more }}</p>
            </div>
        </div>

        <!-- Die orange Verpflegungskarte -->
        <div v-if="fueling.kind === 'carbs' || fueling.kind === 'swim'" class="flex flex-col gap-3.5 rounded-[26px] bg-[#C2410C] p-5 text-white">
            <p class="flex items-center gap-2 text-[13px] font-extrabold uppercase tracking-[.08em]">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8M9 3v3l-3 4v10a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V10l-3-4V3" /><path d="M6 13h12" /></svg>
                Verpflegung
            </p>
            <div v-if="fueling.kind === 'carbs'">
                <p class="font-rounded text-[52px] font-black leading-none tracking-[-0.045em]">{{ fueling.carbs.amount }}</p>
                <p class="mt-1 text-[17px] font-semibold">{{ fueling.carbs.text }}</p>
                <p v-if="fueling.carbs.more" class="mt-1 text-[15px] opacity-90">{{ fueling.carbs.more }}</p>
            </div>
            <div v-if="fueling.kind === 'carbs' && fueling.chips.length" class="flex flex-wrap gap-2">
                <span v-for="chip in fueling.chips" :key="chip"
                    class="rounded-[20px] bg-white px-3 py-[7px] text-[14px] font-bold text-[#9A3412]">{{ chip }}</span>
            </div>
            <div v-if="fueling.kind === 'swim'">
                <p class="text-[34px] font-black leading-none tracking-[-0.04em]">{{ fueling.headline }}</p>
                <p class="mt-1.5 text-[17px] font-semibold">{{ fueling.text }}</p>
            </div>
        </div>

        <!-- Kurz und heiß: nur ein Satz -->
        <div v-if="fueling.kind === 'heat_short'" class="flex flex-col gap-1.5 rounded-[22px] bg-surface-2 p-4">
            <p class="text-[13px] font-extrabold uppercase tracking-[.06em] text-ink-3">
                {{ fueling.label }}<template v-if="fueling.temp !== null"> · {{ fueling.temp }}°</template>
            </p>
            <p class="text-[17px] font-bold text-ink">{{ fueling.text }}</p>
            <p class="text-[14px] text-ink-3">{{ fueling.note }}</p>
        </div>
    </section>
</template>
