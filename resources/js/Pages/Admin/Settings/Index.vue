<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    config:       Object,
    openaiStatus: Object,
});

const page  = usePage();
const flash = computed(() => page.props.flash ?? {});

const sendingPush      = ref(false);

// Kostenbremse in Euro, im Admin änderbar (seit 22.11.2026). 0 = unbegrenzt.
const budgetForm = useForm({
    daily_eur: props.config.openai_budget_daily ?? 0,
    user_eur:  props.config.openai_budget_user ?? 0,
});
function saveBudget() {
    budgetForm.patch(route('admin.settings.budget'), { preserveScroll: true });
}
// Das große Update (29.12.2026): ab wann das mutige Design für alle gilt.
// Berliner Zeit, leer = aus (dann gilt nur die Vorschau je Konto).
const bigUpdateForm = useForm({ live_at: props.config.big_update_live_at ?? '' });
function saveBigUpdate() {
    bigUpdateForm
        .transform((data) => ({ live_at: data.live_at || null }))
        .patch(route('admin.settings.big-update'), { preserveScroll: true });
}
function clearBigUpdate() {
    bigUpdateForm.live_at = '';
    saveBigUpdate();
}
function sendTestPush() {
    sendingPush.value = true;
    router.post(route('admin.settings.test-push'), {}, {
        preserveScroll: true,
        onFinish: () => { sendingPush.value = false; },
    });
}

const modelLabels = {
    'gpt-6-astra':         { label: 'GPT-6 Astra',   sub: 'Für die härtesten Aufgaben — 10 $ / 50 $ je 1M Token' },
    'gpt-5.6-sol':         { label: 'GPT-5.6 Sol',   sub: 'Event-Plan — 4 $ / 20 $ je 1M Token (Aktionspreis)' },
    'gpt-5.6-terra':       { label: 'GPT-5.6 Terra', sub: 'Coach-Chat, Schwellenpace — 2 $ / 12 $ je 1M Token' },
    'gpt-5.6-luna':        { label: 'GPT-5.6 Luna',  sub: 'Profil-Schätzung, Empfehlung, Review, Messages, Ernährung u.a. — 0,20 $ / 1,20 $ je 1M Token' },
    'gpt-5.5':             { label: 'GPT-5.5',       sub: 'Vorgänger des Hauptmodells' },
    'gpt-5.4-mini':        { label: 'GPT-5.4 mini',  sub: 'Vorgänger des kleinen Modells' },
    'gpt-4o':              { label: 'GPT-4o',        sub: 'Leistungsstärkstes GPT-4 Modell' },
    'gpt-4o-mini':         { label: 'GPT-4o mini',   sub: 'Schnell & günstig' },
};

/**
 * Die Beschriftung zu einer Modell-ID, auch mit Datumsanhang.
 *
 * `gpt-5.5-2026-04-23` stand hier einmal als eigener Schlüssel — und beim
 * nächsten Stichtag von OpenAI wäre er ins Leere gelaufen. Denselben Fehler
 * hatte die Preistabelle in `AiLog`, dort mit teureren Folgen: sie rechnete
 * still mit GPT-4o-Preisen weiter.
 */
function modelInfo(id) {
    if (!id) return null;

    return modelLabels[id] ?? modelLabels[String(id).replace(/-\d{4}-\d{2}-\d{2}$/, '')] ?? null;
}
</script>

<template>
    <Head title="Admin – Einstellungen" />

    <AdminLayout>
        <template #header>
            <PageHeader title="Einstellungen" :back="route('admin.more')" />
        </template>

        <div class="px-4 py-4 lg:px-8 lg:py-6 space-y-6">

            <!-- Flash -->
            <div v-if="flash.success" class="flex items-center gap-3 px-4 py-3 bg-success-soft border border-success/25 rounded-field text-sm text-success-ink">
                <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                {{ flash.success }}
            </div>
            <div v-if="flash.error" class="flex items-center gap-3 px-4 py-3 bg-danger-soft border border-danger/25 rounded-field text-sm text-danger-ink">
                <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                {{ flash.error }}
            </div>

            <!-- ── KI-Konfiguration ──────────────────────────────── -->
            <div class="bg-surface rounded-card divide-y divide-line shadow-card">
                <div class="px-6 py-4">
                    <h2 class="text-sm font-semibold text-ink-2">KI-Konfiguration</h2>
                    <p class="text-xs text-ink-3 mt-0.5">Konfiguration via OPENAI_API_KEY, OPENAI_MODEL, OPENAI_MODEL_MID, OPENAI_MODEL_MINI</p>
                </div>

                <!-- Hauptmodell -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">Hauptmodell</p>
                        <p class="text-xs text-ink-3 mt-0.5">
                            {{ modelInfo(config.openai_model)?.sub ?? 'OPENAI_MODEL' }}
                        </p>
                    </div>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold bg-accent-soft text-accent-ink">
                        {{ modelInfo(config.openai_model)?.label ?? config.openai_model }}
                    </span>
                </div>

                <!-- Mittleres Modell -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">Mittleres Modell</p>
                        <p class="text-xs text-ink-3 mt-0.5">
                            {{ modelInfo(config.openai_model_mid)?.sub ?? 'OPENAI_MODEL_MID' }}
                        </p>
                    </div>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold bg-info-soft text-info-ink">
                        {{ modelInfo(config.openai_model_mid)?.label ?? config.openai_model_mid }}
                    </span>
                </div>

                <!-- Mini-Modell -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">Mini-Modell</p>
                        <p class="text-xs text-ink-3 mt-0.5">
                            {{ modelInfo(config.openai_model_mini)?.sub ?? 'OPENAI_MODEL_MINI' }}
                        </p>
                    </div>
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold bg-info-soft text-info-ink">
                        {{ modelInfo(config.openai_model_mini)?.label ?? config.openai_model_mini }}
                    </span>
                </div>

                <!-- Kostenbremsen -->
                <form class="px-6 py-4 space-y-3" @submit.prevent="saveBudget">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-sm font-medium text-ink">Kostenbremse</p>
                            <p class="text-xs text-ink-3 mt-0.5">Euro pro Tag, 0 = unbegrenzt. Flex {{ config.openai_flex ? 'an' : 'aus' }}.</p>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="text-xs text-ink-3">Alle zusammen</span>
                            <input v-model="budgetForm.daily_eur" type="number" min="0" max="100" step="0.1" inputmode="decimal"
                                class="mt-1 w-full text-base sm:text-sm border-0 rounded-field px-3 py-2 bg-surface text-ink focus:outline-none focus:ring-2 focus:ring-danger/40" />
                        </label>
                        <label class="block">
                            <span class="text-xs text-ink-3">Je Athlet (Vorgabe)</span>
                            <input v-model="budgetForm.user_eur" type="number" min="0" max="100" step="0.05" inputmode="decimal"
                                class="mt-1 w-full text-base sm:text-sm border-0 rounded-field px-3 py-2 bg-surface text-ink focus:outline-none focus:ring-2 focus:ring-danger/40" />
                        </label>
                    </div>
                    <p v-if="budgetForm.errors.daily_eur || budgetForm.errors.user_eur" class="text-xs text-danger">
                        {{ budgetForm.errors.daily_eur || budgetForm.errors.user_eur }}
                    </p>
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-xs text-ink-3">Der Plan zählt nicht ins Athletenbudget. Abweichungen je Athlet stehen auf der Athletenseite.</p>
                        <button type="submit" :disabled="budgetForm.processing || !budgetForm.isDirty"
                            class="shrink-0 px-4 py-2 rounded-full text-sm font-semibold bg-accent text-on-accent active:opacity-80 disabled:opacity-40">
                            {{ budgetForm.processing ? '…' : 'Sichern' }}
                        </button>
                    </div>
                </form>

                <!-- API Key -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">API-Key</p>
                        <p class="text-xs text-ink-3 mt-0.5">OPENAI_API_KEY</p>
                    </div>
                    <span v-if="config.openai_key_set"
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-success-soft text-success-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-success"></span>
                        Konfiguriert
                    </span>
                    <span v-else
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-danger-soft text-danger-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-danger"></span>
                        Fehlt
                    </span>
                </div>

                <!-- API Status -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">API-Status</p>
                        <p class="text-xs text-ink-3 mt-0.5">
                            Verbindungstest beim Seitenaufruf
                            <span v-if="openaiStatus.ms" class="ml-1 text-ink-3">({{ openaiStatus.ms }} ms)</span>
                        </p>
                    </div>
                    <div v-if="openaiStatus.ok"
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-success-soft text-success-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-success animate-pulse"></span>
                        Erreichbar
                    </div>
                    <div v-else
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-danger-soft text-danger-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-danger"></span>
                        Nicht erreichbar
                    </div>
                </div>

                <!-- Error detail -->
                <div v-if="!openaiStatus.ok && openaiStatus.error" class="px-6 py-3">
                    <p class="text-xs text-danger font-mono break-all">{{ openaiStatus.error }}</p>
                </div>
            </div>

            <!-- ── E-Mail ───────────────────────────────────────── -->
            <div class="bg-surface rounded-card divide-y divide-line shadow-card">
                <div class="px-6 py-4">
                    <h2 class="text-sm font-semibold text-ink-2">E-Mail</h2>
                    <p class="text-xs text-ink-3 mt-0.5">Konfiguration via MAIL_MAILER, MAIL_HOST, MAIL_FROM_ADDRESS</p>
                </div>

                <div v-for="row in [
                    { label: 'Mailer',    value: config.mail_mailer },
                    { label: 'SMTP-Host', value: config.mail_host },
                    { label: 'Absender',  value: config.mail_from },
                ]" :key="row.label" class="px-6 py-3 flex items-center justify-between">
                    <p class="text-sm text-ink-3">{{ row.label }}</p>
                    <span class="text-sm font-mono font-medium"
                        :class="row.label === 'Mailer' && row.value === 'log'
                            ? 'text-warn-ink'
                            : 'text-ink'">
                        {{ row.value }}
                        <span v-if="row.label === 'Mailer' && row.value === 'log'" class="text-xs font-sans font-normal text-warn"> ⚠ Mails werden nur geloggt</span>
                    </span>
                </div>
            </div>

            <!-- ── Push-Benachrichtigungen ───────────────────────── -->
            <div class="bg-surface rounded-card divide-y divide-line shadow-card">
                <div class="px-6 py-4">
                    <h2 class="text-sm font-semibold text-ink-2">Push-Benachrichtigungen</h2>
                    <p class="text-xs text-ink-3 mt-0.5">VAPID-Keys via VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY</p>
                </div>

                <!-- VAPID Key -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">VAPID-Key</p>
                        <p class="text-xs text-ink-3 mt-0.5">Für Web-Push-Verschlüsselung</p>
                    </div>
                    <span v-if="config.push_key_set"
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-success-soft text-success-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-success"></span>
                        Konfiguriert
                    </span>
                    <span v-else
                        class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-danger-soft text-danger-ink">
                        <span class="h-1.5 w-1.5 rounded-full bg-danger"></span>
                        Fehlt
                    </span>
                </div>

                <!-- Test Push -->
                <div class="px-6 py-4 flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-ink">Test-Push senden</p>
                        <p class="text-xs text-ink-3 mt-0.5">
                            Sendet eine Test-Benachrichtigung an deinen Account
                        </p>
                    </div>
                    <button
                        @click="sendTestPush"
                        :disabled="sendingPush || !config.push_key_set"
                        class="px-4 py-2 rounded-field text-sm font-semibold text-white transition-colors"
                        :class="(sendingPush || !config.push_key_set)
                            ? 'bg-surface-3 cursor-not-allowed text-ink-3'
                            : 'bg-danger hover:opacity-90'"
                    >
                        {{ sendingPush ? 'Wird gesendet…' : 'Test senden' }}
                    </button>
                </div>
            </div>

            <!-- Nachrichten an Athleten: eigene Seite seit 18.11.2026 -->
            <Link :href="route('admin.push.index')" class="flex items-center justify-between rounded-card bg-surface px-6 py-4 shadow-card">
                <span class="text-sm font-semibold text-ink-2">Nachricht an Athleten senden</span>
                <span class="text-sm text-accent">Push senden ›</span>
            </Link>

            <!-- ── Großes Update (29.12.2026) ─────────────────────── -->
            <form data-big-update class="bg-surface rounded-card divide-y divide-line shadow-card" @submit.prevent="saveBigUpdate">
                <div class="px-6 py-4 flex items-center justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-semibold text-ink-2">Großes Update</h2>
                        <p class="text-xs text-ink-3 mt-0.5">Mutiges Design für alle</p>
                    </div>
                    <span class="inline-flex shrink-0 items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium"
                        :class="config.big_update_live ? 'bg-success-soft text-success-ink' : (config.big_update_live_at ? 'bg-warn-soft text-warn-ink' : 'bg-surface-2 text-ink-3')">
                        {{ config.big_update_live ? 'Live für alle' : (config.big_update_live_at ? 'Geplant' : 'Aus') }}
                    </span>
                </div>
                <div class="px-6 py-4 space-y-3">
                    <label class="block">
                        <span class="text-xs text-ink-3">Großes Update live ab</span>
                        <input v-model="bigUpdateForm.live_at" type="datetime-local" data-big-update-at
                            class="mt-1 w-full text-base sm:text-sm border-0 rounded-field px-3 py-2 bg-surface-2 text-ink focus:outline-none focus:ring-2 focus:ring-danger/40" />
                    </label>
                    <p v-if="bigUpdateForm.errors.live_at" class="text-xs text-danger">{{ bigUpdateForm.errors.live_at }}</p>
                    <p class="text-xs text-ink-3">
                        Ab diesem Zeitpunkt (Berliner Zeit) sehen alle Athleten das mutige Design, in der App, im Widget und in der Live Activity.
                        Vorher sehen es nur Konten mit Vorschau. Punkte und Shop lesen denselben Zeitpunkt, sobald ihr Teil auf main ist: den Zeitpunkt erst setzen, wenn beide Teile da sind.
                        Leer heißt aus. Wochenvorschau und Coach-Vorschläge für neue Einheiten bleiben bei der Vorschau je Konto.
                    </p>
                    <div class="flex items-center justify-end gap-3">
                        <button v-if="config.big_update_live_at" type="button" :disabled="bigUpdateForm.processing" @click="clearBigUpdate"
                            class="px-4 py-2 rounded-full text-sm font-semibold text-danger active:opacity-80 disabled:opacity-40">
                            Zeitpunkt löschen
                        </button>
                        <button type="submit" :disabled="bigUpdateForm.processing || !bigUpdateForm.isDirty"
                            class="shrink-0 px-4 py-2 rounded-full text-sm font-semibold bg-accent text-on-accent active:opacity-80 disabled:opacity-40">
                            {{ bigUpdateForm.processing ? '…' : 'Sichern' }}
                        </button>
                    </div>
                </div>
            </form>

            <!-- ── Wartung (eigene Seite seit 28.12.2026) ─────────── -->
            <Link :href="route('admin.maintenance')" class="flex items-center justify-between bg-surface rounded-card shadow-card px-6 py-4">
                <span class="text-sm font-semibold text-ink-2">Wartung</span>
                <span class="text-xs" :class="config.maintenance_mode ? 'text-warn' : 'text-ink-3'">{{ config.maintenance_mode ? 'läuft' : 'ankündigen oder starten' }} ›</span>
            </Link>

            <!-- ── System-Info ───────────────────────────────────── -->
            <div class="bg-surface rounded-card divide-y divide-line shadow-card">
                <div class="px-6 py-4">
                    <h2 class="text-sm font-semibold text-ink-2">System-Info</h2>
                </div>

                <div v-for="row in [
                    { label: 'PHP-Version',      value: config.php_version },
                    { label: 'Laravel-Version',  value: config.laravel_version },
                    { label: 'Umgebung',         value: config.app_env },
                    { label: 'App-URL',          value: config.app_url },
                ]" :key="row.label" class="px-6 py-3 flex items-center justify-between">
                    <p class="text-sm text-ink-3">{{ row.label }}</p>
                    <p class="text-sm font-mono font-medium text-ink">{{ row.value }}</p>
                </div>
            </div>

        </div>
    </AdminLayout>
</template>
