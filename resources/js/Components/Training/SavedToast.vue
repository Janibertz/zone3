<script setup>
import { onUnmounted, watch } from 'vue';

/**
 * „Gesichert · Rückgängig“ unten über der Leiste (Mockup Rad). Die
 * Unterseiten sichern ohne Knopf; dieser Hinweis sagt, dass es geklappt hat,
 * und lässt es zurücknehmen.
 */
const props = defineProps({
    show:  { type: Boolean, default: false },
    text:  { type: String, default: 'Gesichert.' },
    /** Zweite Zeile, z. B. „Dein Plan wird angepasst …“. */
    note:  { type: String, default: null },
    undo:  { type: Boolean, default: true },
    error: { type: Boolean, default: false },
});

const emit = defineEmits(['undo', 'hide']);

let timer = null;
watch(() => [props.show, props.text, props.note], ([show]) => {
    clearTimeout(timer);
    if (show) timer = setTimeout(() => emit('hide'), props.note ? 7000 : 5000);
});
onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <Transition enter-from-class="translate-y-4 opacity-0" leave-to-class="translate-y-4 opacity-0"
        enter-active-class="transition duration-200 ease-out-strong" leave-active-class="transition duration-150 ease-out-strong">
        <div v-if="show" role="status"
            class="fixed inset-x-3 z-40 mx-auto max-w-md rounded-[16px] px-4 py-3 shadow-lg bottom-[calc(env(safe-area-inset-bottom)+96px)] lg:bottom-6"
            :class="error ? 'bg-danger text-white' : 'bg-ink text-canvas'">
            <div class="flex items-center gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-[15px] font-semibold">{{ text }}</p>
                    <p v-if="note" class="mt-0.5 text-[13px] opacity-75">{{ note }}</p>
                </div>
                <button v-if="undo && !error" type="button"
                    class="shrink-0 rounded-full px-3 py-1.5 text-[15px] font-semibold text-accent active:scale-[0.97]"
                    @click="emit('undo')">Rückgängig</button>
            </div>
        </div>
    </Transition>
</template>
