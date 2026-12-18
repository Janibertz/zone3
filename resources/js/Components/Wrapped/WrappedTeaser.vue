<script setup>
/**
 * Ende Dezember (ab dem 20.) und im Januar: der Rückblick meldet sich
 * einmal als Vollbild auf Heute, im Look der Story. „Ansehen“ und
 * „Später“ merken sich beide das Jahr (`users.moment_wrapped_seen`);
 * danach bleibt der Rückblick unter Ich und in der Statistik.
 */
import { router } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import axios from 'axios';
import ContourField from '@/Components/Wrapped/ContourField.vue';
import Wordmark from '@/Components/Brand/Wordmark.vue';
import '@/Components/Wrapped/wrapped.css';

const props = defineProps({
    teaser: { type: Object, required: true }, // { year, name }
});

const emit = defineEmits(['close']);
const on = ref(false);

function seen() {
    return axios.post(route('moments.seen'), { kind: 'wrapped', year: props.teaser.year }).catch(() => {});
}

async function open() {
    await seen();
    emit('close');
    router.visit(route('wrapped.index', { jahr: props.teaser.year }));
}

function later() {
    seen();
    emit('close');
}

const words = (t) => t.split(/\s+/);

onMounted(() => requestAnimationFrame(() => (on.value = true)));
</script>

<template>
    <div class="wr wr-stage" lang="de" role="dialog" aria-modal="true" :aria-label="`Dein Rückblick ${teaser.year}`">
        <div class="wr-phone">
            <ContourField scene="globe" />
            <div class="wr-grain" />
            <div class="top">
                <div class="hdr" style="margin-top:4px">
                    <Wordmark class="text-white" />
                    <button type="button" class="x" aria-label="Schließen" @click="later">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>
            </div>
            <section class="s" :class="{ on }">
                <p class="eye r" style="--d:.2s">{{ teaser.name ? `${teaser.name}, dein` : 'Dein' }} Jahr ist da.</p>
                <h1 class="big iri r" style="--d:.35s;font-size:128px">{{ teaser.year }}</h1>
                <h2 style="margin-top:14px">
                    <template v-for="(w, i) in words('Dein Rückblick ist fertig. Alles, was du bewegt hast.')" :key="i"><span class="w" :style="{ '--d': `${(0.25 + i * 0.07).toFixed(2)}s` }">{{ w }}</span>{{ ' ' }}</template>
                </h2>
                <div class="stop r" style="--d:1.2s">
                    <button type="button" class="btn" @click="open">Ansehen</button>
                    <button type="button" class="btn ghost" @click="later">Später</button>
                </div>
            </section>
        </div>
    </div>
</template>
