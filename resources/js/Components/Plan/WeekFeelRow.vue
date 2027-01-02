<script setup>
/**
 * „Wie war deine Woche?“ über der Sonntagsfrage (Board E, Jan 02.01.2027,
 * nur mit Vorschau). Drei Knöpfe, ein Tipp; darunter der Satz, was die
 * Antwort für die nächste Woche heißt (vom Server, `WeekFeeling::effectFor()`).
 * Die Zeile bleibt stehen, bis „Passt so“ gedrückt ist; man kann umentscheiden.
 */
import { computed, ref } from 'vue';
import axios from 'axios';
import { fmtNum } from '@/Composables/useFormat';

const props = defineProps({
    feel: { type: Object, required: true },
});

const answer   = ref(props.feel.answer);
const sentence = ref(props.feel.sentence);
const saving   = ref(false);
const error    = ref(null);

const CHOICES = [
    { key: 'easy', label: 'Zu leicht' },
    { key: 'ok',   label: 'Passt' },
    { key: 'hard', label: 'Zu hart' },
];

const summary = computed(() => {
    const parts = [];
    if (props.feel.total) parts.push(`${props.feel.done} von ${props.feel.total} ${props.feel.total === 1 ? 'Einheit' : 'Einheiten'}`);
    if (props.feel.run_km) parts.push(`${fmtNum(props.feel.run_km)}\u00a0km`);
    return parts.join(' · ');
});

async function choose(key) {
    if (saving.value) return;
    const before = answer.value;
    answer.value = key;
    saving.value = true;
    error.value = null;
    try {
        const { data } = await axios.post(route('week-feel.store'), { answer: key });
        sentence.value = data.sentence + (data.replanning ? ' Die Woche wird gleich angepasst.' : '') + (data.limit ? ` ${data.limit}` : '');
    } catch (e) {
        answer.value = before;
        error.value = e.response?.data?.error ?? 'Das hat nicht geklappt. Bitte versuch es noch einmal.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <section data-week-feel :data-week-feel-answer="answer ?? null" class="relative rounded-3xl bg-surface px-4 py-[18px]">
        <h2 class="text-[22px] font-black leading-tight tracking-[-0.02em] text-ink">Wie war deine Woche?</h2>
        <p v-if="summary" class="mt-1 text-[15px] text-ink-3">{{ summary }}</p>
        <div class="mt-3 grid grid-cols-3 gap-2" role="radiogroup" aria-label="Wie war deine Woche?">
            <button v-for="c in CHOICES" :key="c.key" type="button" role="radio" :aria-checked="answer === c.key"
                :data-week-feel-choice="c.key" :disabled="saving"
                class="flex h-[52px] min-w-0 items-center justify-center gap-1 rounded-2xl px-1 text-[15px] font-extrabold transition-colors active:scale-[0.98] disabled:opacity-70 max-[359px]:text-[13px]"
                :class="answer === c.key ? 'bg-sport-easy text-on-accent' : 'bg-surface-2 text-ink'"
                @click="choose(c.key)">
                <span v-if="answer === c.key" aria-hidden="true">✓</span>{{ c.label }}
            </button>
        </div>
        <p v-if="sentence" class="mt-2.5 text-[14px] text-ink-2" data-week-feel-sentence role="status">{{ sentence }}</p>
        <p v-if="error" class="mt-2.5 text-[14px] font-semibold text-danger" role="alert">{{ error }}</p>
    </section>
</template>
