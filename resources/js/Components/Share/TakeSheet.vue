<script setup>
/**
 * „Übernehmen“ (Mockup 5, Jan 14.12.2026): die Einheit eines Freunds in den
 * eigenen Plan, in den eigenen Tempi. Tag wählen, „Statt …“ oder
 * „Zusätzlich“, Einplanen. Zone3 schlägt einen Tag vor (Idee F, ohne
 * Modell, `SessionShares::suggest()`).
 */
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import StepProfile from '@/Components/UI/StepProfile.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { ZONE_BAR } from '@/Composables/useSessionTypes';
import { stepList, hardest, dayChip, nextDays } from '@/Composables/useShareCard';

const props = defineProps({
    show: { type: Boolean, default: false },
    token: { type: String, default: null },
    /** Schon geladene Daten der Seite (`share`, `suggest`, `coach`); sonst lädt das Blatt sie. */
    initial: { type: Object, default: null },
});
const emit = defineEmits(['close', 'taken']);

const data = ref(null);
const failed = ref(false);
const date = ref(null);
const day = ref(null);         // { sessions, instead }
const instead = ref(null);     // ID oder null = zusätzlich
const loadingDay = ref(false);
const busy = ref(false);
const error = ref(null);
const done = ref(null);

const days = nextDays(15).map(dayChip);
const auth = computed(() => usePage().props.auth ?? {});
const onWatch = computed(() => !!(auth.value.garminSync || auth.value.corosSync || auth.value.appleWatch?.sync));

async function load() {
    failed.value = false;
    error.value = null;
    done.value = null;
    data.value = props.initial;
    if (!data.value) {
        try {
            const res = await axios.get(`/e/${props.token}`, { headers: { Accept: 'application/json' } });
            data.value = res.data;
        } catch {
            failed.value = true;
            return;
        }
    }
    const s = data.value.suggest;
    await pickDay(s?.date ?? days[0].date, s?.instead ?? undefined);
}

watch(() => [props.show, props.token], ([open]) => { if (open && props.token) load(); }, { immediate: true });

async function pickDay(d, preset = undefined) {
    date.value = d;
    loadingDay.value = true;
    try {
        const res = await axios.get(`/e/${props.token}/tag`, { params: { date: d } });
        day.value = res.data;
        instead.value = preset !== undefined ? preset : res.data.instead;
    } catch {
        day.value = { sessions: [], instead: null };
        instead.value = null;
    } finally {
        loadingDay.value = false;
    }
}

const share = computed(() => data.value?.share ?? null);
const mine = computed(() => share.value?.mine ?? share.value?.session ?? null);
const rows = computed(() => (mine.value ? stepList(mine.value) : []));
const subline = computed(() => {
    const h = mine.value?.paces ? hardest(mine.value) : null;
    return h ? `In deinem Tempo · ${h} aus deiner Form` : 'In deinem Tempo, aus deiner Form gerechnet';
});
const options = computed(() => (day.value?.sessions ?? []).filter((s) => s.replaceable));
const dateLabel = computed(() => {
    if (!date.value) return '';
    const d = new Date(`${date.value}T12:00:00`);
    return d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' }).replace(',', '');
});
const coachLine = computed(() => {
    const s = data.value?.suggest;
    if (!s) return null;
    const who = data.value.coach ?? 'Zone3';
    return s.free ? `${who} schlägt ${s.label} vor, dort ist noch nichts geplant.` : `${who} schlägt ${s.label} vor.`;
});

async function take() {
    if (!date.value || busy.value) return;
    busy.value = true;
    error.value = null;
    try {
        const res = await axios.post(`/e/${props.token}/uebernehmen`, { date: date.value, instead: instead.value });
        done.value = res.data;
        emit('taken', res.data);
    } catch (e) {
        error.value = e.response?.data?.message && e.response.status === 422
            ? 'An diesem Tag geht das nicht. Nimm einen anderen Tag oder „Zusätzlich“.'
            : 'Das hat nicht geklappt. Versuch es noch einmal.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppSheet :show="show" tall @close="emit('close')">
        <template #header>
            <div v-if="share" class="flex items-center gap-2">
                <UserAvatar :user="share.from" size="sm" />
                <span class="text-[15px] text-ink-2">Von {{ share.from.first }}</span>
            </div>
        </template>

        <div v-if="!data && !failed" class="flex justify-center py-16"><ZoneSpinner class="h-6 w-6 text-ink-3" /></div>
        <p v-else-if="failed" class="py-10 text-center text-[15px] text-ink-2">Die Einheit lädt gerade nicht. Versuch es gleich noch einmal.</p>

        <div v-else-if="done" class="space-y-4 py-6 text-center" data-testid="take-done">
            <p class="text-[22px] font-bold text-ink">Eingeplant</p>
            <p class="text-[15px] text-ink-2">{{ mine.title }} steht am {{ done.label }} in deinem Plan, in deinen Tempi.</p>
            <AppButton block :href="route('plan.home')">Im Plan ansehen</AppButton>
        </div>

        <div v-else class="space-y-3 pb-2" data-testid="take-sheet">
            <h2 class="text-[28px] font-extrabold leading-[1.1] tracking-[-0.03em] text-ink">{{ mine.title }}</h2>
            <p class="-mt-1 text-[15px] text-ink-2">{{ subline }}</p>
            <StepProfile v-if="mine.steps?.length" :steps="mine.steps" :height="40" />

            <ul v-if="rows.length" class="divide-y divide-line overflow-hidden rounded-[14px] bg-surface">
                <li v-for="(r, i) in rows" :key="i" class="flex items-center gap-2.5 px-4 py-2.5">
                    <span class="h-[9px] w-[9px] shrink-0 rounded-full" :class="ZONE_BAR[r.zone] ?? ZONE_BAR[2]" />
                    <span class="min-w-0 flex-1 text-[16px] text-ink">{{ r.name }}</span>
                    <span v-if="r.amount" class="text-[15px] text-ink-2">{{ r.amount }}</span>
                    <span v-if="r.pace" class="w-[82px] text-right font-rounded text-[15px] font-semibold tabular-nums text-ink">{{ r.pace }}</span>
                </li>
            </ul>

            <h3 class="pt-1 text-[13px] font-semibold text-ink-3">An welchem Tag?</h3>
            <div class="no-scrollbar -mx-4 flex gap-1.5 overflow-x-auto px-4" role="radiogroup" aria-label="Tag">
                <button v-for="d in days" :key="d.date" type="button" role="radio" :aria-checked="date === d.date"
                    class="w-[52px] shrink-0 rounded-[12px] py-2 text-center text-[14px] leading-tight transition active:scale-95"
                    :class="date === d.date ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="pickDay(d.date)">
                    <b class="block">{{ d.day }}</b>{{ d.num }}
                </button>
            </div>

            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface" :class="loadingDay ? 'opacity-60' : ''">
                <button v-for="o in options" :key="o.id" type="button" class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2 text-left active:bg-surface-2" @click="instead = o.id">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[17px] text-ink">Statt {{ o.title }}</span>
                        <span class="block text-[13px] text-ink-3">{{ dateLabel }} · {{ o.type_label }}</span>
                    </span>
                    <svg v-if="instead === o.id" class="h-5 w-5 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12.5 4.5 4.5L19 7.5" /></svg>
                </button>
                <button type="button" class="flex min-h-[52px] w-full items-center gap-3 px-4 py-2 text-left active:bg-surface-2" @click="instead = null">
                    <span class="flex-1 text-[17px] text-ink">Zusätzlich</span>
                    <svg v-if="instead === null" class="h-5 w-5 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12.5 4.5 4.5L19 7.5" /></svg>
                </button>
            </div>

            <p v-if="coachLine" class="text-[13px] text-ink-3">{{ coachLine }}</p>
            <p v-if="onWatch" class="flex items-center gap-1.5 text-[13px] text-ink-3">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="3" /><path stroke-linecap="round" d="M9 6V3h6v3M9 18v3h6v-3" /></svg>
                Geht danach automatisch auf deine Uhr.
            </p>
            <p v-if="error" class="text-[15px] text-danger">{{ error }}</p>
            <AppButton block size="lg" :loading="busy" :disabled="!date || loadingDay" @click="take">Einplanen</AppButton>
        </div>
    </AppSheet>
</template>
