<script setup>
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import MfaFrame from '@/Components/Admin/MfaFrame.vue';
import MfaCodeForm from '@/Components/Admin/MfaCodeForm.vue';

defineProps({
    recoveryLeft: Number,
    hours:        Number,
});

const recovery = ref(false);
</script>

<template>
    <MfaFrame title="Admin-Code" :lead="`Danach gilt der Admin auf diesem Gerät ${hours} Stunden.`">
        <Head title="Admin-Code" />

        <MfaCodeForm
            :key="recovery ? 'recovery' : 'totp'"
            :action="route('admin.mfa.verify')"
            :allow-letters="recovery"
            :label="recovery ? 'Notfall-Code' : 'Code aus der Authenticator-App'"
        />

        <button
            v-if="recovery || recoveryLeft > 0"
            type="button"
            class="mt-4 w-full text-center text-[15px] text-accent active:opacity-60"
            @click="recovery = !recovery"
        >
            {{ recovery ? 'Code aus der App eingeben' : `Handy nicht da? Notfall-Code (${recoveryLeft} übrig)` }}
        </button>
    </MfaFrame>
</template>
