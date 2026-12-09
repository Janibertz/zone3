<script setup>
import { computed, ref, watch } from 'vue';
import AppSheet from '@/Components/UI/AppSheet.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import { dayLabel } from '@/Composables/useFriends';

/**
 * Anfeuern mit einem freiwilligen Satz. Er kommt am Morgen der Einheit an
 * (für heute sofort) und steht dann bei dem Freund auf Heute.
 */
const props = defineProps({
    /** Die Karte aus `FriendFeed::planned()`, oder null = zu. */
    card: { type: Object, default: null },
});

const emit = defineEmits(['close', 'cheered']);

const message = ref('');
const sending = ref(false);
const error = ref(null);

watch(() => props.card, (card) => {
    message.value = card?.cheer ?? '';
    error.value = null;
});

const when = computed(() => {
    if (!props.card) return '';
    const label = dayLabel(props.card.date, { long: true });
    return label === 'Heute' ? 'Kommt sofort an.' : `Kommt ${label === 'Morgen' ? 'morgen früh' : `am ${label} morgens`} an, zusammen mit dem Plan.`;
});

async function send() {
    sending.value = true;
    error.value = null;
    try {
        const { data } = await axios.post(route('friends.cheer', props.card.user.id), {
            date: props.card.date,
            message: message.value.trim() || null,
        });
        emit('cheered', { ...props.card, cheered: true, cheer: data.message, cheers: props.card.cheered ? props.card.cheers : props.card.cheers + 1 });
        emit('close');
    } catch (e) {
        error.value = e.response?.data?.message ?? 'Das hat nicht geklappt. Versuch es noch einmal.';
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <AppSheet :show="!!card" dialog :title="card ? `${card.user.first} anfeuern` : ''" :subtitle="card ? `${dayLabel(card.date, { long: true })} · ${card.title || card.label}` : ''" @close="$emit('close')">
        <div v-if="card" class="space-y-4 px-4 pb-safe-sheet pt-2">
            <div>
                <label for="cheer-message" class="mb-1.5 block text-[13px] text-ink-3">Dein Satz (freiwillig)</label>
                <textarea
                    id="cheer-message" v-model="message" rows="2" maxlength="140"
                    class="w-full resize-none rounded-field border-0 bg-surface-2 px-3 py-2.5 text-[17px] text-ink placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                    placeholder="Zieh durch!"
                />
            </div>
            <p class="text-[13px] text-ink-3">{{ when }}</p>
            <p v-if="error" class="text-[15px] text-danger">{{ error }}</p>
            <AppButton block size="lg" :disabled="sending" @click="send">{{ card.cheered ? 'Satz ändern' : 'Anfeuern' }}</AppButton>
        </div>
    </AppSheet>
</template>
