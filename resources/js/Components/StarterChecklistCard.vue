<script setup>
import { isIosApp } from '@/Composables/useNativeApp';
/**
 * Einsteiger-Checkliste, fest oben auf „Heute“ (Jan, 07.11.2026).
 *
 * Die Haken kommen vom Server ({@see App\Services\StarterChecklist}) — der
 * Athlet hakt nichts selbst ab. Ganz schliessen geht erst, wenn alles
 * erledigt ist und das Beta-Abzeichen da ist.
 *
 * Seit 04.12.2026 kompakt (Mockup „Heute am ersten Tag“): Titel, Stand,
 * ein Balken aus Abschnitten und der nächste Schritt als Zeile, die direkt
 * dorthin führt. Die ganze Liste klappt ein Tipp auf den Kopf auf; das
 * merkt sich das Gerät. Vorher stand die Liste mit neun Zeilen offen über
 * allem anderen.
 */
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';

// App Store (Guideline 2.2): in der iOS-App ist von keiner Beta die Rede.
const inApp = isIosApp();
const badge = inApp ? 'Pionier' : 'Beta';

const props = defineProps({
    checklist: { type: Object, required: true },
});

const emit = defineEmits(['action']);

const STORE_KEY = 'zone3.starter.open';
function readOpen() {
    try { return localStorage.getItem(STORE_KEY) === '1'; } catch { return false; }
}
// Fertig: das Abzeichen steht offen da, bis man schliesst.
const open = ref(props.checklist.complete || readOpen());
function toggle() {
    open.value = !open.value;
    try { localStorage.setItem(STORE_KEY, open.value ? '1' : '0'); } catch {}
}

/** Der nächste offene Punkt — dort geht es weiter. */
const next = computed(() => props.checklist.items.find(i => !i.done && !i.optional) ?? null);
const nextKey = computed(() => next.value?.key ?? null);

/** Ein Abschnitt je Pflichtpunkt, erledigte vorn. */
const segments = computed(() => Array.from({ length: props.checklist.total }, (_, i) => i < props.checklist.done));

const dismissing = ref(false);
function dismiss() {
    dismissing.value = true;
    router.post(route('starter-checklist.dismiss'), {}, {
        preserveScroll: true,
        onFinish: () => { dismissing.value = false; },
    });
}
</script>

<template>
    <section class="overflow-hidden rounded-[20px] bg-surface lg:rounded-[24px]" aria-label="Erste Schritte">
        <button type="button" class="block w-full px-[18px] pb-3 pt-4 text-left transition-colors active:bg-surface-2 lg:px-7"
            :aria-expanded="open" aria-controls="starter-steps" @click="toggle">
            <span class="flex items-baseline justify-between gap-3">
                <span class="text-[20px] font-extrabold tracking-[-0.02em] text-ink">{{ checklist.complete ? 'Alles erledigt' : 'Erste Schritte' }}</span>
                <span class="flex items-center gap-1.5 text-[15px] tabular-nums text-ink-3">
                    {{ checklist.complete ? `Dein ${badge}-Abzeichen` : `${checklist.done} von ${checklist.total}` }}
                    <svg class="h-4 w-4 shrink-0 transition-transform duration-200 ease-in-out-strong" :class="open ? 'rotate-180' : ''"
                        fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                </span>
            </span>
            <span class="mt-3 flex gap-1.5" aria-hidden="true">
                <span v-for="(done, i) in segments" :key="i" class="h-1.5 flex-1 rounded-full" :class="done ? 'bg-success' : 'bg-surface-3'" />
            </span>
        </button>

        <!-- Der nächste Schritt, direkt erreichbar. -->
        <component v-if="next && !open" :is="next.target.href ? Link : 'button'" :href="next.target.href" :type="next.target.href ? null : 'button'"
            class="flex w-full items-center justify-between gap-3 px-[18px] pb-4 pt-0.5 text-left transition active:opacity-60 lg:px-7"
            @click="next.target.action && emit('action', next.target.action)">
            <span class="min-w-0 text-[17px] leading-[23px] text-ink-2">Nächster: <span class="font-bold text-ink">{{ next.label }}</span></span>
            <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
        </component>

        <div v-if="open" id="starter-steps" class="border-t border-line">
            <!-- Geschafft: das Abzeichen, dann schliessen. -->
            <div v-if="checklist.complete" class="flex flex-col items-center px-6 py-6 text-center">
                <span class="flex h-16 w-16 items-center justify-center rounded-full bg-accent text-on-accent">
                    <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.4l-5.2 2.7 1-5.8L3.5 9.2l5.9-.9L12 3z" /></svg>
                </span>
                <p class="mt-3 text-[20px] font-bold text-ink">{{ inApp ? 'Pionier' : 'Beta-Tester' }}</p>
                <p class="mt-1 max-w-xs text-[15px] leading-snug text-ink-3">Danke, dass du Zone3 als einer der Ersten {{ inApp ? 'nutzt' : 'testest' }}. Das Abzeichen steht ab jetzt unter „Ich“.</p>
                <button type="button" :disabled="dismissing" class="mt-4 text-[17px] font-semibold text-accent active:opacity-60 disabled:opacity-40" @click="dismiss">Schließen</button>
            </div>

            <template v-else>
                <ul class="z-group">
                    <li v-for="item in checklist.items" :key="item.key">
                        <component :is="item.target.href ? Link : 'button'" :href="item.target.href" :type="item.target.href ? null : 'button'"
                            class="relative flex min-h-[52px] w-full items-center gap-3 px-[18px] py-2 text-left transition-colors active:bg-surface-2 lg:px-7"
                            :class="item.key === nextKey ? 'bg-accent-soft/40' : ''"
                            @click="item.target.action && emit('action', item.target.action)">
                            <span v-if="item.key === nextKey" class="absolute inset-y-0 left-0 w-1 bg-accent" aria-hidden="true" />
                            <span class="min-w-0 flex-1 text-[17px]" :class="item.done ? 'text-ink-3' : (item.key === nextKey ? 'font-semibold text-ink' : 'text-ink')">
                                {{ item.label }}<span v-if="item.optional" class="text-ink-3"> (optional)</span>
                            </span>
                            <span v-if="item.done" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-success text-white" aria-label="erledigt">
                                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                            </span>
                            <svg v-else class="h-4 w-4 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                        </component>
                    </li>
                </ul>
                <p class="border-t border-line px-[18px] py-3 text-[13px] text-ink-3 lg:px-7">Am Ende wartet dein {{ badge }}-Abzeichen.</p>
            </template>
        </div>
    </section>
</template>
