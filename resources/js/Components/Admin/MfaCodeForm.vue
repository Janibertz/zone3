<script setup>
import { useForm } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import ZoneSpinner from '@/Components/Loader/ZoneSpinner.vue';

/** Eingabe für den 6-stelligen Code, schickt ab, sobald er vollständig ist. */
const props = defineProps({
    action:      { type: String, required: true },
    label:       { type: String, default: 'Code aus der Authenticator-App' },
    allowLetters: { type: Boolean, default: false },
});

const form = useForm({ code: '' });

function submit() {
    if (form.processing || !form.code.trim()) return;
    form.post(props.action, { preserveScroll: true, onError: () => form.reset('code') });
}

function onInput() {
    if (!props.allowLetters && form.code.replace(/\D/g, '').length === 6) submit();
}
</script>

<template>
    <form class="space-y-4" @submit.prevent="submit">
        <div>
            <label for="mfa-code" class="mb-1.5 block text-[15px] text-ink-2">{{ label }}</label>
            <input
                id="mfa-code"
                v-model="form.code"
                type="text"
                :inputmode="allowLetters ? 'text' : 'numeric'"
                :autocomplete="allowLetters ? 'off' : 'one-time-code'"
                autocapitalize="characters"
                spellcheck="false"
                autofocus
                maxlength="20"
                :placeholder="allowLetters ? 'XXXXX-XXXXX' : '123456'"
                class="z-input text-center font-rounded text-[24px] tracking-[0.2em]"
                @input="onInput"
            />
            <InputError class="mt-1.5" :message="form.errors.code" />
        </div>

        <button
            type="submit"
            :disabled="form.processing || !form.code.trim()"
            class="inline-flex h-[50px] w-full items-center justify-center gap-2 rounded-full bg-accent px-6 text-[17px] font-semibold text-on-accent transition active:scale-[0.97] disabled:opacity-40"
        >
            <ZoneSpinner v-if="form.processing" class="h-4 w-4" />
            Bestätigen
        </button>
    </form>
</template>
