<script setup>
/**
 * „Einheit teilen“ (Jan, 14.12.2026, Mockups „Zone3 Einheiten teilen“ 2, 3
 * und 6): ein Blatt für geplante und erledigte Einheiten. Oben die Karte,
 * darunter Freunde und Crews (nur freigeschaltete Konten), „Wer läuft mit?“
 * (das vorhandene „Zusammen laufen“) und Social Media: Story-Bild, Link und
 * das Teilen-Menü des Telefons.
 *
 * Alles kommt aus `GET shares.sheet`; geschickt wird über `shares.send`,
 * der Link über `shares.link`. Tempi des Absenders sind standardmäßig
 * verborgen (Jan).
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import axios from 'axios';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import Toggle from '@/Components/UI/Toggle.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';
import ShareMiniCard from '@/Components/Share/ShareMiniCard.vue';
import { STYLES, drawPlannedStory, drawPlanVsActual, drawSessionBanner, downloadBlob, typeColor } from '@/Composables/useSessionStory';
import { shareStory } from '@/Composables/useStoryImage';
import { useBold } from '@/Composables/useBold';
import { shareLink } from '@/Composables/useShareCard';
import { isNativeApp } from '@/Composables/useNativeApp';
import { clock, pace as fmtPace } from '@/Composables/useFormat';
import DetailStoryWizard from '@/Components/Share/DetailStoryWizard.vue';
import DetailTileArt from '@/Components/Share/DetailTileArt.vue';
import { usePreview } from '@/Composables/usePreview';

// Mutige Farben im Bild nur in der Vorschau (Jan, 23.12.2026).
const storyBold = useBold();

const props = defineProps({
    show: { type: Boolean, default: false },
    sessionId: { type: [Number, String], default: null },
    /** Direkt mit einem Teil öffnen: `story`. */
    start: { type: String, default: 'main' },
});
const emit = defineEmits(['close', 'meetup']);

const data = ref(null);
const failed = ref(false);
const view = ref('main');
const notice = ref(null);

async function load() {
    data.value = null;
    failed.value = false;
    notice.value = null;
    view.value = props.start;
    try {
        const res = await axios.get(route('shares.sheet', props.sessionId));
        data.value = res.data;
    } catch {
        failed.value = true;
    }
}

watch(() => [props.show, props.sessionId], ([open]) => { if (open && props.sessionId) load(); }, { immediate: true });

const card = computed(() => data.value?.session ?? null);
const done = computed(() => data.value?.status === 'completed');

// „Mit Details“ nur für eine erledigte Einheit mit Aktivität, erst in der Vorschau (Jan, 30.12.2026).
const previewOn = usePreview();
const detailOn = computed(() => previewOn.value && done.value && !!data.value?.activity_id);
const detailOpen = ref(false);
const detailSource = ref(null);
const detailFailed = ref(false);
async function openDetail() {
    detailOpen.value = true;
    detailFailed.value = false;
    if (detailSource.value?.activity?.id === data.value.activity_id) return;
    detailSource.value = null;
    try {
        const res = await axios.get(route('activities.share-detail', data.value.activity_id));
        detailSource.value = res.data;
    } catch {
        detailFailed.value = true;
    }
}
const meta = computed(() => [card.value?.date_label, data.value?.first].filter(Boolean).join(' · '));
const hasFriends = computed(() => (data.value?.friends?.length ?? 0) + (data.value?.crews?.length ?? 0) > 0);

/** Crews zuerst, dann Freunde — so steht es im Mockup. */
const people = computed(() => [
    ...(data.value?.crews ?? []).map((c) => ({ key: `c${c.id}`, id: c.id, crew: true, name: c.name, sub: `${c.members} Leute` })),
    ...(data.value?.friends ?? []).map((f) => ({ key: `f${f.id}`, id: f.id, crew: false, name: f.first, user: f })),
]);

const title = computed(() => ({
    main: done.value && !card.value?.sport_type && !['strength', 'core', 'mobility'].includes(card.value?.type) ? 'Lauf teilen' : 'Einheit teilen',
    story: 'Story-Bild',
    banner: 'Banner',
}[view.value]));

function close() {
    emit('close');
}

function back() {
    if (view.value === 'pick' && chosen.value.length) view.value = 'send';
    else view.value = 'main';
}

// ── An Freunde und Crews ────────────────────────────────────────────────
const picked = ref(new Set());
const note = ref('');
const offer = ref(true);
const meetTime = ref('');
const meetPlace = ref('');
const showPaces = ref(false);
const challenge = ref(false);
const sending = ref(false);

function openSend(person = null) {
    if (person) picked.value = new Set([person.key]);
    showPaces.value = !!data.value?.show_paces;
    view.value = picked.value.size ? 'send' : 'pick';
}

function toggle(person) {
    const next = new Set(picked.value);
    next.has(person.key) ? next.delete(person.key) : next.add(person.key);
    picked.value = next;
}

const chosen = computed(() => people.value.filter((p) => picked.value.has(p.key)));

async function send() {
    if (!chosen.value.length || sending.value) return;
    sending.value = true;
    notice.value = null;
    try {
        const body = {
            friends: chosen.value.filter((p) => !p.crew).map((p) => p.id),
            crews: chosen.value.filter((p) => p.crew).map((p) => p.id),
            note: note.value.trim() || null,
            show_paces: showPaces.value,
            challenge: challenge.value,
        };
        if (data.value.can_meet && offer.value) {
            body.meet = { time: meetTime.value || null, place: meetPlace.value.trim() || null };
        }
        await axios.post(route('shares.send', props.sessionId), body);
        const names = chosen.value.map((p) => (p.crew ? `Crew ${p.name}` : p.name));
        notice.value = `Geschickt an ${names.length > 2 ? `${names.slice(0, 2).join(', ')} und ${names.length - 2} weitere` : names.join(' und ')}.`;
        picked.value = new Set();
        note.value = '';
        view.value = 'main';
    } catch (e) {
        notice.value = e.response?.status === 429 ? 'Kurz warten, das war viel auf einmal.' : 'Das hat nicht geklappt. Versuch es noch einmal.';
    } finally {
        sending.value = false;
    }
}

// ── Link und Teilen-Menü ────────────────────────────────────────────────
const linking = ref(null);

async function link(menu) {
    linking.value = menu ? 'more' : 'link';
    notice.value = null;
    try {
        let url = data.value.link;
        if (!url) {
            const res = await axios.post(route('shares.link', props.sessionId), { open: true });
            url = res.data.url;
            data.value.link = url;
        }
        const how = await shareLink(url, { title: card.value.title, text: `${card.value.title} · mit Zone3`, menu });
        if (how === 'copied') notice.value = 'Link kopiert. Wer ihn öffnet, sieht deinen Vornamen und den Ablauf, keine Tempi.';
        if (how === 'failed') notice.value = url;
    } catch {
        notice.value = 'Der Link hat nicht geklappt. Versuch es noch einmal.';
    } finally {
        linking.value = null;
    }
}

async function closeLink() {
    try {
        await axios.post(route('shares.link', props.sessionId), { open: false });
        data.value.link = null;
        notice.value = 'Der Link ist geschlossen. Wer ihn hat, sieht nichts mehr.';
    } catch { notice.value = 'Das hat nicht geklappt.'; }
}

// ── Story-Bild ──────────────────────────────────────────────────────────
const style = ref('photo');
const ownPhoto = ref(null);
const storyPace = ref(true);
const storyCountdown = ref(true);
const preview = ref(null);
const blob = ref(null);
const drawing = ref(false);
const fileInput = ref(null);

let run = 0;
async function render() {
    if (!['story', 'banner'].includes(view.value) || !card.value) return;
    const mine = ++run;
    drawing.value = true;
    notice.value = null;
    try {
        let b;
        if (view.value === 'banner') {
            b = await drawSessionBanner(bannerSession.value, { steps: bannerSteps.value, badge: done.value ? 'Erledigt' : null });
        } else if (done.value) {
            const r = card.value.result ?? {};
            b = await drawPlanVsActual({
                title: card.value.title,
                planned_steps: card.value.steps,
                actual_parts: null,
                score: r.score ?? null,
                verdict: r.score == null ? null : (r.score >= 80 ? 'wie geplant' : 'teilweise'),
                color: typeColor(card.value),
                bold: storyBold.value,
                stats: [
                    r.distance_km ? { value: `${String(r.distance_km).replace('.', ',')} km` } : null,
                    r.moving_time ? { value: clock(r.moving_time) } : null,
                    r.pace_sec ? { value: `${fmtPace(r.pace_sec)} /km` } : null,
                ].filter(Boolean),
            });
        } else {
            b = await drawPlannedStory(card.value, {
                style: ownPhoto.value ? 'photo' : style.value,
                photo: ownPhoto.value,
                showPace: storyPace.value,
                countdown: storyCountdown.value ? data.value.countdown : null,
                bold: storyBold.value,
            });
        }
        if (mine !== run) return;
        if (preview.value) URL.revokeObjectURL(preview.value);
        blob.value = b;
        preview.value = URL.createObjectURL(b);
    } catch {
        if (mine === run) notice.value = 'Das Bild konnte nicht erstellt werden.';
    } finally {
        if (mine === run) drawing.value = false;
    }
}

watch(() => [view.value, style.value, ownPhoto.value, storyPace.value, storyCountdown.value, card.value], render);

// ── Banner (Jan, 22.12.2026): der Kopf der Einheit-Details als Bild ─────
/** Die Einheit so, wie `SessionHero` sie liest; erledigt mit den gelaufenen Zahlen. */
const bannerSession = computed(() => {
    const c = card.value;
    const r = done.value ? (c.result ?? {}) : null;
    return {
        ...c,
        sport_label: c.sport_type ? c.type_label : null,
        status: done.value ? 'completed' : 'planned',
        distance_km: r?.distance_km ?? c.distance_km,
        duration_min: r?.moving_time ? Math.round(r.moving_time / 60) : c.duration_min,
        pace_target: !storyPace.value ? null : (r ? (r.pace_sec ? fmtPace(r.pace_sec) : null) : c.pace_target),
    };
});
const bannerSteps = computed(() => (storyPace.value
    ? card.value.steps
    : (card.value.steps ?? []).map((st) => ({ ...st, pace_target: null, watts: null, pace_100m: null }))));

function pickStyle(key) {
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    ownPhoto.value = null;
    style.value = key;
}

function onPhoto(e) {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
    ownPhoto.value = URL.createObjectURL(file);
}

const filename = computed(() => (view.value === 'banner' ? 'zone3-banner.png' : (done.value ? 'zone3-geplant-gelaufen.png' : 'zone3-einheit.png')));

async function saveStory() {
    if (!blob.value) return;
    // In der App gibt es keinen Download-Ordner: „Bild sichern“ steht im Teilen-Menü.
    if (isNativeApp()) {
        await shareStory(blob.value, filename.value);
        return;
    }
    downloadBlob(blob.value, filename.value);
    notice.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

async function shareImage() {
    if (!blob.value) return;
    const how = await shareStory(blob.value, filename.value);
    if (how === 'downloaded') notice.value = 'Bild gespeichert. Du findest es in deinen Downloads.';
}

onBeforeUnmount(() => {
    if (preview.value) URL.revokeObjectURL(preview.value);
    if (ownPhoto.value) URL.revokeObjectURL(ownPhoto.value);
});

const resultLine = computed(() => {
    const r = card.value?.result;
    if (!r) return null;
    return [r.distance_km ? `${String(r.distance_km).replace('.', ',')} km` : null, r.moving_time ? clock(r.moving_time) : null,
        r.score != null ? `${r.score} von 100` : null].filter(Boolean).join(' · ');
});
</script>

<template>
    <AppSheet :show="show" tall @close="close">
        <template #header>
            <button v-if="view === 'send' || view === 'pick'" type="button" class="-ml-1 text-[17px] text-accent transition-opacity active:opacity-60" @click="back">Zurück</button>
            <div v-else-if="view === 'story' || view === 'banner'" class="flex items-center gap-3">
                <button type="button" class="-ml-1 text-[17px] text-accent transition-opacity active:opacity-60" @click="back">Zurück</button>
                <h2 class="text-[20px] font-bold text-ink">{{ title }}</h2>
            </div>
            <h2 v-else class="text-[20px] font-bold text-ink">{{ title }}</h2>
        </template>

        <div v-if="!data && !failed" class="flex justify-center py-16"><ZoneSpinner class="h-6 w-6 text-ink-3" /></div>
        <p v-else-if="failed" class="py-10 text-center text-[15px] text-ink-2">Das Teilen lädt gerade nicht. Versuch es gleich noch einmal.</p>

        <!-- 2 · Das Teilen-Blatt -->
        <div v-else-if="view === 'main'" class="space-y-4 pb-2" data-testid="share-sheet">
            <ShareMiniCard :card="card" :meta="done ? resultLine : meta" />

            <p v-if="notice" class="rounded-card bg-surface px-4 py-3 text-[15px] text-ink-2" role="status">{{ notice }}</p>

            <section v-if="hasFriends">
                <div class="mb-2 flex items-baseline justify-between">
                    <h3 class="text-[13px] font-semibold text-ink-3">An Freunde und Crews</h3>
                    <button type="button" class="text-[15px] text-accent active:opacity-60" @click="view = 'pick'">Alle</button>
                </div>
                <div class="no-scrollbar -mx-4 flex gap-1.5 overflow-x-auto px-4">
                    <button v-for="p in people.slice(0, 8)" :key="p.key" type="button"
                        class="flex w-[66px] shrink-0 flex-col items-center gap-1.5 transition active:scale-95" @click="openSend(p)">
                        <span v-if="p.crew" class="flex h-14 w-14 items-center justify-center rounded-full bg-[#5E5CE6] text-white">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-3A3.5 3.5 0 0 0 7 18.5V20M15 8a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm6 12v-1a3 3 0 0 0-2.25-2.9M16.5 5.2a3 3 0 0 1 0 5.6M3 20v-1a3 3 0 0 1 2.25-2.9M7.5 5.2a3 3 0 0 0 0 5.6" /></svg>
                        </span>
                        <UserAvatar v-else :user="p.user" size="lg" class="!h-14 !w-14" />
                        <span class="line-clamp-2 w-full text-center text-[12px] leading-tight text-ink hyphens-auto [overflow-wrap:anywhere]" lang="de">{{ p.name }}</span>
                    </button>
                </div>
            </section>

            <div v-if="data.can_meet" class="overflow-hidden rounded-card bg-surface">
                <button type="button" class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2.5 text-left transition-colors active:bg-surface-2" @click="emit('meetup')">
                    <svg class="h-6 w-6 shrink-0 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-3A3.5 3.5 0 0 0 7 18.5V20M15 8a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>
                    <span class="min-w-0 flex-1">
                        <span class="block text-[17px] text-ink">Wer läuft mit?</span>
                        <span class="block text-[13px] text-ink-3">Treffpunkt für Freunde oder die Crew</span>
                    </span>
                    <svg class="h-4 w-4 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                </button>
            </div>

            <section>
                <h3 class="mb-2 text-[13px] font-semibold text-ink-3">Social Media</h3>
                <div class="grid gap-2" :class="detailOn ? 'grid-cols-6' : 'grid-cols-4'">
                    <button type="button" :class="{ 'col-span-2': detailOn }" class="flex min-h-[76px] flex-col items-center justify-center gap-1.5 rounded-[14px] bg-surface text-[14px] font-medium text-ink transition active:scale-[0.97]" @click="view = 'story'">
                        <svg class="h-6 w-6 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3.5" y="3.5" width="17" height="17" rx="4" /><circle cx="9" cy="9" r="1.8" /><path stroke-linecap="round" stroke-linejoin="round" d="m4 17 5-5 4 4 3-3 4 4" /></svg>
                        Story-Bild
                    </button>
                    <button type="button" :class="{ 'col-span-2': detailOn }" class="flex min-h-[76px] flex-col items-center justify-center gap-1.5 rounded-[14px] bg-surface text-[14px] font-medium text-ink transition active:scale-[0.97]" @click="view = 'banner'">
                        <svg class="h-6 w-6 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2.5" y="5" width="19" height="14" rx="4" /><path stroke-linecap="round" d="M7 15.5v-1.5M10.5 15.5V11M14 15.5V11M17.5 15.5v-1.5" /></svg>
                        Banner
                    </button>
                    <button v-if="detailOn" type="button" data-testid="detail-tile"
                        class="relative col-span-2 flex min-h-[76px] flex-col items-center justify-center gap-1.5 rounded-[14px] bg-surface px-1 text-[14px] font-medium text-ink transition active:scale-[0.97]"
                        @click="openDetail">
                        <DetailTileArt class="h-[34px] w-6 rounded-[4px]" :color="card ? typeColor(card) : undefined" />
                        <span class="max-w-full truncate">Mit Details</span>
                        <span class="absolute -right-1 -top-1.5 rounded-full border-2 border-canvas bg-sport-interval px-1.5 py-px text-[9px] font-extrabold tracking-[0.04em] text-on-accent">NEU</span>
                    </button>
                    <button type="button" :class="{ 'col-span-3': detailOn }" class="flex min-h-[76px] flex-col items-center justify-center gap-1.5 rounded-[14px] bg-surface text-[14px] font-medium text-ink transition active:scale-[0.97] disabled:opacity-50" :disabled="!!linking" @click="link(false)">
                        <ZoneSpinner v-if="linking === 'link'" class="h-6 w-6 text-accent" />
                        <svg v-else class="h-6 w-6 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.2 10.8a3.8 3.8 0 0 0-5.4 0l-3 3a3.8 3.8 0 0 0 5.4 5.4l1.3-1.3m-.7-6.7 1.3-1.3a3.8 3.8 0 0 1 5.4 5.4l-3 3a3.8 3.8 0 0 1-5.4 0" /></svg>
                        Link
                    </button>
                    <button type="button" :class="{ 'col-span-3': detailOn }" class="flex min-h-[76px] flex-col items-center justify-center gap-1.5 rounded-[14px] bg-surface text-[14px] font-medium text-ink transition active:scale-[0.97] disabled:opacity-50" :disabled="!!linking" @click="link(true)">
                        <ZoneSpinner v-if="linking === 'more'" class="h-6 w-6 text-accent" />
                        <svg v-else class="h-6 w-6 text-accent" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5.5" cy="12" r="1.9" /><circle cx="12" cy="12" r="1.9" /><circle cx="18.5" cy="12" r="1.9" /></svg>
                        Mehr
                    </button>
                </div>
                <p class="mt-2 text-[13px] leading-snug text-ink-3">
                    „Mehr“ ist das Teilen-Menü deines Telefons (WhatsApp, Signal, Mail …). Wer den Link öffnet, sieht deinen Vornamen und den Ablauf, keine Tempi.
                </p>
                <button v-if="data.link" type="button" class="mt-1 text-[13px] font-semibold text-ink-2 underline" @click="closeLink">Link schließen</button>
            </section>
        </div>

        <!-- Auswahl: alle Freunde und Crews -->
        <div v-else-if="view === 'pick'" class="pb-2">
            <ul class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <li v-for="p in people" :key="p.key">
                    <button type="button" class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2 text-left transition-colors active:bg-surface-2" @click="toggle(p)">
                        <span v-if="p.crew" class="flex h-9 w-9 items-center justify-center rounded-full bg-[#5E5CE6] text-[13px] font-bold text-white">C</span>
                        <UserAvatar v-else :user="p.user" size="md" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[17px] text-ink">{{ p.crew ? `Crew ${p.name}` : p.name }}</span>
                            <span v-if="p.sub" class="block text-[13px] text-ink-3">{{ p.sub }}</span>
                        </span>
                        <span class="flex h-6 w-6 items-center justify-center rounded-full border-2"
                            :class="picked.has(p.key) ? 'border-accent bg-accent text-on-accent' : 'border-line-strong'">
                            <svg v-if="picked.has(p.key)" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 12.5 4.5 4.5L19 7.5" /></svg>
                        </span>
                    </button>
                </li>
            </ul>
            <AppButton class="mt-4" block :disabled="!chosen.length" @click="view = 'send'">Weiter</AppButton>
        </div>

        <!-- 3 · An Freunde senden -->
        <div v-else-if="view === 'send'" class="space-y-4 pb-2" data-testid="share-send">
            <h2 class="text-[28px] font-extrabold leading-tight tracking-[-0.03em] text-ink">An Freunde senden</h2>
            <div class="flex flex-wrap items-center gap-2">
                <span v-for="p in chosen" :key="p.key" class="inline-flex items-center gap-1.5 rounded-full bg-surface py-1.5 pl-1.5 pr-3 text-[15px] text-ink">
                    <span v-if="p.crew" class="flex h-[26px] w-[26px] items-center justify-center rounded-full bg-[#5E5CE6] text-[11px] font-bold text-white">C</span>
                    <UserAvatar v-else :user="p.user" size="sm" class="!h-[26px] !w-[26px]" />
                    {{ p.crew ? `Crew ${p.name}` : p.name }}
                </span>
                <button type="button" class="px-2 py-1.5 text-[15px] text-accent active:opacity-60" @click="view = 'pick'">+ Hinzufügen</button>
            </div>

            <ShareMiniCard :card="card" :meta="meta" />

            <label class="block">
                <span class="mb-1.5 block text-[13px] text-ink-2">Dein Satz dazu (freiwillig)</span>
                <textarea v-model="note" rows="2" maxlength="280"
                    class="w-full resize-none rounded-[12px] border-0 bg-surface px-3 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                    placeholder="Sonntag Schwelle am Maschsee. Wer kommt mit?" />
            </label>

            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <div v-if="data.can_meet" class="px-4 py-3">
                    <div class="flex items-center gap-3">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[17px] text-ink">Mitlaufen anbieten</span>
                            <span class="block text-[13px] text-ink-3">Treffpunkt und Uhrzeit wie bei „Zusammen laufen“</span>
                        </span>
                        <Toggle v-model="offer" label="Mitlaufen anbieten" />
                    </div>
                    <div v-if="offer" class="mt-3 flex gap-2">
                        <input v-model="meetTime" type="time" aria-label="Uhrzeit"
                            class="h-11 w-[108px] rounded-field border-0 bg-surface-2 px-3 text-[17px] text-ink focus:ring-2 focus:ring-accent" />
                        <input v-model="meetPlace" type="text" maxlength="80" placeholder="Treffpunkt" aria-label="Treffpunkt"
                            class="h-11 min-w-0 flex-1 rounded-field border-0 bg-surface-2 px-3 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent" />
                    </div>
                </div>
                <div class="flex items-center gap-3 px-4 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[17px] text-ink">Meine Tempi zeigen</span>
                        <span class="block text-[13px] text-ink-3">Aus: Freunde sehen den Ablauf in Zonen</span>
                    </span>
                    <Toggle v-model="showPaces" label="Meine Tempi zeigen" />
                </div>
                <div v-if="!done" class="flex items-center gap-3 px-4 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[17px] text-ink">Als Herausforderung</span>
                        <span class="block text-[13px] text-ink-3">Wer sie übernimmt, sieht danach, wie genau ihr sie getroffen habt</span>
                    </span>
                    <Toggle v-model="challenge" label="Als Herausforderung" />
                </div>
            </div>

            <p v-if="notice" class="text-[15px] text-danger">{{ notice }}</p>
            <AppButton block size="lg" :loading="sending" :disabled="!chosen.length" @click="send">Senden</AppButton>
        </div>

        <!-- 6 · Story-Bild -->
        <div v-else-if="view === 'story'" class="space-y-4 pb-2" data-testid="share-story">
            <div class="flex justify-center">
                <div class="relative aspect-[9/16] w-[228px] overflow-hidden rounded-[16px] bg-surface-2">
                    <img v-if="preview" :src="preview" alt="Vorschau des Story-Bilds" class="h-full w-full object-cover" />
                    <div v-if="drawing" class="absolute inset-0 flex items-center justify-center bg-black/20"><ZoneSpinner class="h-6 w-6 text-white" /></div>
                </div>
            </div>

            <template v-if="!done">
                <div class="flex flex-wrap justify-center gap-1.5" role="radiogroup" aria-label="Vorlage">
                    <button v-for="s in STYLES" :key="s.key" type="button" role="radio" :aria-checked="!ownPhoto && style === s.key"
                        class="rounded-full px-3.5 py-1.5 text-[14px] transition active:scale-95"
                        :class="!ownPhoto && style === s.key ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="pickStyle(s.key)">{{ s.label }}</button>
                    <button type="button" class="rounded-full px-3.5 py-1.5 text-[14px] transition active:scale-95"
                        :class="ownPhoto ? 'bg-accent text-on-accent' : 'bg-surface text-ink'" @click="fileInput?.click()">Eigenes Foto</button>
                    <input ref="fileInput" type="file" accept="image/*" class="hidden" @change="onPhoto" />
                </div>
                <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                    <div class="flex min-h-[52px] items-center gap-3 px-4 py-2">
                        <span class="flex-1 text-[17px] text-ink">Tempo zeigen</span>
                        <Toggle v-model="storyPace" label="Tempo zeigen" />
                    </div>
                    <div v-if="data.countdown" class="flex min-h-[52px] items-center gap-3 px-4 py-2">
                        <span class="flex-1 text-[17px] text-ink">Countdown zum Rennen</span>
                        <Toggle v-model="storyCountdown" label="Countdown zum Rennen" />
                    </div>
                </div>
                <p v-if="ownPhoto" class="text-[13px] text-ink-3">Dein Foto bleibt auf dem Gerät, nur das fertige Bild teilst du.</p>
            </template>

            <p v-if="notice" class="text-[13px] text-ink-2">{{ notice }}</p>
            <div class="flex gap-2.5">
                <AppButton variant="secondary" block :disabled="!blob || drawing" @click="saveStory">Sichern</AppButton>
                <AppButton block :disabled="!blob || drawing" @click="shareImage">Teilen</AppButton>
            </div>
        </div>

        <!-- Banner: der Kopf der Einheit-Details als Bild -->
        <div v-else-if="view === 'banner'" class="space-y-4 pb-2" data-testid="share-banner">
            <div class="relative flex min-h-[200px] items-center justify-center">
                <img v-if="preview" :src="preview" alt="Vorschau des Banners" class="w-full" />
                <div v-if="drawing" class="absolute inset-0 flex items-center justify-center"><ZoneSpinner class="h-6 w-6 text-ink-3" /></div>
            </div>
            <div class="divide-y divide-line overflow-hidden rounded-card bg-surface">
                <div class="flex min-h-[52px] items-center gap-3 px-4 py-2">
                    <span class="flex-1 text-[17px] text-ink">Tempo zeigen</span>
                    <Toggle v-model="storyPace" label="Tempo zeigen" />
                </div>
            </div>
            <p class="text-[13px] leading-snug text-ink-3">Die Ecken sind durchsichtig: Im Teilen-Menü „Kopieren“ wählen und in der Instagram-Story als Sticker einfügen.</p>
            <p v-if="notice" class="text-[13px] text-ink-2">{{ notice }}</p>
            <div class="flex gap-2.5">
                <AppButton variant="secondary" block :disabled="!blob || drawing" @click="saveStory">Sichern</AppButton>
                <AppButton block :disabled="!blob || drawing" @click="shareImage">Teilen</AppButton>
            </div>
        </div>
    </AppSheet>
    <DetailStoryWizard v-if="detailOn" :show="show && detailOpen" :source="detailSource" :failed="detailFailed" @close="detailOpen = false" />
</template>
