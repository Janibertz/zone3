<script setup>
import { computed, ref } from 'vue';
import { keepUnits } from '@/Composables/useFormat';
import QuickCalculator from '@/Components/Landing/Calm/QuickCalculator.vue';

/**
 * „Was hast du vor?“ auf der ruhigen Startseite (Jan, 01.01.2027, Mockup
 * „Ruhige Startseite“): vier Kacheln, je eine Antwort darunter. Die Antwort
 * verspricht nur, was der Plan tut (Einsteiger vier Wochen locker,
 * Kennenlernlauf im ersten Plan, 80/20 in Minuten, jede vierte Woche leichter,
 * Leiter vom Renntag rückwärts, Backyard).
 *
 * Gewählt ist anfangs „Anfangen“; gezählt wird erst ein Tipp. Die Wahl geht
 * nur als `?ref=start-<ziel>` an die Anmeldung (Jan: Vorauswahl im
 * Onboarding später), `pick` meldet sie der Seite für den Knopf oben.
 */
const emit = defineEmits(['pick']);

const GOALS = {
    anfangen: {
        title: 'Anfangen', hint: 'Ganz neu oder nach einer Pause', c: 'easy',
        h: 'Erst locker. Dann mehr.',
        p: 'Läufst du noch gar nicht oder nur wenig, gibt es die ersten vier Wochen nur lockere Läufe. Dein erster Plan beginnt mit einem kurzen Lauf zum Kennenlernen. Danach wächst der Plan mit dir, an den Tagen, die du frei hast.',
        mini: [0, 30, 0, 35, 0, 0, 45], b: 'So anfangen',
    },
    schneller: {
        title: 'Schneller werden', hint: '5\u00A0km bis Halbmarathon', c: 'tempo',
        h: 'Dein Tempo, nicht ein Tempo.',
        p: 'Aus einer Bestzeit oder deinen Läufen rechnet Zone3 deine Tempi. 80 % locker, 20 % hart, in Minuten gezählt. Jede vierte Woche ist leichter.',
        calc: true, b: 'Mit diesem Ziel starten',
    },
    marathon: {
        title: 'Marathon', hint: '42,195 km bis zum Renntag', c: 'race',
        h: 'Vom Renntag rückwärts.',
        p: 'Der lange Lauf wächst Woche für Woche bis zu seinem längsten, jede vierte Woche ist leichter, die letzten Wochen wird es ruhiger. So stehst du frisch am Start.',
        mini: [0, 50, 40, 60, 0, 45, 150], hard: [1], b: 'Marathonplan starten',
    },
    ultra: {
        title: 'Ultra', hint: 'Backyard oder eigene Strecke', c: 'bike',
        h: 'Zeit auf den Beinen.',
        p: 'Für den Backyard Ultra: lange lockere Läufe, zwei lange Tage hintereinander und Proberunden im Stundentakt, 6,7 km pro Stunde. Oder deine eigene Strecke.',
        mini: [0, 45, 0, 50, 0, 120, 150], b: 'Ultra starten',
    },
};

const shown = ref('anfangen');
const answer = computed(() => GOALS[shown.value]);
const bars = computed(() => {
    const a = answer.value;
    if (!a.mini) return [];
    const max = Math.max(...a.mini);
    return a.mini.map((v, i) => ({ free: !v, hard: (a.hard ?? []).includes(i), h: `${Math.max(18, (v / max) * 100)}%` }));
});

function pick(key) {
    shown.value = key;
    emit('pick', key);
}

const startHref = computed(() => `${route('login')}?ref=start-${shown.value}`);
</script>

<template>
    <div data-landing-goal>
        <div class="tiles">
            <button
                v-for="(g, key) in GOALS"
                :key="key"
                type="button"
                class="tile"
                :class="{ on: shown === key }"
                :style="{ '--c': `var(--z-${g.c})` }"
                :aria-pressed="shown === key"
                :data-goal="key"
                @click="pick(key)"
            >
                <i class="pt" />
                <span><b>{{ g.title }}</b><br /><small>{{ keepUnits(g.hint) }}</small></span>
            </button>
        </div>
        <div :key="shown" class="antwort" :style="{ '--c': `var(--z-${answer.c})` }" :data-goal-answer="shown" aria-live="polite">
            <div>
                <h3>{{ answer.h }}</h3>
                <p>{{ keepUnits(answer.p) }}</p>
            </div>
            <div class="rechts">
                <div v-if="bars.length" class="mini" aria-hidden="true">
                    <i v-for="(bar, i) in bars" :key="i" :class="{ f: bar.free, h: bar.hard }" :style="bar.free ? null : { height: bar.h }" />
                </div>
                <QuickCalculator v-if="answer.calc" />
                <div class="row">
                    <a class="btn" :href="startHref" data-goal-cta>{{ answer.b }}</a>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.tiles { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 22px; }
.tile {
    appearance: none; border: 0; text-align: left; cursor: pointer; border-radius: 22px; padding: 16px 14px 14px;
    min-height: 118px; min-width: 0; display: flex; flex-direction: column; justify-content: space-between;
    background: rgb(var(--z-surface)); color: rgb(var(--z-ink)); font: inherit;
    transition: transform .25s cubic-bezier(0.23, 1, 0.32, 1), background-color .25s cubic-bezier(0.23, 1, 0.32, 1);
}
.tile b { font-size: 20px; font-weight: 900; letter-spacing: -.03em; line-height: 1.05; hyphens: manual; overflow-wrap: normal; word-break: normal; }
.tile small { font-size: 13px; line-height: 1.3; color: rgb(var(--z-ink-3)); font-weight: 600; }
.tile .pt { width: 14px; height: 14px; border-radius: 5px; background: rgb(var(--c)); }
.tile.on { background: rgb(var(--c)); color: rgb(var(--z-on-accent)); transform: rotate(-1.5deg) scale(1.02); }
.tile.on small { color: rgb(var(--z-on-accent) / .7); }
.tile.on .pt { background: rgb(var(--z-on-accent)); }
.tile:focus-visible { outline: 3px solid rgb(var(--z-accent)); outline-offset: 3px; }

.antwort {
    margin-top: 14px; border-radius: 26px; padding: 22px; min-width: 0;
    background: rgb(var(--z-surface)); border: 3px solid rgb(var(--c));
    animation: lc-einw .4s cubic-bezier(0.23, 1, 0.32, 1);
}
.antwort > * { min-width: 0; }
.antwort h3 { font-size: 24px; font-weight: 900; letter-spacing: -.035em; line-height: 1.05; }
.antwort p { font-size: 16px; line-height: 1.5; color: rgb(var(--z-ink-2)); margin: 10px 0 16px; }
.mini { display: flex; align-items: flex-end; gap: 6px; height: 64px; margin: 4px 0 16px; }
.mini i { flex: 1; border-radius: 6px; background: rgb(var(--c)); }
.mini i.f { background: none; border: 2px dashed rgb(var(--z-border)); height: 12px; }
.mini i.h { background: rgb(var(--z-interval)); }
.row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.btn {
    display: inline-flex; align-items: center; justify-content: center; height: 56px; padding: 0 30px;
    border-radius: 999px; font-size: 17px; font-weight: 900; white-space: nowrap;
    background: rgb(var(--z-accent)); color: rgb(var(--z-on-accent));
    box-shadow: 0 10px 30px rgb(var(--z-accent) / .35);
    transition: transform .2s cubic-bezier(0.23, 1, 0.32, 1);
}
.btn:active { transform: scale(.97); }
@keyframes lc-einw { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }

@media (min-width: 900px) {
    .tiles { grid-template-columns: repeat(4, 1fr); gap: 14px; }
    .tile { min-height: 160px; padding: 20px; }
    .tile b { font-size: 26px; }
    .antwort { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; align-items: center; padding: 30px; }
    .antwort h3 { font-size: 32px; }
}
@media (max-width: 340px) { .tile b { font-size: 18px; } }
@media (prefers-reduced-motion: reduce) {
    .tile, .btn { transition: none; }
    .tile.on { transform: none; }
    .antwort { animation: none; }
}
</style>
