<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';
import StepProfile from '@/Components/UI/StepProfile.vue';
import { numbers, typeClass } from '@/Composables/useShareCard';

/**
 * Eine geteilte Einheit im Crew-Chat (Mockup 4 „Zone3 Einheiten teilen“).
 * Kopf mit Art, Tag und Uhrzeit, Titel, Profil, Zahlen und Treffpunkt; wer
 * sie nicht selbst geteilt hat, bekommt „Ich komme“ (nur wenn Mitlaufen
 * angeboten ist) und „Übernehmen“. Darunter, wer kommt und wie viele sie
 * übernommen haben.
 */
const props = defineProps({
    share: { type: Object, required: true },
    mine: { type: Boolean, default: false },
});
const emit = defineEmits(['take', 'changed']);

const c = computed(() => props.share.session);
const head = computed(() => [
    c.value.type_label,
    props.share.kind === 'plan' ? c.value.date_label : null,
    props.share.meet?.time ?? null,
].filter(Boolean).join(' · '));
const facts = computed(() => [
    ...numbers(c.value),
    props.share.meet?.place ? `Treffpunkt ${props.share.meet.place}` : null,
].filter(Boolean).join(' · '));
const foot = computed(() => {
    const parts = [];
    const coming = props.share.coming ?? [];
    if (coming.length === 1) parts.push(`${coming[0]} kommt`);
    else if (coming.length > 1) parts.push(`${coming.slice(0, -1).join(', ')} und ${coming.at(-1)} kommen`);
    if (props.share.took) parts.push(`${props.share.took} hat übernommen`.replace(/^(\d+) hat/, (m, n) => (n === '1' ? '1 hat' : `${n} haben`)));
    if (props.share.challenge) parts.push('Herausforderung');
    return parts.join(' · ');
});

const canJoin = computed(() => !props.mine && props.share.kind === 'plan' && !!props.share.meet && !props.share.past);
const canTake = computed(() => !props.mine && props.share.kind !== 'done' && !props.share.past);

const joining = ref(props.share.joining);
const busy = ref(false);

async function join() {
    busy.value = true;
    try {
        const res = await axios.post(route('shares.join', props.share.token), { joining: !joining.value });
        joining.value = res.data.joining;
        emit('changed');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="flex w-[280px] max-w-full flex-col gap-2 rounded-[18px] bg-surface p-3.5 ring-1 ring-inset ring-line" data-testid="chat-share-card">
        <a :href="`/e/${share.token}`" class="flex flex-col gap-2 text-left transition-opacity active:opacity-70">
            <span class="text-[12px] font-semibold" :class="typeClass(c)">{{ head }}</span>
            <span class="text-[17px] font-bold leading-tight text-ink">{{ c.title }}</span>
            <StepProfile v-if="c.steps?.length" :steps="c.steps" :height="28" />
            <span v-if="facts" class="text-[14px] text-ink-2">{{ facts }}</span>
        </a>
        <div v-if="canJoin || canTake" class="flex gap-2">
            <button v-if="canJoin" type="button" :disabled="busy"
                class="h-10 flex-1 rounded-[10px] text-[15px] font-semibold transition active:scale-[0.97] disabled:opacity-50"
                :class="joining ? 'bg-surface-2 text-ink' : 'bg-accent text-on-accent'"
                @click="join">{{ joining ? 'Du kommst ✓' : 'Ich komme' }}</button>
            <button v-if="canTake" type="button"
                class="h-10 flex-1 rounded-[10px] text-[15px] font-semibold transition active:scale-[0.97]"
                :class="canJoin && !joining ? 'bg-surface-2 text-ink' : (share.taken ? 'bg-surface-2 text-ink' : 'bg-accent text-on-accent')"
                @click="emit('take')">{{ share.taken ? 'Übernommen ✓' : 'Übernehmen' }}</button>
        </div>
        <p v-if="foot" class="text-[12px] text-ink-2">{{ foot }}</p>
    </div>
</template>
