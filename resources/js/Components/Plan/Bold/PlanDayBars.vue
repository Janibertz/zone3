<script setup>
/**
 * Eine Woche des Plans als Balken je Tag im mutigen Design (Telefon, Board
 * „Plan“, Jan 23.12.2026): links der Wochentag, daneben je Einheit ein Balken,
 * dessen Breite ihrer Dauer folgt.
 *
 *   erledigt   voll in der Farbe der Einheit, dunkle Schrift, Haken
 *   heute      voll in der Farbe, Ring, Minuten
 *   geplant    Karte mit Farbkante links, Minuten
 *   verpasst   wie geplant, blass, „verpasst“
 *   Ruhetag, frei, ausgelassen   gestrichelter Rahmen
 *   Pause      gestreift
 *
 * Welche Tage und Einheiten in der Woche stehen, rechnet die Planseite
 * (`boldWeeks`). Ziehen auf einen anderen Tag geht wie in der alten Liste
 * (`drag-start`, `data-drop-date`); Auslassen und Löschen stehen in den Details.
 */
defineProps({
    /** [{ date, label, isToday, drop, items: [{ id, kind, text, right, width, dot, session, draggable }] }] */
    days:       { type: Array, required: true },
    /** Tag, über dem gerade gezogen wird. */
    overDate:   { type: String, default: null },
    draggingId: { type: [Number, String], default: null },
});
defineEmits(['open', 'drag-start']);
</script>

<template>
    <div class="flex flex-col gap-[9px]" role="list">
        <div v-for="day in days" :key="day.date" role="listitem" :data-drop-date="day.drop ? day.date : null"
            class="flex items-start gap-3 rounded-[14px] transition"
            :class="overDate && overDate === day.date ? 'bg-accent-soft ring-2 ring-accent' : ''">
            <span class="flex h-10 w-[26px] shrink-0 items-center text-[15px] font-black" :class="day.isToday ? 'text-ink' : 'text-ink-3'">{{ day.label }}</span>
            <div class="flex min-w-0 flex-1 flex-col gap-[9px]">
                <template v-for="item in day.items" :key="item.id">
                    <component :is="item.session ? 'button' : 'div'" v-if="item.kind === 'rest' || item.kind === 'free' || item.kind === 'skipped' || item.kind === 'pause'"
                        :type="item.session ? 'button' : null"
                        class="flex h-10 w-full min-w-0 items-center rounded-[14px] px-3 text-left text-[14px] font-extrabold text-ink-3"
                        :class="item.kind === 'pause' ? 'bg-pause-stripes' : 'border-2 border-dashed border-line-strong'"
                        @click="item.session && $emit('open', item.session)">
                        <span class="truncate">{{ item.text }}</span>
                        <span v-if="item.changed" data-preview-changed class="ml-2 shrink-0 rounded-full bg-accent px-2 py-0.5 text-[11px] font-black text-on-accent">geändert</span>
                    </component>
                    <button v-else type="button" :data-bold-bar="item.kind"
                        class="relative flex h-10 min-w-0 max-w-full items-center justify-between gap-2 overflow-hidden whitespace-nowrap rounded-[14px] px-3 text-left text-[14px] font-extrabold transition-[transform,opacity] duration-150 ease-out-strong active:scale-[0.98]"
                        :class="[
                            item.kind === 'done' || item.kind === 'today' ? [item.dot, 'text-[#0B0B12]'] : 'bg-surface pl-5',
                            item.kind === 'today' ? 'ring-2 ring-ink ring-offset-[3px] ring-offset-canvas' : '',
                            item.kind === 'missed' ? 'text-ink-3' : item.kind === 'open' ? 'text-ink' : '',
                            draggingId === item.id ? 'opacity-40' : '',
                        ]"
                        :style="{ width: item.width + '%', minWidth: 'min(215px, 100%)', WebkitTouchCallout: item.draggable ? 'none' : null }"
                        @click="$emit('open', item.session)"
                        @touchstart="item.draggable && $emit('drag-start', $event, item.session)"
                        @mousedown="item.draggable && $emit('drag-start', $event, item.session)"
                        @contextmenu="item.draggable && $event.preventDefault()">
                        <i v-if="item.kind === 'open' || item.kind === 'missed'" aria-hidden="true" class="absolute inset-y-0 left-0 w-2" :class="[item.dot, item.kind === 'missed' ? 'opacity-50' : '']" />
                        <span class="min-w-0 truncate">{{ item.text }}</span>
                        <span v-if="item.changed" data-preview-changed class="shrink-0 rounded-full bg-accent px-2 py-0.5 text-[11px] font-black text-on-accent">geändert</span>
                        <svg v-if="item.kind === 'done'" class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-label="erledigt"><path d="M4 12l5 5L20 6" /></svg>
                        <span v-else-if="item.right" class="shrink-0 font-black tabular-nums" :class="item.kind === 'missed' ? 'text-[12px] font-bold' : ''">{{ item.right }}</span>
                    </button>
                </template>
            </div>
        </div>
    </div>
</template>
