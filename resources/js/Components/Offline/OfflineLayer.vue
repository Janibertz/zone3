<script setup>
import { computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AppSheet from '@/Components/UI/AppSheet.vue';
import { useOffline } from '@/Composables/useOffline';

/**
 * Offline-Chip, Warteschlange und „Wieder online“ (Mockup „Zone3 Wartung
 * und Offline“, Boards D, F, G, H, I und Desktop). Hängt einmal im Layout.
 */
const page = usePage();
const o = useOffline();

onMounted(() => { if (page.props.auth?.user?.id) o.start(page.props.auth.user.id); });

const clock = (iso) => (iso ? new Date(iso).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) : '');
const day = (iso) => {
    const d = new Date(iso);
    const today = new Date();
    if (d.toDateString() === today.toDateString()) return `heute, ${clock(iso)}`;
    return d.toLocaleDateString('de-DE', { weekday: 'short', day: 'numeric', month: 'numeric' }) + `, ${clock(iso)}`;
};

const count = (n, one, many) => (n === 1 ? one : `${n} ${many}`);
const reasonLabel = computed(() => {
    if (o.savedReason.value === 'maintenance') return 'Wartung';
    if (o.serverDown.value || o.savedReason.value === 'server') return 'Nicht erreichbar';
    return 'Offline';
});
const chip = computed(() => {
    if (o.offline.value) {
        return { dot: 'bg-[#9A97A8]', text: `${reasonLabel.value} · Stand ${clock(o.stand.value)}` };
    }
    if (o.open.value.length) return { dot: 'bg-[#FF4D6D]', text: count(o.open.value.length, '1 Eintrag offen', 'Einträge offen') };
    if (o.waiting.value.length) return { dot: 'bg-[#FFC21A]', text: count(o.waiting.value.length, '1 Eintrag wartet', 'Einträge warten') };
    return null;
});
const desk = computed(() => {
    const n = o.waiting.value.length;
    return n ? count(n, '1 Eintrag wartet', 'Einträge warten') : 'nichts wartet';
});

const title = computed(() => (o.offline.value ? 'Wartet auf Netz' : (o.open.value.length ? 'Nicht übertragen' : 'Wartet auf Netz')));
const subtitle = computed(() => (o.offline.value
    ? (reasonLabel.value === 'Nicht erreichbar'
        ? `Zone3 antwortet gerade nicht · Stand ${clock(o.stand.value)}`
        : `${reasonLabel.value} · gespeicherter Stand von ${clock(o.stand.value)}`)
    : null));

const tone = { wellbeing: 'bg-sport-strength', strength: 'bg-sport-strength', complete: 'bg-sport-easy', rate: 'bg-sport-easy' };
const NEEDS_NET = ['Coach-Chat und Vorschläge', 'Plan ändern, verschieben, löschen', 'Workouts bauen, Freunde, Crew', 'Fahrten mit Zone3 Ride'];

const fmt = (v) => Object.entries(v ?? {}).map(([k, n]) => `${k} ${n}`).join(' · ');
</script>

<template>
    <!-- Chip: am Telefon über der Leiste, ab lg als Kasten unten rechts (in der Seitenleiste lag er auf dem Konto). -->
    <button v-if="chip" type="button" data-offline-chip
        class="fixed left-1/2 z-40 flex h-9 -translate-x-1/2 items-center gap-2 whitespace-nowrap rounded-full bg-[#2A2A36] px-3.5 text-[12px] font-black text-[#F5F1EA] shadow-[0_6px_20px_rgba(0,0,0,.35)] lg:hidden"
        style="bottom: calc(env(safe-area-inset-bottom) + 84px)" @click="o.sheetOpen.value = true">
        <span class="h-2 w-2 rounded-full" :class="chip.dot" />{{ chip.text }}
    </button>
    <button v-if="chip" type="button" data-offline-box
        class="fixed bottom-6 right-6 z-40 hidden w-[220px] rounded-[18px] bg-[#1C1C26] px-3.5 py-3 text-left text-[#F5F1EA] lg:block"
        @click="o.sheetOpen.value = true">
        <span class="flex items-center gap-2 text-[13px] font-black"><span class="h-2 w-2 rounded-full" :class="chip.dot" />{{ o.offline.value ? reasonLabel : 'Einträge' }}</span>
        <span class="mt-1 block text-[12px] leading-snug text-[#B9B6C6]">{{ o.offline.value ? `Stand ${clock(o.stand.value)} · ` : '' }}{{ o.open.value.length ? count(o.open.value.length, '1 offen', 'offen') : desk }}</span>
    </button>

    <!-- Wieder online (Board G) -->
    <Transition enter-from-class="-translate-y-6 opacity-0" leave-to-class="-translate-y-6 opacity-0" enter-active-class="transition ease-out-strong duration-300" leave-active-class="transition ease-out-strong duration-200">
        <div v-if="o.toast.value" role="status" data-online-toast
            class="fixed inset-x-4 top-[calc(env(safe-area-inset-top)+10px)] z-[60] mx-auto flex max-w-sm items-center gap-3 rounded-[22px] bg-[#0B0B12] px-3.5 py-3 text-[#F5F1EA] shadow-[0_10px_30px_rgba(0,0,0,.25)] ring-1 ring-white/15 lg:inset-x-auto lg:bottom-28 lg:right-6 lg:top-auto lg:w-[340px]">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" :class="o.toast.value.info ? 'bg-[#3A3A48]' : 'bg-[#2BD67B]'">
                <svg v-if="o.toast.value.info" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="#F5F1EA" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M2 8.5a15 15 0 0 1 20 0M5.5 12a10 10 0 0 1 13 0M9 15.5a5 5 0 0 1 6 0M12 19h.01M3 3l18 18" /></svg>
                <svg v-else class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="#0B0B12" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>
            </span>
            <span><span class="block text-[15px] font-black">{{ o.toast.value.title }}</span><span class="block text-[13px] text-[#B9B6C6]">{{ o.toast.value.sub }}</span></span>
        </div>
    </Transition>

    <!-- Warteschlange (Boards F, H, I) -->
    <AppSheet dialog :show="o.sheetOpen.value" :title="title" :subtitle="subtitle" @close="o.sheetOpen.value = false">
        <div class="flex flex-col gap-4" data-offline-sheet>
            <div v-if="!o.entries.value.length" class="rounded-[18px] bg-surface-2 px-4 py-3.5 text-[15px] text-ink-2">
                Nichts wartet. Was du ohne Netz einträgst, steht hier, bis es übertragen ist.
            </div>

            <div v-for="e in o.entries.value" :key="e.id" class="rounded-[20px] bg-surface-2 p-4"
                :class="e.state === 'failed' ? 'outline-dashed outline-2 outline-[#FF4D6D]' : ''">
                <div class="flex items-center gap-3">
                    <span class="h-9 w-9 shrink-0 rounded-[12px]" :class="tone[e.kind] ?? 'bg-sport-easy'" />
                    <div class="min-w-0 flex-1">
                        <div class="text-[15px] font-black">{{ e.label }}</div>
                        <div class="truncate text-[13px] text-ink-3">{{ e.sub ? `${e.sub} · ` : '' }}{{ day(e.at) }}</div>
                    </div>
                    <span class="shrink-0 rounded-full px-2.5 py-1 text-[12px] font-black"
                        :class="e.state === 'waiting' ? 'bg-[#FFC21A]/25 text-ink' : 'bg-[#FF4D6D]/20 text-ink'">
                        {{ e.state === 'waiting' ? 'wartet' : (e.state === 'conflict' ? 'Wahl' : 'offen') }}
                    </span>
                </div>

                <template v-if="e.state === 'conflict'">
                    <p class="mt-3 text-[15px] leading-snug">Für diesen Tag war schon eine Tagesform eingetragen{{ e.conflict?.at ? ` (${clock(e.conflict.at)})` : '' }}. Welche soll gelten?</p>
                    <button type="button" class="mt-3 block w-full -rotate-1 rounded-[18px] bg-[#C6F432] px-4 py-3 text-left text-[#0B0B12]" @click="o.resolveConflict(e, true)">
                        <span class="block text-[12px] font-black">Diese · {{ clock(e.at) }} · ohne Netz</span>
                        <span class="block text-[16px] font-black">{{ e.conflict?.mine ? fmt(e.conflict.mine) : 'Diesen Eintrag nehmen' }}</span>
                    </button>
                    <button type="button" class="mt-2 block w-full rounded-[18px] bg-surface px-4 py-3 text-left" @click="o.resolveConflict(e, false)">
                        <span class="block text-[12px] font-black text-ink-3">Die andere{{ e.conflict?.at ? ` · ${clock(e.conflict.at)}` : '' }}</span>
                        <span class="block text-[16px] font-black">{{ e.conflict?.theirs ? fmt(e.conflict.theirs) : 'Den anderen behalten' }}</span>
                    </button>
                </template>

                <template v-else-if="e.state === 'failed'">
                    <p class="mt-3 text-[15px] leading-snug">{{ e.reason }}</p>
                    <button v-if="e.keep" type="button" class="mt-3 h-12 w-full rounded-full bg-accent text-[15px] font-black text-on-accent" @click="o.keepAsOwn(e)">Als eigene Einheit behalten</button>
                    <button type="button" class="mt-2 h-12 w-full rounded-full bg-surface text-[15px] font-bold" @click="o.drop(e)">Verwerfen</button>
                </template>
            </div>

            <div>
                <div class="px-1 pb-1.5 text-[12px] font-extrabold text-ink-3">Braucht Internet</div>
                <div class="flex flex-col gap-2.5 rounded-[20px] bg-surface-2 px-4 py-3.5 text-[15px] text-ink-2">
                    <div v-for="n in NEEDS_NET" :key="n">{{ n }}</div>
                </div>
                <p class="mt-3 px-1 text-[13px] leading-snug text-ink-3">Läufe kommen ohnehin von der Uhr, sobald sie synchronisiert. Einträge älter als sieben Tage schicken wir nicht mehr ab.</p>
            </div>
        </div>
    </AppSheet>
</template>
