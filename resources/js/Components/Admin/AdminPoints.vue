<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AdminSection from '@/Components/Admin/AdminSection.vue';
import InputError from '@/Components/InputError.vue';
import { fmtNum } from '@/Composables/useFormat';

/**
 * Punkte eines Athleten im Admin (Jan, 24.12.2026): Stand, Punkte je Woche,
 * Verlauf und Punkte vergeben. Daten aus `Points::forAdmin()`.
 */
const props = defineProps({
    userId: { type: Number, required: true },
    points: { type: Object, required: true },
});

const s = computed(() => props.points.summary);
const max = computed(() => Math.max(1, ...props.points.weeks.map((w) => w.points)));
const all = ref(false);
const shown = computed(() => props.points.entries.slice(0, all.value ? undefined : 8));

const giving = ref(false);
const form = useForm({ points: 1000, reason: '' });
const QUICK = [1000, 5000, 25000, 100000];

function give() {
    form.post(route('admin.users.points.grant', props.userId), {
        preserveScroll: true,
        onSuccess: () => { giving.value = false; form.reset('reason'); },
    });
}
function revoke(entry) {
    router.delete(route('admin.users.points.revoke', [props.userId, entry.id]), { preserveScroll: true });
}
const day = (d) => d.split('-').reverse().slice(0, 2).join('.') + '.';
</script>

<template>
    <AdminSection title="Punkte" data-admin-points>
        <template #aside>
            <button type="button" class="text-[15px] font-semibold text-accent" data-points-give @click="giving = !giving">{{ giving ? 'Abbrechen' : 'Vergeben' }}</button>
        </template>

        <div class="overflow-hidden rounded-[14px] bg-surface">
            <div class="grid grid-cols-3 border-b-[0.5px] border-line">
                <div class="px-3.5 py-3">
                    <p class="text-[13px] text-ink-3">Kontostand</p>
                    <p class="font-rounded text-[24px] font-bold" data-points-balance>{{ fmtNum(s.balance, 0) }}</p>
                </div>
                <div class="px-3.5 py-3">
                    <p class="text-[13px] text-ink-3">Gesammelt</p>
                    <p class="font-rounded text-[24px] font-bold">{{ fmtNum(s.lifetime, 0) }}</p>
                </div>
                <div class="px-3.5 py-3">
                    <p class="text-[13px] text-ink-3">Stufe</p>
                    <p class="font-rounded text-[24px] font-bold">{{ s.level }}</p>
                    <p class="truncate text-[13px] text-ink-3">{{ s.level_name }}</p>
                </div>
            </div>
            <div class="flex justify-between gap-3 border-b-[0.5px] border-line px-3.5 py-[11px] text-[15px]">
                <span>Ausgegeben</span><span class="text-ink-3">{{ fmtNum(s.spent, 0) }} · diese Woche {{ fmtNum(s.week, 0) }} gesammelt</span>
            </div>
            <p v-if="!points.enabled" class="border-b-[0.5px] border-line px-3.5 py-[11px] text-[13px] text-ink-3">
                Ohne Vorschau sammelt das Konto keine Punkte aus dem Training. Vergebene Punkte zählen trotzdem.
            </p>

            <!-- Zwölf Wochen -->
            <div class="px-3.5 pb-2 pt-3">
                <p class="text-[13px] text-ink-3">Punkte je Woche</p>
                <div class="mt-2 flex h-20 items-end gap-1" data-points-weeks>
                    <div v-for="w in points.weeks" :key="w.from" class="flex h-full flex-1 flex-col items-center justify-end" :title="`Woche ab ${day(w.from)}: ${w.points}`">
                        <div class="w-full rounded-t bg-accent" :style="{ height: `${Math.max(w.points ? 6 : 2, (w.points / max) * 100)}%`, opacity: w.points ? 1 : 0.25 }" />
                    </div>
                </div>
                <div class="mt-1 flex justify-between text-[12px] text-ink-3">
                    <span>{{ day(points.weeks[0].from) }}</span><span>diese Woche</span>
                </div>
            </div>
        </div>

        <!-- Vergeben -->
        <form v-if="giving" class="rounded-[14px] bg-surface px-3.5 py-3" @submit.prevent="give">
            <div class="flex flex-wrap gap-2">
                <button v-for="q in QUICK" :key="q" type="button" class="rounded-full px-3 py-1.5 text-[15px] font-semibold"
                    :class="form.points === q ? 'bg-ink text-canvas' : 'bg-canvas text-ink'" @click="form.points = q">{{ fmtNum(q, 0) }}</button>
            </div>
            <label class="mt-3 block text-[13px] text-ink-3">Punkte
                <input v-model.number="form.points" type="number" min="1" max="100000" class="mt-1 w-full rounded-xl border-0 bg-canvas px-3 py-2 text-[16px] text-ink" data-points-amount>
            </label>
            <InputError :message="form.errors.points" />
            <label class="mt-2 block text-[13px] text-ink-3">Grund (sieht der Athlet im Verlauf)
                <input v-model="form.reason" type="text" maxlength="80" placeholder="z. B. Zum Testen" class="mt-1 w-full rounded-xl border-0 bg-canvas px-3 py-2 text-[16px] text-ink">
            </label>
            <InputError :message="form.errors.reason" />
            <button type="submit" :disabled="form.processing" class="mt-3 w-full rounded-xl bg-accent py-2.5 text-[16px] font-semibold text-on-accent disabled:opacity-50" data-points-submit>
                {{ fmtNum(form.points || 0, 0) }} Punkte vergeben
            </button>
        </form>

        <!-- Verlauf -->
        <div class="overflow-hidden rounded-[14px] bg-surface" data-points-history>
            <p v-if="!points.entries.length" class="px-3.5 py-3 text-[15px] text-ink-3">Noch keine Punkte.</p>
            <div v-for="(e, i) in shown" :key="e.id" class="flex items-center gap-2.5 px-3.5 py-[10px]"
                :class="i < shown.length - 1 ? 'border-b-[0.5px] border-line' : ''">
                <span class="size-2.5 shrink-0 rounded-full" :style="{ background: e.color }" />
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-[15px]">{{ e.title }}</span>
                    <span class="block truncate text-[13px] text-ink-3">{{ day(e.date) }}<template v-if="e.detail"> · {{ e.detail }}</template></span>
                </span>
                <span class="shrink-0 font-rounded text-[15px] font-semibold">+{{ fmtNum(e.points, 0) }}</span>
                <button v-if="e.admin" type="button" class="shrink-0 text-[13px] font-semibold text-danger-ink" @click="revoke(e)">Zurück</button>
            </div>
        </div>
        <button v-if="points.entries.length > 8" type="button" class="self-start text-[15px] font-semibold text-accent" @click="all = !all">{{ all ? 'Weniger' : `Alle ${points.entries.length} zeigen` }}</button>
    </AdminSection>
</template>
