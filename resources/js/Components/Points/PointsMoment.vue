<script setup>
/**
 * Punkte nach der Einheit (Paket P1, Mockup Board 1). Vollbild auf Heute,
 * einmal je Einheit; Schließen merkt es sich (`points.seen`). Statt Shop und
 * Avatar-Knöpfen steht in P1 die Stufe da: den Shop gibt es noch nicht.
 */
import { computed, onMounted, onBeforeUnmount } from 'vue';
import { router } from '@inertiajs/vue3';
import { sessionType } from '@/Composables/useSessionTypes';
import { fmtNum, clock } from '@/Composables/useFormat';
import AvatarFigure from '@/Components/Points/AvatarFigure.vue';

const props = defineProps({ card: { type: Object, required: true } });
const emit = defineEmits(['close']);

const kind = computed(() => sessionType(props.card.type, props.card.sport_type));
const color = computed(() => (kind.value.hex === '#2A2A35' ? '#2BD67B' : kind.value.hex));
const label = computed(() => (props.card.unplanned ? 'ERLEDIGT · OHNE PLAN' : `ERLEDIGT · ${(props.card.sport_label || kind.value.label).toUpperCase()}`));

const numbers = computed(() => {
    const c = props.card;
    const parts = [];
    const swim = c.activity_type === 'Swim';
    if (c.distance_m) parts.push(swim ? `${fmtNum(c.distance_m, 0)} m` : `${fmtNum(c.distance_m / 1000)} km`);
    if (c.seconds) parts.push(clock(c.seconds));
    const run = ['Run', 'TrailRun', 'VirtualRun'].includes(c.activity_type);
    if (run && c.distance_m && c.seconds) parts.push(`${clock(Math.round(c.seconds / (c.distance_m / 1000)))} /km`);
    return parts.join(' · ');
});

const bars = computed(() => props.card.week?.bars ?? []);
const summary = computed(() => props.card.summary ?? {});

function toRules() {
    emit('close');
    router.visit(route('more.points'));
}

function onKey(e) { if (e.key === 'Escape') emit('close'); }
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-[80] overflow-y-auto bg-[#0B0B12] text-white" role="dialog" aria-modal="true"
            aria-label="Punkte für deine Einheit" data-points-moment>
            <div class="relative mx-auto flex min-h-full max-w-[480px] flex-col">
                <svg aria-hidden="true" viewBox="0 0 390 420" preserveAspectRatio="none" class="absolute left-0 top-0 h-[420px] w-full">
                    <path d="M-20 300C80 220 150 340 240 250S380 160 420 200V-10H-20z" :fill="color" />
                    <path d="M-20 240c90-60 170 40 250-30s140-70 190-40" stroke="#0B0B12" stroke-opacity=".18" stroke-width="10" fill="none" />
                    <path d="M-20 190c90-60 170 40 250-30s140-70 190-40" stroke="#0B0B12" stroke-opacity=".12" stroke-width="10" fill="none" />
                </svg>

                <button type="button" aria-label="Schließen" @click="emit('close')"
                    class="absolute right-4 z-10 flex h-11 w-11 items-center justify-center rounded-full bg-[#0B0B12]/20 text-[#0B0B12] transition active:scale-95"
                    style="top: max(14px, env(safe-area-inset-top))">
                    <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>

                <div class="relative flex flex-col gap-1 px-[22px] text-[#0B0B12]" style="padding-top: max(58px, calc(env(safe-area-inset-top) + 40px))">
                    <div class="text-[13px] font-extrabold tracking-[.02em]">{{ label }}</div>
                    <div lang="de" class="hyphens-auto pr-12 text-[26px] font-black leading-[1.05] tracking-[-.03em]">{{ card.title }}</div>
                    <div v-if="numbers" class="text-[15px] font-semibold">{{ numbers }}</div>
                </div>

                <div class="relative flex h-[236px] items-end justify-between pl-[22px] pr-[10px] pt-1.5">
                    <div class="pts-pop mb-[34px] rounded-[26px] bg-[#C6F432] px-5 pb-4 pt-3.5 text-[#0B0B12] shadow-[0_0_0_4px_#0B0B12]" style="transform: rotate(-3deg)">
                        <div class="font-rounded text-[72px] font-black leading-[.9] tracking-[-.05em]" data-points-total>+{{ card.points }}</div>
                        <div class="mt-1 text-[15px] font-extrabold">Punkte</div>
                    </div>
                    <AvatarFigure class="h-[230px] w-[164px] shrink-0" v-bind="card.avatar ?? { cap: '#0B0B12' }" />
                </div>

                <div class="pts-rise relative mx-4 mt-1.5 rounded-3xl bg-[#1C1C26] px-[18px] py-1.5" style="animation-delay: .1s">
                    <div v-for="(row, i) in card.rows" :key="i"
                        class="flex items-center justify-between gap-3 py-3" :class="i < card.rows.length - 1 ? 'border-b border-[#2A2A35]' : ''">
                        <div class="min-w-0">
                            <div class="text-base font-semibold">{{ row.title }}</div>
                            <div v-if="row.detail" class="truncate text-[13px] text-[#A8A8B8]">{{ row.detail }}</div>
                        </div>
                        <div class="font-rounded shrink-0 text-[17px] font-black text-[#C6F432]">+{{ row.points }}</div>
                    </div>
                </div>

                <div v-if="card.week && card.week.total >= 2" class="pts-rise relative mx-4 mt-3 flex flex-col gap-2.5 rounded-3xl bg-[#1C1C26] px-[18px] py-4" style="animation-delay: .2s">
                    <div class="flex items-baseline justify-between gap-3">
                        <div class="text-[15px] font-extrabold">Woche: {{ card.week.done }} von {{ card.week.total }} Einheiten</div>
                        <div class="shrink-0 text-[13px]" :class="card.week.earned ? 'font-extrabold text-[#C6F432]' : 'text-[#A8A8B8]'">Bonus +{{ card.week.bonus }}</div>
                    </div>
                    <div class="grid gap-1.5" :style="{ gridTemplateColumns: `repeat(${Math.max(bars.length, 1)}, minmax(0, 1fr))` }">
                        <div v-for="(bar, i) in bars" :key="i" class="h-2.5 rounded-[5px]"
                            :style="{ background: bar.done ? sessionType(bar.type, bar.sport_type).hex : '#2A2A35' }" />
                    </div>
                    <div v-if="card.week.hint" class="text-[13px] text-[#A8A8B8]">{{ card.week.hint }}</div>
                </div>

                <div class="pts-rise relative mx-4 mt-3 flex items-center gap-3.5 rounded-3xl bg-[#7B5CFF] px-[18px] py-3.5" style="animation-delay: .3s">
                    <div class="flex h-[46px] w-[46px] shrink-0 items-center justify-center rounded-[14px] bg-[#0B0B12]/25 font-rounded text-xl font-black">{{ summary.level }}</div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[13px] font-semibold opacity-85">Stufe {{ summary.level }}</div>
                        <div class="text-base font-black">Noch {{ fmtNum(summary.missing, 0) }} bis Stufe {{ summary.next_level }}</div>
                        <div class="mt-1.5 h-2 rounded bg-[#0B0B12]/30">
                            <div class="h-2 rounded bg-[#C6F432]" :style="{ width: `${Math.round((summary.progress ?? 0) * 100)}%` }" />
                        </div>
                    </div>
                    <div class="shrink-0 whitespace-nowrap text-right text-[13px] font-extrabold leading-tight">{{ fmtNum(summary.lifetime, 0) }}<div class="text-[11px] font-semibold opacity-85">Punkte</div></div>
                </div>

                <div class="relative mx-4 mt-auto flex gap-2.5 pt-6" style="padding-bottom: max(34px, calc(env(safe-area-inset-bottom) + 16px))">
                    <button type="button" @click="toRules" class="flex h-[54px] flex-1 items-center justify-center rounded-[27px] bg-[#1C1C26] text-[17px] font-extrabold text-white transition active:scale-[.98]">So gibt es Punkte</button>
                    <button type="button" @click="emit('close')" class="flex h-[54px] flex-1 items-center justify-center rounded-[27px] bg-[#FF7A1A] text-[17px] font-black text-[#0B0B12] transition active:scale-[.98]" data-points-close>Weiter</button>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
@keyframes pts-pop { from { transform: scale(.6) rotate(-6deg); } to { transform: scale(1) rotate(-3deg); } }
@keyframes pts-rise { from { transform: translateY(14px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
.pts-pop { animation: pts-pop .5s cubic-bezier(.23, 1, .32, 1); }
.pts-rise { animation: pts-rise .5s cubic-bezier(.23, 1, .32, 1) both; }
@media (prefers-reduced-motion: reduce) { .pts-pop, .pts-rise { animation: none; } }
</style>
