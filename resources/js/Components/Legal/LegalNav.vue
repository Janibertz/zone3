<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';
import { isNativeApp } from '@/Composables/useNativeApp';

/**
 * Kopf von Impressum, Datenschutz und Nutzungsbedingungen.
 *
 * Die drei Seiten stehen außerhalb der App-Hülle (sie sind öffentlich) und
 * hatten nur den Kopf der Startseite: Logo und „Anmelden“. In der App gibt es
 * keine Browserleiste — wer von „Mehr“ aus das Impressum öffnete, kam nicht
 * mehr zurück und musste die App schließen (Jan, 05.12.2026). Der Kopf lag
 * außerdem unter der Statusleiste.
 *
 * Angemeldet oder in einer der Apps: „Zurück“. Als Gast im Browser wie bisher.
 */
const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);

const standalone = typeof window !== 'undefined'
    && (window.matchMedia?.('(display-mode: standalone)').matches || window.navigator?.standalone === true);

const inApp = computed(() => !!user.value || isNativeApp() || standalone);

/** Dorthin, woher man kam; ohne Verlauf (Link direkt geöffnet) zu „Hilfe & Feedback“ bzw. zur Anmeldung. */
function back() {
    if (window.history.length > 1) {
        window.history.back();
        return;
    }
    router.visit(user.value ? route('more.help') : route('login'));
}
</script>

<template>
    <nav class="pt-safe border-b border-line">
        <div class="mx-auto flex h-16 max-w-3xl items-center justify-between px-5">
            <template v-if="inApp">
                <button
                    type="button"
                    class="-ml-2 inline-flex items-center gap-0.5 rounded-field px-2 py-2 text-[17px] text-accent transition-[opacity,transform] duration-150 ease-out-strong hover:opacity-70 active:scale-[0.97]"
                    @click="back"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                    </svg>
                    Zurück
                </button>
                <Wordmark class="h-[17px] text-ink" />
            </template>
            <template v-else>
                <Link href="/" class="flex items-center gap-2">
                    <ZoneIcon class="h-8 w-8" />
                    <Wordmark class="h-[19px] text-ink" />
                </Link>
                <Link href="/login" class="text-sm text-ink-2 transition hover:text-ink active:opacity-60">Anmelden</Link>
            </template>
        </div>
    </nav>
</template>
