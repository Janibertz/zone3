<script setup>
import { Link } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';

/**
 * Rahmen der Seiten zum zweiten Faktor (22.12.2026): rotes Admin-Zeichen,
 * Titel, Karte, darunter der Weg zurück in die App (in der App gibt es
 * keine Browserleiste).
 */
defineProps({
    title: { type: String, required: true },
    lead:  { type: String, default: null },
});
</script>

<template>
    <GuestLayout>
        <div class="w-full max-w-sm pb-[max(env(safe-area-inset-bottom),1rem)] pt-[max(env(safe-area-inset-top),1rem)]">
            <div class="mb-6 text-center">
                <ZoneIcon tone="admin" class="mx-auto h-14 w-14" />
                <h1 class="mt-5 text-[28px] font-extrabold leading-[34px] tracking-[-0.03em] text-ink">{{ title }}</h1>
                <p v-if="lead" class="mt-2 text-[15px] leading-[20px] text-ink-3">{{ lead }}</p>
            </div>

            <div class="rounded-card bg-surface p-5">
                <slot />
            </div>

            <div class="mt-5 text-center">
                <Link :href="route('dashboard')" class="text-[15px] text-accent active:opacity-60">Zurück zur App</Link>
            </div>
        </div>
    </GuestLayout>
</template>
