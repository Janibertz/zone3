<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppButton from '@/Components/UI/AppButton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { planLevel } from '@/Composables/useFriends';

/**
 * Der Freundes-Link (Paket A, 09.12.2026): zeigt, wer einlädt; verbunden
 * wird erst mit dem Knopf (ein Link-Vorschauer verbindet niemanden).
 */
const props = defineProps({
    code:    { type: String, required: true },
    owner:   { type: Object, default: null },
    state:   { type: String, required: true },
    default: { type: String, default: 'none' },
});

const flash = computed(() => usePage().props.flash ?? {});
const busy = ref(false);

function accept() {
    busy.value = true;
    router.post(route('friends.accept', props.code), {}, { onFinish: () => { busy.value = false; } });
}

const back = computed(() => (props.state === 'disabled' ? route('dashboard') : route('friends.index')));
</script>

<template>
    <Head title="Freund hinzufügen" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas">
            <PageHeader width="max-w-2xl" title="Freund hinzufügen" :back="back" />

            <div class="mx-auto max-w-2xl space-y-4 px-4 pb-10 pt-3 lg:px-8">
                <p v-if="flash.error" class="rounded-card bg-danger-soft px-4 py-3 text-[15px] text-danger-ink">{{ flash.error }}</p>

                <div v-if="state === 'ready'" class="rounded-card bg-surface px-4 py-6 text-center">
                    <UserAvatar :user="owner" size="lg" class="mx-auto" />
                    <p class="mt-3 text-[22px] font-bold tracking-[-0.02em] text-ink">{{ owner.name }}</p>
                    <p class="mt-1 text-[15px] text-ink-2">möchte in Zone3 mit dir befreundet sein.</p>

                    <AppButton block size="lg" class="mt-5" :loading="busy" @click="accept">Verbinden</AppButton>

                    <p class="mt-4 text-left text-[13px] text-ink-3">
                        Ihr seht dann gegenseitig, was ihr erledigt habt. Von deinem Plan sieht {{ owner.first }} zuerst:
                        <span class="font-semibold text-ink-2">{{ planLevel(props.default).label }}</span>. Das änderst du jederzeit.
                        Tagesform und Uhrwerte sieht niemand.
                    </p>
                </div>

                <div v-else class="rounded-card bg-surface px-4 py-5 text-[15px] text-ink-2">
                    <template v-if="state === 'self'">
                        <p class="text-[17px] font-semibold text-ink">Das ist dein eigener Link</p>
                        <p class="mt-1">Schick ihn jemandem, mit dem du dich verbinden willst.</p>
                    </template>
                    <template v-else-if="state === 'disabled'">
                        <p class="text-[17px] font-semibold text-ink">Freunde sind für dich noch nicht freigeschaltet</p>
                        <p class="mt-1">
                            <template v-if="owner">{{ owner.first }} hat dich eingeladen. </template>
                            Die Funktion wird gerade mit wenigen Testern ausprobiert. Schreib uns unter Hilfe &amp; Feedback, wenn du dabei sein willst.
                        </p>
                    </template>
                    <template v-else>
                        <p class="text-[17px] font-semibold text-ink">Dieser Link funktioniert nicht</p>
                        <p class="mt-1">Vielleicht wurde er erneuert. Bitte um einen neuen.</p>
                    </template>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
