<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Face from './Face.vue';
import { agoLabel, dayLabel, weekRange } from '@/Composables/useFriends';
import { keepUnits } from '@/Composables/useFormat';

/**
 * Die Woche der Crew im mutigen Design (Board „Crew“): eine Karte in der
 * Radfarbe mit dem Wochenziel, dem Balken und allen Mitgliedern, darunter der
 * Chat als Zeile und die letzten Wochen als Kacheln. Zahlen und Sätze kommen
 * wie im alten Stand aus `Crews::page()`.
 */
const props = defineProps({
    crew:    { type: Object, required: true },
    week:    { type: Object, required: true },
    people:  { type: Array, default: () => [] },
    history: { type: Array, default: () => [] },
    chat:    { type: Object, required: true },
    unread:  { type: Number, default: 0 },
    line:    { type: String, default: '' },
    cardOf:  { type: Function, required: true },
});

defineEmits(['chat', 'cheer', 'share']);

const counts = computed(() => props.week.pct !== null);

const sticker = computed(() => {
    if (!counts.value) return null;
    if (props.week.reached) return 'Ziel geschafft';
    const n = props.week.need;
    return n > 0 ? `Noch ${n} ${n === 1 ? 'Einheit' : 'Einheiten'}` : null;
});

const fill = computed(() => Math.max(0, Math.min(100, props.week.pct ?? 0)));

function nextLine(p) {
    return p.next ? `Als Nächstes: ${dayLabel(p.next.date)}, ${keepUnits(p.next.title || p.next.label)}` : null;
}
</script>

<template>
    <section class="relative rounded-[28px] bg-sport-bike px-[18px] py-[18px] text-[#0B0B12]" aria-label="Wochenziel" data-testid="bold-crew-week">
        <p class="text-[11px] font-black uppercase tracking-[0.08em] opacity-75">Wochenziel {{ week.target }}&nbsp;%</p>

        <template v-if="counts">
            <span v-if="sticker" class="absolute right-4 top-5 rotate-6 rounded-[10px] bg-sport-long px-3 py-1.5 text-[13px] font-black motion-reduce:rotate-0">{{ sticker }}</span>
            <p class="mt-1 font-rounded font-black leading-none tracking-[-0.05em]">
                <span class="text-[88px] max-[359px]:text-[72px]">{{ week.pct }}</span><span class="text-[36px]">%</span>
            </p>
            <div class="relative mt-2 h-3.5 rounded-full bg-[#0B0B12]/25" role="img" :aria-label="`${week.pct} Prozent, Ziel ${week.target} Prozent`">
                <span class="absolute inset-y-0 left-0 rounded-full bg-[#0B0B12] transition-[width] duration-500 ease-out-strong" :style="{ width: `${fill}%` }" />
                <span class="absolute -inset-y-1 w-[3px] rounded-full bg-white" :style="{ left: `calc(${Math.min(100, week.target)}% - 1.5px)` }" />
            </div>
            <p class="mt-2.5 text-[13px] font-extrabold">{{ week.done }} von {{ week.total }} Einheiten · bis Sonntag</p>
            <p v-if="line" class="text-[13px] font-bold opacity-75">{{ line }}</p>
        </template>
        <p v-else class="mt-2 text-[16px] font-extrabold leading-snug">{{ line }}</p>

        <ul class="mt-4 space-y-3.5">
            <li v-for="p in people" :key="p.id" class="flex items-center gap-3">
                <component :is="p.friend ? Link : 'span'" :href="p.friend ? route('friends.show', p.id) : undefined" class="shrink-0">
                    <Face :user="p" dark class="h-[38px] w-[38px] text-[13px]" />
                </component>
                <div class="min-w-0 flex-1">
                    <p class="flex items-baseline justify-between gap-2 text-[15px] font-black leading-tight">
                        <!-- Der Trennpunkt sitzt im linken Innenabstand von „Gründer“; bricht das Wort um,
                             rutscht er links aus dem Ausschnitt, und keine Zeile beginnt mit „·“.
                             Nur links beschnitten: bei 320 px steht „Gründer“ in der zweiten Zeile
                             breiter als die Namensspalte, unter der Zahl ist dort Platz. -->
                        <span class="min-w-0 [clip-path:inset(-999px_-999px_-999px_0)]" data-crew-name>
                            <span class="-ml-3 flex flex-wrap items-baseline">
                                <span class="min-w-0 pl-3 [overflow-wrap:anywhere]">{{ p.me ? 'Du' : p.first }}</span>
                                <span v-if="p.founder" data-crew-founder
                                    class="relative whitespace-nowrap pl-3 text-[12px] font-extrabold opacity-70 before:absolute before:left-0 before:w-3 before:text-center before:content-['·']">{{ p.me ? 'gegründet' : 'Gründer' }}</span>
                            </span>
                        </span>
                        <span class="shrink-0 whitespace-nowrap font-rounded">{{ p.total ? `${p.done} von ${p.total}` : 'ohne Plan' }}</span>
                    </p>
                    <div v-if="p.total" class="mt-1.5 flex gap-1" aria-hidden="true">
                        <span v-for="i in p.total" :key="i" class="h-2.5 flex-1 rounded-full" :class="i <= p.done ? 'bg-[#0B0B12]' : 'bg-[#0B0B12]/25'" />
                    </div>
                    <p v-if="nextLine(p)" class="mt-1 text-[12px] font-extrabold leading-snug opacity-75">{{ nextLine(p) }}</p>
                </div>
                <button v-if="cardOf(p)" type="button"
                    class="flex h-11 shrink-0 items-center rounded-full px-3.5 text-[13px] font-black transition active:scale-[0.97]"
                    :class="cardOf(p).cheered ? 'border-2 border-[#0B0B12]' : 'bg-[#0B0B12] text-white'"
                    @click="$emit('cheer', cardOf(p))">
                    {{ cardOf(p).cheered ? 'Angefeuert' : 'Anfeuern' }}
                </button>
            </li>
        </ul>

        <button v-if="counts" type="button" data-testid="crew-share-button"
            class="mt-4 flex h-11 items-center rounded-full border-2 border-[#0B0B12] px-4 text-[14px] font-black transition active:scale-[0.97]"
            @click="$emit('share')">Als Story teilen</button>
    </section>

    <button type="button" class="flex min-h-[64px] w-full items-center gap-3 rounded-[22px] bg-surface px-4 py-3 text-left transition active:scale-[0.99]"
        aria-label="Zum Chat" @click="$emit('chat')">
        <Face v-if="chat.last" :user="chat.last.author" class="h-10 w-10 shrink-0 text-[14px]" />
        <span class="min-w-0 flex-1">
            <span class="block text-[11px] font-black uppercase tracking-[0.08em] text-ink-3">Chat<template v-if="chat.last"> · {{ agoLabel(chat.last.at) }}</template></span>
            <span v-if="chat.last" class="line-clamp-2 text-[15px] font-bold leading-snug text-ink [overflow-wrap:anywhere]">{{ chat.last.author.me ? 'Du' : chat.last.author.first }}: {{ chat.last.text }}</span>
            <span v-else class="block text-[15px] font-bold text-ink-2">Noch keine Nachrichten. Schreib die erste.</span>
        </span>
        <span v-if="unread" class="flex h-6 min-w-6 shrink-0 items-center justify-center rounded-full bg-danger px-1.5 text-[13px] font-black text-white" :aria-label="`${unread} neu`">{{ unread }}</span>
    </button>

    <section v-if="history.length" aria-label="Letzte Wochen">
        <h2 class="mb-2.5 text-[22px] font-black leading-none tracking-[-0.03em] text-ink">Letzte Wochen</h2>
        <ul class="grid grid-cols-3 gap-2.5">
            <li v-for="w in history.slice(0, 6)" :key="w.from">
                <Link :href="route('friends.crews.week', [crew.id, w.from])"
                    class="flex h-full flex-col rounded-[20px] px-3 py-3 transition active:scale-[0.97]"
                    :class="w.reached ? 'bg-sport-long text-[#0B0B12]' : 'border-2 border-dashed border-ink/25 text-ink'">
                    <span class="text-[11px] font-black uppercase tracking-[0.04em] opacity-70">{{ weekRange(w.from, w.until) }}</span>
                    <span class="mt-1 font-rounded text-[24px] font-black leading-none tracking-[-0.03em]">{{ w.pct }}&nbsp;%</span>
                    <span class="mt-1 text-[12px] font-extrabold" :class="w.reached ? 'opacity-75' : 'text-ink-3'">{{ w.reached ? 'geschafft' : 'nicht gereicht' }}</span>
                </Link>
            </li>
        </ul>
    </section>
</template>
