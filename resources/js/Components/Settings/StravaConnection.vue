<script setup>
/**
 * Strava als Zeile einer FormGroup (nur nach Freischaltung). Eine Stelle für
 * Profil und die Seite „Strava“ unter Geräte & Apps (Navigation, Teil 2).
 * Trennen fragt die Seite nach (`disconnect`), weil dort auch der Reiter
 * „Konto“ dieselbe Rückfrage braucht.
 */
defineProps({
    connected: { type: Boolean, default: false },
    account:   { type: Object, default: null },
});
defineEmits(['disconnect']);
</script>

<template>
    <!-- Strava: nur nach Freischaltung durch einen Admin (Jan, 03.11.2026). -->
    <div id="conn-strava" class="flex min-h-[60px] scroll-mt-[calc(4.5rem+env(safe-area-inset-top))] items-center gap-3 px-4 py-2">
        <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-[8px] bg-warn text-white">
            <svg class="h-[18px] w-[18px]" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M15.387 17.944l-2.089-4.116h-3.065L15.387 24l5.15-10.172h-3.066m-7.008-5.599l2.836 5.598h4.172L10.463 0l-7 13.828h4.169" /></svg>
        </span>
        <span class="min-w-0 flex-1">
            <span class="block text-[17px] text-ink">Strava</span>
            <span class="block truncate text-[13px] text-ink-3">{{ connected ? `Verbunden als ${account?.username ?? '–'}` : 'Nicht verbunden' }}</span>
        </span>
        <button v-if="connected" type="button" class="shrink-0 text-[17px] text-danger active:opacity-60" @click="$emit('disconnect')">Trennen</button>
        <a v-else href="/strava/connect" class="shrink-0 text-[17px] text-accent active:opacity-60">Verbinden</a>
    </div>
</template>
