<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import PointMap from '@/Components/Map/PointMap.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import { sessionType } from '@/Composables/useSessionTypes';
import { dayLabel } from '@/Composables/useFriends';

/**
 * „Zusammen laufen“ (Freunde, Paket B, Mockup „Zusammen laufen“): aus einer
 * geplanten Einheit oder frei einen Treffpunkt anlegen. Mit wem, wann, wo.
 *
 * Der Ort ist ein Punkt auf der Karte plus ein Name, keine Ortung. Wer im
 * Feld „Wo“ tippt, bekommt Orte vorgeschlagen; ein Tipp darauf lässt die
 * Karte hinspringen, den genauen Punkt setzt weiter der Tipp auf die Karte
 * (Jan, 09.12.2026). „Ihr passt zusammen“ zeigt nur Freunde, die ihre Zahlen
 * zeigen.
 */
const props = defineProps({
    show:      { type: Boolean, default: false },
    /** Die eigene geplante Einheit, aus der der Lauf entsteht (optional). */
    sessionId: { type: Number, default: null },
    /** Ein Freund ist schon ausgewählt (von seiner Seite aus). */
    friendId:  { type: Number, default: null },
    /** Vorgabe für den Tag (JJJJ-MM-TT), wenn keine Einheit dahintersteht. */
    date:      { type: String, default: null },
});

const emit = defineEmits(['close']);

const TYPES = [
    { value: 'easy_run',  label: 'Locker' },
    { value: 'long_run',  label: 'Lang' },
    { value: 'tempo_run', label: 'Tempo' },
    { value: 'interval',  label: 'Intervalle' },
];

const loading = ref(false);
const options = ref(null);
const preview = ref(null);
const sending = ref(false);
const errors = ref({});
const mapOpen = ref(false);
// Ortssuche im Feld „Wo“: Vorschläge und der Ort, zu dem die Karte springt.
const hits = ref([]);
const searching = ref(false);
// Der Text, zu dem die Treffer (oder „nichts gefunden“) gehören.
const searchedFor = ref(null);
const focus = ref(null);

const form = reactive({
    title: '', type: 'easy_run', duration_min: 45,
    date: '', time: '18:00', place_name: '', point: null, friends: [], is_open: false,
});

function localDate(offset = 0) {
    const d = new Date();
    d.setDate(d.getDate() + offset);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

watch(() => props.show, async (show) => {
    if (!show) return;
    errors.value = {};
    preview.value = null;
    mapOpen.value = false;
    hits.value = [];
    focus.value = null;
    searchRun++;
    searchedFor.value = null;
    Object.assign(form, {
        title: '', type: 'easy_run', duration_min: 45, date: props.date ?? localDate(1), time: '18:00',
        place_name: '', point: null, friends: props.friendId ? [props.friendId] : [], is_open: false,
    });
    loading.value = true;
    try {
        const { data } = await axios.get(route('friends.meetups.options', props.sessionId ? { session: props.sessionId } : {}));
        options.value = data;
        if (data.session) {
            form.date = data.session.date;
            form.type = data.session.type;
        }
        if (data.places.length === 1) usePlace(data.places[0]);
    } catch {
        options.value = { session: null, friends: [], places: [], center: null };
    } finally {
        loading.value = false;
    }
});

const session = computed(() => options.value?.session ?? null);
const meta = computed(() => sessionType(session.value?.type ?? form.type));

function toggle(id) {
    form.friends = form.friends.includes(id) ? form.friends.filter((f) => f !== id) : [...form.friends, id];
}

function usePlace(place) {
    searchRun++;
    searchedFor.value = null;
    form.place_name = place.name;
    form.point = place.lat !== null && place.lng !== null ? { lat: place.lat, lng: place.lng } : null;
    hits.value = [];
}

// Gesucht wird erst mit „Suchen“ oder Enter, nie beim Tippen: der Suchdienst
// (Nominatim von OpenStreetMap) ist kostenlos und verbietet Vorschläge je Buchstabe.
const SEARCH_FROM = 3;
let searchRun = 0;
const canSearch = computed(() => form.place_name.trim().length >= SEARCH_FROM);

/** Ein neuer Buchstabe: die alten Treffer passen nicht mehr. */
function onPlaceInput() {
    searchRun++;
    hits.value = [];
    searching.value = false;
    searchedFor.value = null;
}

/** „Suchen“ oder Enter: Treffer zeigen, die Karte springt schon zum ersten. Der getippte Name bleibt. */
async function searchPlaces() {
    const q = form.place_name.trim();
    if (q.length < SEARCH_FROM || searching.value) return;
    const run = ++searchRun;
    searching.value = true;
    searchedFor.value = null;
    let found = [];
    try {
        // Treffer in der Nähe zuerst: dort, wo die Karte gerade steht.
        const near = form.point ?? focus.value;
        const { data } = await axios.get(route('friends.meetups.places'), {
            params: { q, ...(near ? { lat: near.lat, lng: near.lng } : {}) },
        });
        found = data.places ?? [];
    } catch {
        found = [];
    }
    if (run !== searchRun) return;
    searching.value = false;
    hits.value = found;
    searchedFor.value = q;
    if (found.length) {
        focus.value = { lat: found[0].lat, lng: found[0].lng };
        mapOpen.value = true;
    }
}

/** Ein Treffer: Name übernehmen, die Karte springt hin. Den Punkt setzt weiter der Tipp auf die Karte. */
function goTo(hit) {
    searchRun++;
    searching.value = false;
    hits.value = [];
    searchedFor.value = null;
    form.place_name = hit.name;
    focus.value = { lat: hit.lat, lng: hit.lng };
    mapOpen.value = true;
}

// „Ihr passt zusammen“: neu fragen, sobald sich Tag, Art oder Auswahl ändern.
let previewRun = 0;
watch(() => [form.date, form.type, session.value?.type, form.friends.join(',')], async () => {
    const run = ++previewRun;
    if (!form.friends.length || !form.date) {
        preview.value = null;
        return;
    }
    try {
        const { data } = await axios.get(route('friends.meetups.preview'), {
            params: { type: session.value?.type ?? form.type, date: form.date, friends: form.friends },
        });
        if (run === previewRun) preview.value = data;
    } catch {
        if (run === previewRun) preview.value = null;
    }
});

/** Die Balken der Vorschau auf einem gemeinsamen Maßstab (links schnell, rechts langsam). */
const bars = computed(() => {
    const p = preview.value;
    if (!p?.mine || !p.friends.length) return [];
    const rows = [{ name: 'Du', ...p.mine }, ...p.friends.map((f) => ({ name: f.first, range: f.range, label: f.label }))];
    const min = Math.min(...rows.map((r) => r.range[0])) - 10;
    const max = Math.max(...rows.map((r) => r.range[1])) + 10;
    return rows.map((r) => ({
        name: r.name, label: r.label,
        left: `${((r.range[0] - min) / (max - min)) * 100}%`,
        width: `${((r.range[1] - r.range[0]) / (max - min)) * 100}%`,
    }));
});

const whenLabel = computed(() => (form.date ? dayLabel(form.date, { long: true }) : ''));

const ready = computed(() => form.place_name.trim().length > 0 && form.date && form.time && (form.friends.length > 0 || form.is_open));

function send() {
    sending.value = true;
    errors.value = {};
    router.post(route('friends.meetups.store'), {
        session_id: session.value?.id ?? null,
        title: session.value ? null : (form.title.trim() || null),
        type: session.value ? null : form.type,
        duration_min: session.value ? null : (Number(form.duration_min) || null),
        starts_at: `${form.date} ${form.time}:00`,
        place_name: form.place_name.trim(),
        lat: form.point?.lat ?? null,
        lng: form.point?.lng ?? null,
        friends: form.friends,
        is_open: form.is_open,
    }, {
        preserveScroll: true,
        onError: (e) => { errors.value = e; },
        onSuccess: () => emit('close'),
        onFinish: () => { sending.value = false; },
    });
}
</script>

<template>
    <AppSheet :show="show" tall dialog title="Zusammen laufen" @close="$emit('close')">
        <div class="space-y-4 px-4 pb-safe-sheet pt-2">
            <!-- Die Einheit -->
            <div v-if="session" class="rounded-card bg-surface-2 px-4 py-3">
                <span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="meta.pill">{{ meta.label }}</span>
                <p class="mt-1.5 text-[17px] font-semibold text-ink">{{ session.title }}</p>
                <p class="text-[13px] text-ink-3">
                    Deine Einheit {{ whenLabel === 'Heute' ? 'heute' : whenLabel === 'Morgen' ? 'morgen' : `am ${whenLabel}` }}
                    <template v-if="session.duration"> · {{ session.duration }} min</template>
                </p>
            </div>
            <div v-else class="space-y-3 rounded-card bg-surface-2 px-4 py-3">
                <div class="flex flex-wrap gap-2">
                    <button v-for="t in TYPES" :key="t.value" type="button"
                        class="flex h-9 items-center rounded-full px-3.5 text-[15px] font-semibold transition active:scale-[0.97]"
                        :class="form.type === t.value ? 'bg-ink text-canvas' : 'bg-surface text-ink-2'"
                        :aria-pressed="form.type === t.value" @click="form.type = t.value">
                        {{ t.label }}
                    </button>
                </div>
                <div class="flex gap-3">
                    <label class="min-w-0 flex-1">
                        <span class="mb-1 block text-[13px] text-ink-3">Titel (freiwillig)</span>
                        <input v-model="form.title" type="text" maxlength="120" placeholder="Lockerer Lauf"
                            class="w-full rounded-field border-0 bg-surface px-3 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                    </label>
                    <label class="w-24 shrink-0">
                        <span class="mb-1 block text-[13px] text-ink-3">Minuten</span>
                        <input v-model="form.duration_min" type="number" inputmode="numeric" min="10" max="360"
                            class="w-full rounded-field border-0 bg-surface px-3 py-2.5 text-[17px] text-ink focus:ring-2 focus:ring-accent" />
                    </label>
                </div>
            </div>

            <!-- Mit -->
            <div>
                <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Mit</p>
                <p v-if="loading" class="text-[15px] text-ink-3">Lädt…</p>
                <div v-else-if="options?.friends.length" class="flex flex-wrap gap-2">
                    <button v-for="f in options.friends" :key="f.id" type="button"
                        class="flex h-10 items-center gap-2 rounded-full pl-1.5 pr-3.5 text-[15px] font-semibold transition active:scale-[0.97]"
                        :class="form.friends.includes(f.id) ? 'bg-accent text-on-accent' : 'bg-surface-2 text-ink-2'"
                        :aria-pressed="form.friends.includes(f.id)" @click="toggle(f.id)">
                        <UserAvatar :user="f" size="sm" />
                        {{ f.first }}
                    </button>
                </div>
                <p v-else class="text-[15px] text-ink-2">Du hast noch keine Freunde in Zone3. Als offenen Lauf kannst du trotzdem einladen.</p>
                <p v-if="errors.friends" class="mt-1.5 text-[15px] text-danger">{{ errors.friends }}</p>
            </div>

            <!-- Wann -->
            <div>
                <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Wann</p>
                <div class="flex gap-3">
                    <input v-model="form.date" type="date" :min="localDate()" :disabled="!!session" aria-label="Tag"
                        class="min-w-0 flex-1 rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[17px] text-ink focus:ring-2 focus:ring-accent disabled:text-ink-3" />
                    <input v-model="form.time" type="time" aria-label="Uhrzeit"
                        class="w-32 shrink-0 rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[17px] text-ink focus:ring-2 focus:ring-accent" />
                </div>
                <p v-if="errors.starts_at" class="mt-1.5 text-[15px] text-danger">{{ errors.starts_at }}</p>
            </div>

            <!-- Wo -->
            <div>
                <p class="mb-1.5 text-[13px] font-semibold text-ink-3">Wo</p>
                <div class="flex gap-2">
                    <input v-model="form.place_name" type="text" maxlength="80" placeholder="Ort oder Straße, z. B. Maschsee" aria-label="Name des Treffpunkts"
                        autocomplete="off" enterkeyhint="search"
                        class="min-w-0 flex-1 rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                        @input="onPlaceInput" @keydown.enter.prevent="searchPlaces" />
                    <button type="button" :disabled="!canSearch || searching"
                        class="flex shrink-0 items-center gap-1.5 rounded-field bg-surface-2 px-3.5 text-[15px] font-semibold text-accent transition active:scale-[0.97] disabled:text-ink-3"
                        @click="searchPlaces">
                        <ZoneSpinner v-if="searching" class="h-4 w-4" />
                        Suchen
                    </button>
                </div>
                <ul v-if="hits.length" class="mt-2 divide-y divide-line overflow-hidden rounded-card bg-surface-2" aria-label="Gefundene Orte">
                    <li v-for="(hit, i) in hits" :key="`${hit.lat},${hit.lng},${i}`">
                        <button type="button" class="block w-full px-3 py-2.5 text-left transition active:bg-surface-3" @click="goTo(hit)">
                            <span class="block truncate text-[15px] font-semibold text-ink">{{ hit.name }}</span>
                            <span v-if="hit.detail" class="block truncate text-[13px] text-ink-3">{{ hit.detail }}</span>
                        </button>
                    </li>
                </ul>
                <p v-else-if="searching" class="mt-1.5 text-[13px] text-ink-3">Suche Orte …</p>
                <p v-else-if="searchedFor" class="mt-1.5 text-[13px] text-ink-3" role="status">
                    Zu „{{ searchedFor }}“ haben wir nichts gefunden. Probier es mit Straße und Ort, oder setz den Punkt einfach auf der Karte.
                </p>
                <div v-if="options?.places.length" class="mt-2 flex flex-wrap gap-2">
                    <button v-for="p in options.places" :key="p.name" type="button"
                        class="flex h-8 items-center rounded-full bg-surface-2 px-3 text-[13px] font-semibold text-ink-2 transition active:scale-[0.97]"
                        @click="usePlace(p)">
                        {{ p.name }}
                    </button>
                </div>
                <p v-if="errors.place_name" class="mt-1.5 text-[15px] text-danger">{{ errors.place_name }}</p>

                <button v-if="!mapOpen && !form.point" type="button" class="mt-2 text-[15px] font-semibold text-accent" @click="mapOpen = true">
                    Punkt auf der Karte setzen
                </button>
                <template v-else>
                    <PointMap v-model:point="form.point" :center="options?.center" :focus="focus" pick :label="form.place_name || null" class="mt-2 h-56 rounded-card" />
                    <p class="mt-1.5 text-[13px] text-ink-3">
                        {{ form.point ? 'Tippe woanders, um den Punkt zu verschieben.' : 'Tippe auf die Karte, um den Punkt zu setzen.' }}
                        Nur ein Punkt, keine Ortung. Sichtbar für eingeladene Freunde.
                        <button v-if="form.point" type="button" class="font-semibold text-accent" @click="form.point = null">Punkt entfernen</button>
                    </p>
                </template>
            </div>

            <!-- Ihr passt zusammen -->
            <div v-if="preview && (bars.length || preview.line)" class="rounded-card bg-surface-2 px-4 py-3">
                <p class="text-[15px] font-semibold text-ink">{{ bars.length ? 'Ihr passt zusammen' : 'So passt es in den Plan' }}</p>
                <div v-if="bars.length" class="mt-2 space-y-2">
                    <div v-for="b in bars" :key="b.name">
                        <div class="flex justify-between text-[13px] text-ink-3"><span>{{ b.name }} locker</span><span>{{ b.label }} /km</span></div>
                        <div class="relative mt-0.5 h-1.5 rounded-full bg-surface-3">
                            <span class="absolute inset-y-0 rounded-full" :class="b.name === 'Du' ? 'bg-accent' : 'bg-success'" :style="{ left: b.left, width: b.width }" />
                        </div>
                    </div>
                </div>
                <p v-if="preview.line" class="mt-2 text-[15px] text-ink-2">{{ preview.line }}</p>
            </div>

            <!-- Offener Lauf -->
            <label class="flex items-center gap-3 rounded-card bg-surface-2 px-4 py-3">
                <span class="min-w-0 flex-1">
                    <span class="block text-[17px] text-ink">Als offenen Lauf teilen</span>
                    <span class="block text-[13px] text-ink-3">Du bekommst einen Link für Laufclub oder Instagram. Mitlaufen geht dann auch ohne Zone3-Konto.</span>
                </span>
                <input v-model="form.is_open" type="checkbox" class="h-6 w-6 shrink-0 rounded-md border-line text-accent focus:ring-accent" />
            </label>

            <AppButton block size="lg" :disabled="!ready" :loading="sending" @click="send">
                {{ form.friends.length ? 'Einladung senden' : 'Lauf anlegen' }}
            </AppButton>
        </div>
    </AppSheet>
</template>
