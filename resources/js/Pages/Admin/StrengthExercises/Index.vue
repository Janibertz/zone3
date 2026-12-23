<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import MuscleMap from '@/Components/Strength/MuscleMap.vue';
import ExerciseImage from '@/Components/Strength/ExerciseImage.vue';
import { RepDbCredit } from '@/credits.js';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

/**
 * Kraft-Katalog: alle 708 Übungen aus RepDB (seit 01.12.2026). „Aktiv“ sind
 * die, aus denen Coach und Plan wählen. Ausführung und Bilder kommen von
 * RepDB, damit alles einen Stil hat; hier lassen sich Name, Gruppe,
 * Vorgaben, Muskeln und die Garmin-Zuordnung anpassen. Gelöscht wird nie.
 */
const props = defineProps({
    exercises: Array,
    groups:    Object,
    equipment: Object,
    levels:    Object,
    garmin:    Object,
    muscles:   Object, // Schlüssel → deutscher Name
});

// Namen der gewählten Garmin-Kategorie; wechselt die Kategorie, passt der alte Name nicht mehr.
const garminNames = computed(() => props.garmin?.[form.garmin_category] ?? []);
function pickGarminCategory() {
    if (!garminNames.value.includes(form.garmin_name)) form.garmin_name = garminNames.value[0] ?? null;
}

const page  = usePage();
const flash = computed(() => page.props.flash ?? {});

const query = ref('');
const group = ref('');
const show  = ref('active'); // active | all | off

const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();
    return props.exercises.filter((e) =>
        (!group.value || e.group === group.value)
        && (show.value === 'all' || (show.value === 'active') === e.active)
        && (!q || e.name.toLowerCase().includes(q) || e.key.includes(q)));
});

const byGroup = computed(() => Object.entries(props.groups)
    .map(([key, label]) => ({ key, label, items: filtered.value.filter((e) => e.group === key) }))
    .filter((g) => g.items.length));

const stats = computed(() => ({
    total:  props.exercises.length,
    active: props.exercises.filter((e) => e.active).length,
}));

function quickToggle(e) {
    router.patch(route('admin.strength-exercises.toggle', e.id), {}, { preserveScroll: true, preserveState: true });
}

// ── Bearbeiten / Anlegen ───────────────────────────────────────────────
const editing = ref(null); // null = zu, sonst die Übung
const busy    = ref(false);
const errors  = ref({});
const form    = reactive({});

function open(exercise) {
    Object.assign(form, {
        name: exercise.name, group: exercise.group,
        equipment: [...exercise.equipment], level: exercise.level, default_sets: exercise.default_sets,
        default_reps: exercise.default_reps, default_load: exercise.default_load ?? '',
        garmin_category: exercise.garmin_category, garmin_name: exercise.garmin_name,
        muscles: { primary: [...(exercise.muscles?.primary ?? [])], secondary: [...(exercise.muscles?.secondary ?? [])] },
    });
    errors.value = {};
    editing.value = exercise;
}

// Muskeln: Tippen schaltet aus → Haupt → Neben → aus.
function muscleRole(key) {
    if (form.muscles?.primary.includes(key)) return 'primary';
    if (form.muscles?.secondary.includes(key)) return 'secondary';
    return null;
}
function cycleMuscle(key) {
    const role = muscleRole(key);
    form.muscles.primary   = form.muscles.primary.filter((k) => k !== key);
    form.muscles.secondary = form.muscles.secondary.filter((k) => k !== key);
    if (role === null) form.muscles.primary.push(key);
    else if (role === 'primary') form.muscles.secondary.push(key);
}
const musclePreview = computed(() => Object.fromEntries([
    ...(form.muscles?.secondary ?? []).map((k) => [k, 0.5]),
    ...(form.muscles?.primary ?? []).map((k) => [k, 1]),
]));

function toggleEquipment(key) {
    form.equipment = form.equipment.includes(key)
        ? form.equipment.filter((k) => k !== key)
        : [...form.equipment, key];
}

function save() {
    busy.value = true;
    const payload = { ...form, default_load: form.default_load || null };
    const opts = {
        preserveScroll: true,
        onSuccess: () => { editing.value = null; },
        onError: (e) => { errors.value = e; },
        onFinish: () => { busy.value = false; },
    };
    router.patch(route('admin.strength-exercises.update', editing.value.id), payload, opts);
}

function post(name, method = 'post') {
    busy.value = true;
    router[method](route(name, editing.value.id), {}, {
        preserveScroll: true,
        onSuccess: () => { editing.value = null; },
        onFinish: () => { busy.value = false; },
    });
}

const fieldClass = 'w-full rounded-field border-line bg-canvas text-[16px] text-ink placeholder:text-ink-3';
</script>

<template>
    <Head title="Kraftübungen" />

    <AdminLayout>
        <template #header>
            <PageHeader title="Kraftübungen" :back="route('admin.more')" />
        </template>

        <div class="px-4 py-4 lg:px-8 lg:py-6 space-y-5">
            <div v-if="flash.success" class="px-4 py-3 bg-success-soft rounded-field text-sm text-success-ink">{{ flash.success }}</div>
            <div v-if="flash.error" class="px-4 py-3 bg-danger-soft rounded-field text-sm text-danger-ink">{{ flash.error }}</div>

            <p class="text-[15px] text-ink-3 max-w-2xl">
                Aus den aktiven Übungen wählt der Coach für Kraft-, Rumpf- und Mobilitätseinheiten —
                passend zum Equipment und zur Erfahrung des Athleten. {{ stats.active }} von {{ stats.total }} aktiv.
                Bilder und Ausführung: <a :href="RepDbCredit.url" target="_blank" rel="noopener" class="text-accent-ink">{{ RepDbCredit.text }}</a>.
            </p>

            <div class="flex flex-wrap gap-2">
                <input v-model="query" type="search" placeholder="Suchen" :class="fieldClass" class="max-w-xs" />
                <select v-model="group" :class="fieldClass" class="max-w-[12rem]">
                    <option value="">Alle Gruppen</option>
                    <option v-for="(label, key) in groups" :key="key" :value="key">{{ label }}</option>
                </select>
                <div class="flex rounded-field bg-surface-2 p-0.5 text-[15px]">
                    <button v-for="(label, key) in { active: 'Aktiv', all: 'Alle', off: 'Aus' }" :key="key" type="button"
                        class="rounded-[10px] px-3 py-1.5 transition" :class="show === key ? 'bg-surface font-semibold text-ink shadow-sm' : 'text-ink-2'"
                        @click="show = key">{{ label }}</button>
                </div>
            </div>

            <section v-for="g in byGroup" :key="g.key" class="space-y-2">
                <h2 class="text-[22px] font-bold text-ink">{{ g.label }} <span class="text-[15px] font-semibold text-ink-3">{{ g.items.length }}</span></h2>
                <div class="grid grid-cols-1 gap-x-4 lg:grid-cols-2 overflow-hidden rounded-card bg-surface">
                    <div v-for="e in g.items" :key="e.id" class="grid grid-cols-[48px_1fr_auto] items-center gap-3 border-t-[0.5px] border-line px-3 py-2">
                        <button type="button" class="contents text-left" @click="open(e)">
                            <ExerciseImage :start="e.images.start" :end="null" class="h-12 w-12 rounded-[10px]" :class="e.active ? '' : 'opacity-50'" />
                            <span class="min-w-0">
                                <span class="block truncate text-[15px] font-semibold text-ink" :class="e.active ? '' : 'text-ink-3'">{{ e.name }}</span>
                                <span class="block truncate text-[13px] text-ink-3">
                                    {{ levels[e.level] }} · {{ e.default_sets }}×{{ e.default_reps }} · {{ e.equipment.map((k) => equipment[k]).join(', ') }}
                                </span>
                            </span>
                        </button>
                        <button type="button" role="switch" :aria-checked="e.active" :aria-label="`${e.name} ${e.active ? 'ausschalten' : 'einschalten'}`"
                            class="relative h-[31px] w-[51px] shrink-0 rounded-full transition" :class="e.active ? 'bg-success' : 'bg-surface-3'"
                            @click="quickToggle(e)">
                            <span class="absolute left-0 top-[2px] h-[27px] w-[27px] rounded-full bg-white shadow transition-transform" :class="e.active ? 'translate-x-[22px]' : 'translate-x-[2px]'" />
                        </button>
                    </div>
                </div>
            </section>

            <p v-if="!byGroup.length" class="text-[15px] text-ink-3">Keine Übung gefunden.</p>
        </div>

        <AppSheet :show="!!editing" :title="form.name" tall max-width="lg" @close="editing = null">
            <div v-if="editing" class="space-y-4">
                <ExerciseImage :start="editing.images.start" :end="editing.images.end" :alt="editing.name" segment class="mx-auto aspect-square max-w-xs rounded-card" />

                <label class="block">
                    <span class="text-[13px] text-ink-3">Name</span>
                    <input v-model="form.name" type="text" maxlength="120" :class="fieldClass" />
                    <span v-if="errors.name" class="text-[13px] text-danger-ink">{{ errors.name }}</span>
                </label>

                <div class="grid grid-cols-2 gap-3">
                    <label class="block">
                        <span class="text-[13px] text-ink-3">Gruppe</span>
                        <select v-model="form.group" :class="fieldClass">
                            <option v-for="(label, key) in groups" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="text-[13px] text-ink-3">Ab Erfahrung</span>
                        <select v-model="form.level" :class="fieldClass">
                            <option v-for="(label, key) in levels" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </label>
                </div>

                <div>
                    <span class="text-[13px] text-ink-3">Equipment (eines davon genügt)</span>
                    <div class="mt-1 flex flex-wrap gap-2">
                        <button
                            v-for="(label, key) in equipment" :key="key" type="button"
                            class="px-3 h-9 rounded-full text-[15px] transition"
                            :class="form.equipment.includes(key) ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                            @click="toggleEquipment(key)">
                            {{ label }}
                        </button>
                    </div>
                    <span v-if="errors.equipment" class="text-[13px] text-danger-ink">{{ errors.equipment }}</span>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <label class="block">
                        <span class="text-[13px] text-ink-3">Sätze</span>
                        <input v-model.number="form.default_sets" type="number" min="1" max="10" :class="fieldClass" />
                    </label>
                    <label class="block">
                        <span class="text-[13px] text-ink-3">Wiederholungen</span>
                        <input v-model="form.default_reps" type="text" maxlength="30" placeholder="10 / 30 s" :class="fieldClass" />
                    </label>
                    <label class="block">
                        <span class="text-[13px] text-ink-3">Last</span>
                        <input v-model="form.default_load" type="text" maxlength="60" placeholder="optional" :class="fieldClass" />
                    </label>
                </div>
                <p class="text-[13px] text-ink-3 -mt-2">Vorgabe für das Grundprogramm. Im Plan legt der Coach Sätze und Wiederholungen selbst fest.</p>

                <!-- Muskeln: für die Körpergrafik auf der Aktivitätsseite -->
                <div class="rounded-card bg-surface-2 p-3 space-y-2">
                    <p class="text-[15px] font-semibold text-ink">Muskeln</p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="(label, key) in muscles" :key="key" type="button"
                            class="px-3 h-9 rounded-full text-[15px] transition"
                            :class="muscleRole(key) === 'primary' ? 'bg-accent text-on-accent' : muscleRole(key) === 'secondary' ? 'bg-accent-soft text-accent-ink' : 'bg-surface text-ink-2'"
                            :aria-label="`${label}: ${muscleRole(key) === 'primary' ? 'Hauptmuskel' : muscleRole(key) === 'secondary' ? 'Nebenmuskel' : 'nicht beteiligt'}`"
                            @click="cycleMuscle(key)">
                            {{ label }}
                        </button>
                    </div>
                    <p class="text-[13px] text-ink-3">Einmal tippen = Hauptmuskel, zweimal = Nebenmuskel, dreimal = aus.</p>
                    <MuscleMap v-if="form.muscles?.primary.length || form.muscles?.secondary.length" :load="musclePreview" :labels="{}" class="pt-1" />
                </div>

                <!-- Garmin: Übung aus Garmins fester Liste, für Animation und Wiederholungszähler auf der Uhr -->
                <div class="rounded-card bg-surface-2 p-3 space-y-2">
                    <p class="text-[15px] font-semibold text-ink">Auf der Garmin-Uhr</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label class="block">
                            <span class="text-[13px] text-ink-3">Kategorie</span>
                            <select v-model="form.garmin_category" :class="fieldClass" @change="pickGarminCategory">
                                <option :value="null">— keine —</option>
                                <option v-for="c in Object.keys(garmin)" :key="c" :value="c">{{ c }}</option>
                            </select>
                        </label>
                        <label class="block">
                            <span class="text-[13px] text-ink-3">Übung</span>
                            <select v-model="form.garmin_name" :class="fieldClass" :disabled="!form.garmin_category">
                                <option v-for="n in garminNames" :key="n" :value="n">{{ n }}</option>
                            </select>
                        </label>
                    </div>
                    <p v-if="errors.garmin_category || errors.garmin_name" class="text-[13px] text-danger-ink">{{ errors.garmin_category || errors.garmin_name }}</p>
                    <p class="text-[13px] text-ink-3">Ohne Angabe steht die Übung nur mit ihrem Namen auf der Uhr, ohne Animation.</p>
                </div>

                <div class="flex flex-wrap gap-2 justify-center border-t border-line pt-3">
                    <AppButton variant="ghost" size="sm" :disabled="busy" @click="post('admin.strength-exercises.toggle', 'patch')">
                        {{ editing?.active ? 'Ausschalten' : 'Einschalten' }}
                    </AppButton>
                </div>
            </div>

            <template #footer>
                <AppButton block :loading="busy" @click="save">Sichern</AppButton>
            </template>
        </AppSheet>
    </AdminLayout>
</template>
