<script setup>
import { computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import AdminPage from '@/Components/Admin/AdminPage.vue';

/**
 * Wartung (Mockup „Zone3 Wartung und Offline“, Board C, 28.12.2026):
 * vorher ankündigen (Hinweis auf Heute, freiwillig Telegram), jetzt
 * starten oder beenden. Admins kommen während der Wartung weiter rein.
 */
const props = defineProps({
    state: { type: Object, required: true },
    telegramReach: { type: Number, default: 0 },
});

function inHours(h) {
    const d = new Date(Date.now() + h * 3600e3);
    d.setMinutes(0, 0, 0);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

const form = useForm({
    starts_at: props.state.starts_at ?? inHours(24),
    ends_at: props.state.ends_at ?? inHours(24.5),
    text: props.state.text ?? '',
    banner_hours: props.state.banner_hours ?? 12,
    telegram: !!props.state.telegram,
});

const hours = [1, 3, 6, 12, 24, 48];
const status = computed(() => {
    if (props.state.active) return { tone: 'bg-danger text-white', label: 'Wartung läuft', sub: props.state.line };
    if (props.state.announced) return { tone: 'bg-[#FFC21A] text-[#0B0B12]', label: 'Angekündigt', sub: props.state.line };
    if (props.state.starts_at) return { tone: 'bg-surface-2 text-ink', label: 'Geplant', sub: `${props.state.line} · Hinweis ${props.state.banner_hours} h vorher` };
    return { tone: 'bg-surface-2 text-ink', label: 'Keine Wartung geplant', sub: 'Die App läuft normal.' };
});

function save() {
    form.put(route('admin.maintenance.update'), { preserveScroll: true });
}
function startNow() {
    if (!confirm('Wartung jetzt starten? Alle Athleten sehen sofort den Wartungsbildschirm.')) return;
    router.post(route('admin.maintenance.start'), { ends_at: form.ends_at || null, text: form.text || null }, { preserveScroll: true });
}
function end() {
    router.post(route('admin.maintenance.end'), {}, { preserveScroll: true });
}

const row = 'flex items-center justify-between gap-3 border-b-[0.5px] border-line px-3.5 py-3';
const field = 'border-0 bg-transparent p-0 text-right text-[16px] font-semibold text-ink focus:ring-0';
</script>

<template>
    <Head title="Admin – Wartung" />

    <AdminLayout>
        <AdminPage title="Wartung" detail :back="route('admin.more')" back-label="Mehr">
            <div class="rounded-[18px] px-4 py-3.5" :class="status.tone" data-maintenance-status>
                <div class="text-[13px] font-black uppercase tracking-[0.06em]">{{ status.label }}</div>
                <div class="mt-0.5 text-[15px]">{{ status.sub }}</div>
            </div>

            <div class="overflow-hidden rounded-[14px] bg-surface">
                <label :class="row"><span class="text-[16px]">Beginn</span><input v-model="form.starts_at" type="datetime-local" :class="field" /></label>
                <label :class="row"><span class="text-[16px]">Ende ca.</span><input v-model="form.ends_at" type="datetime-local" :class="field" /></label>
                <label :class="row" class="!border-b-0">
                    <span class="text-[16px]">Hinweis ab</span>
                    <select v-model.number="form.banner_hours" :class="field" class="appearance-none pr-1">
                        <option v-for="h in hours" :key="h" :value="h">{{ h }} h vorher</option>
                    </select>
                </label>
            </div>
            <div v-if="form.errors.starts_at || form.errors.ends_at" class="px-1 text-[13px] text-danger">{{ form.errors.starts_at || form.errors.ends_at }}</div>

            <div class="flex flex-col gap-1.5">
                <div class="px-1 text-[13px] font-semibold uppercase text-ink-3">Text für Athleten (freiwillig)</div>
                <textarea v-model="form.text" rows="3" maxlength="300" placeholder="Zum Beispiel: Neue Datenbank, damit alles schneller lädt."
                    class="w-full resize-none rounded-[14px] border-0 bg-surface px-3.5 py-3 text-[16px] leading-[22px] placeholder:text-ink-3 focus:ring-0" />
            </div>

            <label class="flex items-center justify-between gap-3 rounded-[14px] bg-surface px-3.5 py-3">
                <span>
                    <span class="block text-[16px]">Auch per Telegram ankündigen</span>
                    <span class="block text-[13px] text-ink-3">
                        Einmal, wenn der Hinweis erscheint · {{ telegramReach }} mit Telegram<template v-if="state.telegram_sent"> · schon gesendet</template>
                    </span>
                </span>
                <input v-model="form.telegram" type="checkbox" class="h-6 w-6 rounded-md border-line text-success focus:ring-0" />
            </label>

            <button type="button" class="h-12 rounded-full bg-accent text-[16px] font-black text-on-accent disabled:opacity-40" :disabled="form.processing" @click="save">
                Ankündigung speichern
            </button>
            <button v-if="!state.active" type="button" class="h-12 rounded-full border-2 border-danger text-[16px] font-black text-danger" @click="startNow">
                Wartung jetzt starten
            </button>
            <button v-else type="button" class="h-12 rounded-full bg-danger text-[16px] font-black text-white" data-maintenance-end @click="end">
                Wartung beenden
            </button>
            <p class="px-1 text-center text-[13px] leading-snug text-ink-3">
                Admins kommen während der Wartung weiter rein, alle anderen sehen den Wartungsbildschirm. Ein geplantes Fenster endet von selbst, „jetzt starten“ gilt bis „beenden“.
            </p>
        </AdminPage>
    </AdminLayout>
</template>
