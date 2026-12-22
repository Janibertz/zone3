<script setup>
import { Head } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import MfaFrame from '@/Components/Admin/MfaFrame.vue';
import MfaCodeForm from '@/Components/Admin/MfaCodeForm.vue';

/**
 * Einrichtung des zweiten Faktors. Am Rechner den QR-Code scannen, am
 * iPhone „In App öffnen“ (otpauth:// öffnet Apple Passwörter) oder den
 * Schlüssel abtippen. Der QR-Code entsteht im Browser, der Schlüssel geht
 * an keinen Dienst.
 */
const props = defineProps({
    secret: String,
    uri:    String,
});

const qr = ref(null);
const copied = ref(false);

onMounted(async () => {
    const QRCode = (await import('qrcode')).default;
    qr.value = await QRCode.toDataURL(props.uri, { margin: 1, width: 400, color: { dark: '#000000', light: '#ffffff' } });
});

async function copy() {
    try {
        await navigator.clipboard.writeText(props.secret.replace(/\s/g, ''));
        copied.value = true;
        setTimeout(() => (copied.value = false), 1500);
    } catch {}
}
</script>

<template>
    <MfaFrame title="Admin absichern" lead="Ab jetzt fragt der Admin-Bereich zusätzlich nach einem Code aus einer Authenticator-App, zum Beispiel Apple Passwörter, 1Password oder Google Authenticator.">
        <Head title="Admin absichern" />

        <ol class="space-y-5 text-[15px] leading-[20px] text-ink-2">
            <li>
                <div class="font-semibold text-ink">1. Schlüssel in die App holen</div>
                <div class="mt-3 flex justify-center">
                    <img v-if="qr" :src="qr" alt="QR-Code für die Authenticator-App" class="h-44 w-44 rounded-xl bg-white p-1" />
                    <div v-else class="h-44 w-44 rounded-xl bg-surface-2" />
                </div>
                <a :href="uri" class="mt-3 flex h-11 items-center justify-center rounded-full bg-surface-2 text-[15px] font-semibold text-accent active:opacity-60">
                    Auf diesem Gerät in App öffnen
                </a>
                <div class="mt-3 text-[13px] text-ink-3">Oder den Schlüssel eintippen:</div>
                <button type="button" class="mt-1 w-full break-all rounded-xl bg-surface-2 px-3 py-2 text-left font-mono text-[14px] text-ink active:opacity-60" @click="copy">
                    {{ secret }}
                    <span class="ml-1 font-sans text-[13px] text-accent">{{ copied ? 'Kopiert' : 'Kopieren' }}</span>
                </button>
            </li>
            <li>
                <div class="mb-3 font-semibold text-ink">2. Den Code von dort eingeben</div>
                <MfaCodeForm :action="route('admin.mfa.confirm')" label="6-stelliger Code" />
            </li>
        </ol>
    </MfaFrame>
</template>
