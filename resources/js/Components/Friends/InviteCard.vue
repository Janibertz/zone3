<script setup>
import { onMounted, ref, watch } from 'vue';
import AppButton from '@/Components/UI/AppButton.vue';

/**
 * Der eigene Freundes-Link (Paket A, 09.12.2026): teilen, kopieren oder als
 * QR-Code zeigen, wenn man nebeneinander steht. Der Code wird im Browser
 * gezeichnet (`qrcode`, nachgeladen), der Link geht dafür an keinen Dienst.
 */
const props = defineProps({
    link:  { type: String, required: true },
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
            Schick deinen Link oder zeig den Code. Wer ihn öffnet und bestätigt, ist mit dir verbunden.
        </p>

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
    </div>
</template>
