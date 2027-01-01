<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { POPULAR, searchSettings } from '@/Composables/useSettingsSearch';
import { useNewNav } from '@/Composables/useNewNav';

/**
 * Die Suche auf „Ich“ (Mockup „Suche“). Zu: ein Feld wie ein iOS-Suchfeld.
 * Ein Tipp öffnet sie über der ganzen Seite (am Desktop als Fenster), die
 * Treffer führen genau an die Stelle der Einstellung.
 */
const props = defineProps({
    values: { type: Object, default: () => ({}) },
    /** Mutiges Design (Vorschau): Feld als Pille wie im Board „Ich“. */
    bold:   { type: Boolean, default: false },
});

const open = ref(false);
const query = ref('');
const input = ref(null);

const nav = useNewNav();
const results = computed(() => searchSettings(query.value, props.values, { nav: nav.value }));

async function show() {
    open.value = true;
    await nextTick();
    input.value?.focus();
}
function close() {
    open.value = false;
    query.value = '';
}
watch(open, (v) => { document.documentElement.classList.toggle('overflow-hidden', v); });
onUnmounted(() => document.documentElement.classList.remove('overflow-hidden'));

function onKey(e) {
    if (e.key === 'Escape') close();
    if (e.key === 'Enter' && results.value[0]) { const href = results.value[0].href; close(); router.visit(href); }
}
</script>

<template>
    <button v-if="bold" type="button" data-testid="bold-search"
        class="flex h-12 w-full items-center gap-2.5 rounded-full bg-surface px-4 text-left text-[16px] font-semibold text-ink-3 active:bg-surface-2"
        @click="show">
        <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path stroke-linecap="round" d="m20 20-3.5-3.5" /></svg>
        <span class="truncate">FTP, Schwelle, Hügel suchen</span>
    </button>
    <button v-else type="button" class="flex h-10 w-full items-center gap-2 rounded-xl bg-line/60 px-3 text-left text-[17px] text-ink-3 active:bg-line"
        @click="show">
        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path stroke-linecap="round" d="m20 20-3.5-3.5" /></svg>
        Suchen: Rad, FTP, Laufclub …
    </button>

    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[70] bg-canvas lg:flex lg:items-start lg:justify-center lg:bg-black/40 lg:pt-[12vh]" @click.self="close">
            <div class="h-full overflow-y-auto px-4 pb-10 pt-[calc(env(safe-area-inset-top)+12px)] lg:h-auto lg:max-h-[70vh] lg:w-full lg:max-w-xl lg:rounded-[22px] lg:bg-canvas lg:p-5 lg:shadow-2xl">
                <div class="flex items-center gap-3">
                    <label class="flex h-10 flex-1 items-center gap-2 rounded-xl bg-line/60 px-3">
                        <svg class="h-4 w-4 shrink-0 text-ink-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path stroke-linecap="round" d="m20 20-3.5-3.5" /></svg>
                        <input ref="input" v-model="query" type="search" enterkeyhint="go" placeholder="Suchen: Rad, FTP, Laufclub …"
                            aria-label="Einstellungen suchen"
                            class="w-full border-0 bg-transparent p-0 text-[17px] text-ink placeholder:text-ink-3 focus:ring-0" @keydown="onKey" />
                    </label>
                    <button type="button" class="text-[17px] text-accent active:opacity-60" @click="close">Abbrechen</button>
                </div>

                <template v-if="query.trim()">
                    <template v-if="results.length">
                        <p class="mx-1 mb-1.5 mt-6 text-[13px] font-semibold uppercase tracking-wide text-ink-3">Einstellungen</p>
                        <div class="overflow-hidden rounded-card bg-surface">
                            <Link v-for="r in results" :key="r.key" :href="r.href" @click="close"
                                class="flex min-h-[58px] items-center gap-3 border-b border-line px-4 py-2 last:border-b-0 active:bg-surface-2">
                                <span class="h-7 w-7 shrink-0 rounded-lg" :style="{ background: r.color }" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[17px] font-semibold text-ink">{{ r.name }}</span>
                                    <span class="block text-[13px] text-ink-3">{{ r.group }}</span>
                                </span>
                                <span v-if="r.current" class="shrink-0 text-[15px] text-ink-3">{{ r.current }}</span>
                                <svg class="h-3.5 w-3.5 shrink-0 text-ink-3/60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" /></svg>
                            </Link>
                        </div>
                    </template>
                    <p v-else class="mx-1 mt-6 text-[15px] text-ink-3">Zu „{{ query.trim() }}“ gibt es keine Einstellung. Versuch es mit einem anderen Wort.</p>
                </template>

                <p class="mx-1 mb-2 mt-6 text-[13px] font-semibold uppercase tracking-wide text-ink-3">Auch gesucht</p>
                <div class="flex flex-wrap gap-2">
                    <button v-for="p in POPULAR" :key="p" type="button"
                        class="rounded-full bg-line/60 px-3.5 py-1.5 text-[15px] font-semibold text-ink active:bg-line"
                        @click="query = p; input?.focus()">{{ p }}</button>
                </div>
                <p class="mx-1 mt-6 text-[15px] text-ink-3">Ein Tipp öffnet die Unterseite genau an dieser Stelle, das Feld leuchtet kurz auf.</p>
            </div>
        </div>
    </Teleport>
</template>
