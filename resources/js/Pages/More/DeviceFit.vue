<script setup>
/**
 * FIT-Datei als eigene Seite unter Geräte & Apps (Navigation, Teil 2,
 * 01.01.2027): für alles, was keine Quelle liefert. Derselbe Weg wie das
 * Symbol unter Aktivitäten (`activities.upload`); der Server führt danach
 * in die Aktivität, ein Fehler steht hier. Nur mit Vorschau.
 */
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import AppButton from '@/Components/UI/AppButton.vue';

const fileInput = ref(null);
const uploading = ref(false);
const uploadError = computed(() => usePage().props.errors?.file ?? null);

function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;

    uploading.value = true;
    router.post(route('activities.upload'), { file }, {
        forceFormData: true,
        preserveScroll: true,
        onFinish: () => { uploading.value = false; },
    });
}
</script>

<template>
    <Head title="FIT-Datei" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-canvas" data-device-page="fit">
            <PageHeader width="max-w-2xl" title="FIT-Datei" :back="route('more.devices')" back-label="Geräte & Apps" />

            <div class="mx-auto max-w-2xl space-y-5 px-4 pb-10 pt-3 lg:px-8">
                <div class="rounded-card bg-surface p-4" data-device-state>
                    <p class="text-[17px] leading-snug text-ink">Eine Einheit, die keine Verbindung liefert, etwa eine Fahrt auf Zwift ohne Strava: die FIT-Datei hier hochladen. Sie zählt wie jede andere Aktivität und erfüllt die geplante Einheit des Tages.</p>
                </div>

                <p v-if="uploadError" role="alert" class="rounded-field bg-danger-soft px-3 py-2 text-[15px] text-danger-ink">{{ uploadError }}</p>

                <input ref="fileInput" type="file" accept=".fit" class="hidden" @change="upload" />
                <AppButton variant="primary" class="w-full" :loading="uploading" :disabled="uploading" data-fit-upload @click="fileInput?.click()">Hochladen</AppButton>
                <p class="mx-1 text-[13px] text-ink-3">Eine Datei mit der Endung .fit, aus Zwift, Garmin Connect oder der App deiner Uhr.</p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
