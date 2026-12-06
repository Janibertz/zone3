<script setup>
/**
 * Der Lade-Bildschirm über allem: großer Loader (B) in der Mitte, ein Satz
 * darunter. Gesteuert über `useAppLoader`. Das Ladebild beim Start der App
 * steht dagegen in `app.blade.php` (vor Vue), sieht aber genauso aus.
 */
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ZoneLoader from '@/Components/Loader/ZoneLoader.vue';
import { useAppLoader } from '@/Composables/useAppLoader';

const { visible, text } = useAppLoader();
const page = usePage();
const line = computed(() => text.value ?? (page.component === 'Dashboard' ? 'Dein Tag wird geladen' : 'Einen Moment'));
</script>

<template>
    <Transition
        enter-active-class="transition-opacity duration-150 ease-out-strong"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-300 ease-out-strong"
        leave-to-class="opacity-0">
        <div v-if="visible" class="fixed inset-0 z-[90] flex flex-col items-center justify-center gap-7 bg-canvas px-10" role="status" aria-live="polite">
            <ZoneLoader />
            <p class="text-center text-[15px] text-ink-3">{{ line }}</p>
        </div>
    </Transition>
</template>
