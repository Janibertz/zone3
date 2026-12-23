<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import MfaFrame from '@/Components/Admin/MfaFrame.vue';

/** Die Notfall-Codes — nur jetzt sichtbar, danach nie wieder. */
const props = defineProps({
    codes:    Array,
    continue: String,
});

const copied = ref(false);
async function copy() {
    try {
        await navigator.clipboard.writeText(props.codes.join('\n'));
        copied.value = true;
    } catch {}
}
</script>

<template>
    <MfaFrame title="Notfall-Codes" lead="Falls dein Handy weg ist, kommst du mit einem dieser Codes in den Admin. Jeder gilt einmal. Leg sie in deinen Passwortmanager, sie erscheinen nur jetzt.">
        <Head title="Notfall-Codes" />

        <ul class="grid grid-cols-2 gap-2 font-mono text-[15px] text-ink select-text">
            <li v-for="code in codes" :key="code" class="rounded-lg bg-surface-2 px-2 py-1.5 text-center">{{ code }}</li>
        </ul>

        <button type="button" class="mt-4 flex h-11 w-full items-center justify-center rounded-full bg-surface-2 text-[15px] font-semibold text-accent active:opacity-60" @click="copy">
            {{ copied ? 'Kopiert' : 'Alle kopieren' }}
        </button>
        <Link :href="props.continue" class="mt-3 flex h-[50px] w-full items-center justify-center rounded-full bg-accent text-[17px] font-semibold text-on-accent active:scale-[0.97]">
            Gespeichert, weiter
        </Link>
    </MfaFrame>
</template>
