<script setup>
/**
 * Verpflegung in den Details einer Einheit. Seit dem Mockup „Zone3
 * Einheit-Details neu“ (Jan, 20.12.2026) eine Zeile unter dem Ablauf, die
 * auf Tipp aufklappt; zu beim Öffnen, auch an heißen Tagen. Zu steht die
 * Kernaussage, auf die Menge groß und die Hinweise als Kärtchen.
 *
 * Was dasteht, entscheidet der Server (`App\Services\Nutrition\Fueling`);
 * die Zeile zeichnet nur. Ohne Verpflegung steht nichts da.
 */
import { computed, ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps({
    sessionId: { type: Number, default: null },
});

const fueling = ref(null);
const open = ref(false);
let asked = 0;

async function load(id) {
    fueling.value = null;
    open.value = false;
    if (!id) return;
    const mine = ++asked;
    try {
        const { data } = await axios.get(route('training-sessions.fueling', id));
        if (mine === asked) fueling.value = data.fueling ?? null;
    } catch {
        // Ohne Antwort keine Zeile: die Verpflegung ist ein Hinweis, kein Muss.
    }
}

watch(() => props.sessionId, load, { immediate: true });

const hot = computed(() => ['heat', 'heat_short'].includes(fueling.value?.kind));
const title = computed(() => {
    const f = fueling.value;
    if (!hot.value) return 'Verpflegung';
    return f.temp != null ? `${f.label}\u00A0·\u00A0${f.temp}°` : f.label;
});
// Vue streicht Leerzeichen zwischen Template-Teilen; der Satz entsteht hier.
const heatCarbsText = computed(() => ['Ab Minute 45.', fueling.value?.carbs?.more].filter(Boolean).join(' '));
const panelId = computed(() => `fueling-${props.sessionId}`);
</script>

<template>
    <section v-if="fueling" aria-label="Verpflegung" class="overflow-hidden rounded-[20px] bg-surface-2">
        <button type="button" class="block w-full text-left focus-visible:outline focus-visible:outline-[3px] focus-visible:-outline-offset-[3px] focus-visible:outline-accent"
            :aria-expanded="open" :aria-controls="panelId" @click="open = !open">
            <div class="grid min-h-[64px] grid-cols-[40px_minmax(0,1fr)_18px] items-center gap-3 px-3.5 py-3">
                <span class="grid h-10 w-10 place-items-center rounded-[14px] text-white" :class="hot ? 'bg-[#B3261E]' : 'bg-[#C2410C]'">
                    <svg v-if="hot" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4" /><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></svg>
                    <svg v-else width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3h8M9 3v3l-3 4v10a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V10l-3-4V3" /><path d="M6 13h12" /></svg>
                </span>
                <span class="min-w-0">
                    <span class="block break-words text-[16px] font-extrabold leading-tight text-ink">{{ title }}</span>
                    <span class="mt-0.5 block break-words text-[14px] leading-[1.3] text-ink-2">
                        <template v-if="fueling.kind === 'carbs'"><em :class="hot ? 'fuel-em fuel-em-hot' : 'fuel-em'">{{ fueling.carbs.amount }}</em> Kohlenhydrate pro Stunde</template>
                        <template v-else-if="fueling.kind === 'heat'"><em :class="hot ? 'fuel-em fuel-em-hot' : 'fuel-em'">{{ fueling.drink }}</em> trinken, <em :class="hot ? 'fuel-em fuel-em-hot' : 'fuel-em'">{{ fueling.carbs.amount }}</em> pro Stunde</template>
                        <template v-else-if="fueling.kind === 'heat_short'">Etwas zu trinken mitnehmen, mit <em :class="hot ? 'fuel-em fuel-em-hot' : 'fuel-em'">Elektrolyten</em></template>
                        <template v-else-if="fueling.kind === 'swim'"><em :class="hot ? 'fuel-em fuel-em-hot' : 'fuel-em'">Vorher essen</em>, im Wasser nichts</template>
                    </span>
                </span>
                <svg class="text-ink-3 transition-transform duration-200 ease-in-out-strong motion-reduce:transition-none" :class="{ 'rotate-180': open }"
                    width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6" /></svg>
            </div>
        </button>

        <div v-if="open" :id="panelId" class="flex flex-col gap-2.5 pb-4 pl-3.5 pr-3.5 min-[360px]:pl-[66px]">
            <template v-if="fueling.kind === 'carbs'">
                <p class="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
                    <span class="whitespace-nowrap font-rounded text-[40px] font-black leading-none tracking-[-0.045em] text-ink">{{ fueling.carbs.amount }}</span>
                    <span class="whitespace-nowrap text-[15px] font-bold text-ink-2">pro Stunde</span>
                </p>
                <p class="text-[15px] text-ink-2">{{ fueling.carbs.text }}</p>
                <p v-if="fueling.carbs.more" class="text-[15px] text-ink-2">{{ fueling.carbs.more }}</p>
            </template>

            <template v-else-if="fueling.kind === 'heat'">
                <div class="rounded-2xl bg-[#B3261E] px-3.5 py-3 text-white">
                    <p class="flex flex-wrap items-baseline gap-x-1.5"><span class="whitespace-nowrap font-rounded text-[26px] font-black tracking-[-0.03em]">{{ fueling.drink }}</span><span class="whitespace-nowrap">pro Stunde</span></p>
                    <p class="mt-0.5 text-[15px] opacity-95">{{ fueling.text }}</p>
                </div>
                <p class="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
                    <span class="whitespace-nowrap font-rounded text-[40px] font-black leading-none tracking-[-0.045em] text-ink">{{ fueling.carbs.amount }}</span>
                    <span class="text-[15px] font-bold text-ink-2">Kohlenhydrate pro&nbsp;Stunde</span>
                </p>
                <p class="text-[15px] text-ink-2">{{ heatCarbsText }}</p>
            </template>

            <template v-else-if="fueling.kind === 'heat_short'">
                <p class="text-[15px] text-ink-2">{{ fueling.text }}</p>
                <p class="text-[15px] text-ink-2">{{ fueling.note }}</p>
            </template>

            <template v-else-if="fueling.kind === 'swim'">
                <p class="text-[15px] text-ink-2">{{ fueling.text }}</p>
            </template>

            <div v-if="fueling.chips?.length" class="flex flex-wrap gap-1.5">
                <span v-for="chip in fueling.chips" :key="chip"
                    class="max-w-full break-words rounded-[14px] bg-surface-3 px-2.5 py-1.5 text-[13px] font-bold leading-snug text-ink">{{ chip }}</span>
            </div>

            <p v-if="fueling.kind === 'heat' && fueling.source" class="text-[13px] text-ink-3">{{ fueling.source }}</p>
        </div>
    </section>
</template>

<style scoped>
.fuel-em { font-style: normal; white-space: nowrap; font-weight: 800; color: #C2410C; }
:global(.dark) .fuel-em { color: #F07A3E; }
.fuel-em-hot { color: #B3261E; }
:global(.dark) .fuel-em-hot { color: #FF6B5E; }
</style>
