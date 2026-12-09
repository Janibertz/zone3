<script setup>
import { onMounted, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AppButton from '@/Components/UI/AppButton.vue';

/**
 * Der eigene Freundescode und -Link (Paket A, 09.12.2026): Code ansagen oder
 * abtippen lassen, Link teilen, oder als QR-Code zeigen, wenn man
 * nebeneinander steht. Darunter das Feld für den Code eines Freundes. Der Code wird im Browser
 * gezeichnet (`qrcode`, nachgeladen), der Link geht dafür an keinen Dienst.
 */
const props = defineProps({
    link:  { type: String, required: true },
    /** Der eigene Code, schon mit Strich („K7QF-3MXA“). */
    code:  { type: String, default: '' },
    /** Der QR-Code ist von Anfang an offen (leere Freundesliste). */
    open:  { type: Boolean, default: false },
});

const showQr = ref(props.open);
const qr = ref(null);
const copied = ref(false);
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

async function draw() {
    if (!showQr.value) return;
    try {
        const QRCode = (await import('qrcode')).default;
        qr.value = await QRCode.toDataURL(props.link, { margin: 1, width: 440, color: { dark: '#000000', light: '#ffffff' } });
    } catch {
        qr.value = null;
    }
}

onMounted(draw);
watch([showQr, () => props.link], draw);

async function share() {
    try {
        await navigator.share({ title: 'Zone3', text: 'Lass uns in Zone3 Freunde sein:', url: props.link });
    } catch {
        // Abgebrochen: nichts zu tun.
    }
}

const codeCopied = ref(false);
async function copyCode() {
    try {
        await navigator.clipboard.writeText(props.code);
        codeCopied.value = true;
        setTimeout(() => { codeCopied.value = false; }, 2000);
    } catch {
        window.prompt('Code kopieren:', props.code);
    }
}

// Den Code eines Freundes eintippen: führt auf die Seite mit „Verbinden“.
const entry = useForm({ code: '' });
function submitCode() {
    if (!entry.code.trim()) return;
    entry.post(route('friends.code'), { preserveScroll: true });
}

async function copy() {
    try {
        await navigator.clipboard.writeText(props.link);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 2000);
    } catch {
        window.prompt('Link kopieren:', props.link);
    }
}
</script>

<template>
    <div class="rounded-card bg-surface px-4 py-4">
        <p class="text-[17px] font-semibold text-ink">Freund hinzufügen</p>
        <p class="mt-0.5 text-[15px] text-ink-2">
            Sag deinen Code an, schick deinen Link oder zeig den QR-Code. Wer bestätigt, ist mit dir verbunden.
        </p>

        <button v-if="code" type="button" data-testid="friend-code"
            class="mt-4 flex w-full items-center justify-between rounded-[14px] bg-surface-2 px-4 py-3 text-left active:opacity-70"
            @click="copyCode">
            <span>
                <span class="block text-[13px] text-ink-3">Dein Freundescode</span>
                <span class="block select-text font-rounded text-[28px] font-bold tracking-[0.06em] text-ink">{{ code }}</span>
            </span>
            <span class="text-[15px] font-semibold text-accent">{{ codeCopied ? 'Kopiert ✓' : 'Kopieren' }}</span>
        </button>

        <div v-if="showQr" class="mt-4 flex justify-center">
            <img v-if="qr" :src="qr" alt="QR-Code mit deinem Freundes-Link" class="h-[220px] w-[220px] rounded-[14px] bg-white p-2" />
            <div v-else class="h-[220px] w-[220px] rounded-[14px] bg-surface-2" />
        </div>

        <div class="mt-4 space-y-2">
            <AppButton v-if="canShare" block @click="share">Link teilen</AppButton>
            <AppButton block :variant="canShare ? 'secondary' : 'primary'" @click="copy">
                {{ copied ? 'Kopiert ✓' : 'Link kopieren' }}
            </AppButton>
            <AppButton block variant="plain" @click="showQr = !showQr">
                {{ showQr ? 'QR-Code ausblenden' : 'QR-Code zeigen' }}
            </AppButton>
        </div>

        <form class="mt-5 border-t-[0.5px] border-line pt-4" @submit.prevent="submitCode">
            <label for="friend-code-input" class="block text-[15px] font-semibold text-ink">Code eines Freundes eingeben</label>
            <div class="mt-2 flex gap-2">
                <input id="friend-code-input" v-model="entry.code" type="text" inputmode="text" autocapitalize="characters"
                    autocomplete="off" autocorrect="off" spellcheck="false" maxlength="12" placeholder="ABCD-EFGH"
                    class="min-w-0 flex-1 rounded-[12px] border-0 bg-surface-2 px-3.5 py-3 font-rounded text-[17px] uppercase tracking-[0.06em] text-ink placeholder:text-ink-4 focus:ring-2 focus:ring-accent" />
                <AppButton type="submit" :loading="entry.processing" :disabled="!entry.code.trim()">Weiter</AppButton>
            </div>
            <p v-if="entry.errors.code" class="mt-2 text-[13px] text-danger-ink">{{ entry.errors.code }}</p>
        </form>
    </div>
</template>
