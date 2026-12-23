<script setup>
const HOOK_NAMES = { whoop: 'WHOOP', polar: 'Polar', rouvy: 'ROUVY', suunto: 'Suunto' };
import AdminLayout from '@/Layouts/AdminLayout.vue';
import AdminPage from '@/Components/Admin/AdminPage.vue';
import AdminSection from '@/Components/Admin/AdminSection.vue';
import SystemTabs from '@/Components/Admin/SystemTabs.vue';
import Dot from '@/Components/Admin/Dot.vue';
import { hm, when as whenShort } from '@/Composables/useAdminFormat';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    queues:       Array,
    failedJobs:   Object,
    planHealth:   Object,
    integrations: Object,
    environment:  Object,
    summary:      Object,
    webhookHits:  Object,
    providerHooks: Object,
    liveActivities: { type: Object, default: () => ({ devices: [], activities: [] }) },
    watchdog:     { type: Array, default: () => [] },
    failureGroups: { type: Array, default: () => [] },
    providers:    { type: Array, default: () => [] },
    planChecker:  { type: Object, default: () => ({ revisions: 0, items: [], total: 0 }) },
});

const now = new Date().toISOString();

function retryGroup(g) { act('post', route('admin.system.failed.group.retry'), 'g-retry-' + g.job, { data: { uuids: g.uuids } }); }
function forgetGroup(g) { act('post', route('admin.system.failed.group.forget'), 'g-forget-' + g.job, { data: { uuids: g.uuids } }); }

const pending = computed(() => (props.queues ?? []).reduce((n, q) => n + (q.pending ?? 0), 0));
const queueStale = computed(() => (props.queues ?? []).some((q) => q.stale));
const overdue = computed(() => props.watchdog.filter((f) => String(f.key).startsWith('overdue')).length);
const planLine = computed(() => [
    `${props.planChecker.revisions} ${props.planChecker.revisions === 1 ? 'Plan' : 'Pläne'} gebaut`,
    props.planHealth?.gaps?.length ? `${props.planHealth.gaps.length} mit Lücken` : 'keine Lücken',
    props.planHealth?.stuck?.length ? `${props.planHealth.stuck.length} hängt` : 'nichts hängt',
].join(' · '));

const page  = usePage();
const flash = computed(() => page.props.flash ?? {});

const busy = ref(null);

function act(method, url, key, options = {}) {
    busy.value = key;
    const { data = {}, ...rest } = options;
    options = rest;
    router[method](url, data, {
        preserveScroll: true,
        ...options,
        onFinish: () => { busy.value = null; },
    });
}

// ── Ableitungen ──────────────────────────────────────────────────────────

/**
 * Das Urteil kommt aus `SystemHealth::summary()` — dieselbe Quelle wie die
 * Warnzeile auf der Übersicht.
 *
 * Vorher entschied diese Seite selbst, und zwar nach anderen Kriterien:
 * die Übersicht meldete „5 Einheit(en) ohne Plan", während hier daneben
 * „Keine Auffälligkeiten" stand. Zwei Urteile über dieselben Daten.
 */
const headline = computed(() => {
    const issues = props.summary?.issues ?? [];

    if (issues.length === 0) return { tone: 'success', text: 'Keine Auffälligkeiten.' };

    return {
        tone: props.summary.severe ? 'danger' : 'warn',
        text: issues.join(' · '),
    };
});

const toneClass = {
    success: 'bg-success-soft border-success/25 text-success-ink',
    warn:    'bg-warn-soft border-warn/25 text-warn-ink',
    danger:  'bg-danger-soft border-danger/25 text-danger-ink',
};

function when(value) {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return String(value);
    return d.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function day(value) {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return String(value);
    return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: '2-digit' });
}

/** Wie lange ist das her, in Tagen — für „kommt hier noch etwas rein?". */
function daysAgo(value) {
    if (!value) return null;
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return null;
    return Math.floor((Date.now() - d.getTime()) / 86400000);
}
</script>

<template>
    <Head title="System" />

    <AdminLayout>
        <AdminPage title="System" :eyebrow="`Stand ${hm(now)}`" width="wide">
            <SystemTabs current="status" />

            <div class="grid grid-cols-1 gap-[18px] lg:grid-cols-2">
                <div class="flex flex-col gap-[18px]">
                    <!-- Fehler, gruppiert -->
                    <AdminSection title="Fehler">
                        <p v-if="!failureGroups.length" class="rounded-[14px] bg-surface px-3.5 py-3 text-[15px] text-ink-3">Keine fehlgeschlagenen Aufgaben.</p>
                        <div v-for="g in failureGroups" :key="g.job + g.reason" class="flex flex-col gap-2 rounded-[14px] bg-surface p-3.5">
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-[16px] font-bold">{{ g.label }}</span>
                                <span class="rounded-md bg-danger-soft px-[7px] py-0.5 text-[13px] font-bold tabular-nums text-danger-ink">{{ g.count }}×</span>
                            </div>
                            <div class="break-words rounded-lg bg-canvas px-2.5 py-2 font-mono text-[14px] text-ink-2">{{ g.reason || 'ohne Meldung' }}</div>
                            <div class="text-[13px] text-ink-3">zuerst {{ whenShort(g.first) }}<template v-if="g.count > 1">, zuletzt {{ whenShort(g.last) }}</template></div>
                            <div class="flex gap-2">
                                <button type="button" class="h-9 flex-1 rounded-[10px] bg-surface-2 text-[15px] font-semibold disabled:opacity-40" :disabled="busy !== null" @click="retryGroup(g)">Erneut</button>
                                <Link :href="route('admin.system.logs', { q: g.search })" class="flex h-9 flex-1 items-center justify-center rounded-[10px] bg-surface-2 text-[15px] font-semibold">Im Log</Link>
                                <button type="button" class="h-9 flex-1 rounded-[10px] bg-surface-2 text-[15px] font-semibold text-danger disabled:opacity-40" :disabled="busy !== null" @click="forgetGroup(g)">Verwerfen</button>
                            </div>
                        </div>
                    </AdminSection>

                    <!-- Plan-Prüfer -->
                    <AdminSection title="Plan-Prüfer, 7 Tage">
                        <div class="flex flex-col gap-2.5 rounded-[14px] bg-surface p-3.5">
                            <div v-if="planChecker.items.length" class="grid grid-cols-[1fr_34px] gap-x-2.5 gap-y-2 text-[15px]">
                                <template v-for="it in planChecker.items" :key="it.label">
                                    <span>{{ it.label }}</span><span class="text-right font-bold tabular-nums">{{ it.count }}</span>
                                </template>
                            </div>
                            <p v-else class="m-0 text-[15px] text-ink-3">Der Prüfer musste nichts korrigieren.</p>
                            <div class="border-t-[0.5px] border-line pt-2.5 text-[13px] text-ink-3">{{ planLine }}</div>
                        </div>
                    </AdminSection>
                </div>

                <div class="flex flex-col gap-[18px]">
                    <!-- Anbindungen -->
                    <AdminSection title="Anbindungen">
                        <div class="overflow-hidden rounded-[14px] bg-surface">
                            <component :is="p.anchor ? 'a' : 'div'" v-for="(p, i) in providers" :key="p.key" :href="p.anchor ? `#${p.anchor}` : undefined"
                                class="flex items-center gap-2.5 px-3.5 py-[11px]" :class="[i < providers.length - 1 ? 'border-b-[0.5px] border-line' : '', p.anchor ? 'active:bg-surface-2' : '']">
                                <Dot :tone="p.tone" />
                                <span class="flex-1 text-[16px]">{{ p.name }}</span>
                                <span class="text-right text-[15px]" :class="p.tone === 'warn' ? 'text-warn-ink' : 'text-ink-3'">{{ p.value }}</span>
                            </component>
                        </div>
                        <div class="px-1 text-[13px] text-ink-3">Strava, WHOOP, Polar und ROUVY: Tipp führt zu den letzten Aufrufen mit Athlet und Ergebnis.</div>
                    </AdminSection>

                    <!-- Maschine -->
                    <AdminSection title="Maschine">
                        <div class="overflow-hidden rounded-[14px] bg-surface">
                            <div class="flex justify-between gap-3 border-b-[0.5px] border-line px-3.5 py-[11px]">
                                <span class="text-[16px]">Warteschlange</span>
                                <span class="text-[15px]" :class="queueStale ? 'font-semibold text-danger-ink' : 'text-ink-3'">{{ queueStale ? 'steht' : pending ? `${pending} wartend` : 'leer' }}</span>
                            </div>
                            <div class="flex justify-between gap-3 border-b-[0.5px] border-line px-3.5 py-[11px]">
                                <span class="text-[16px]">Wächter</span>
                                <span class="text-right text-[15px]" :class="watchdog.length ? 'font-semibold text-warn-ink' : 'text-success-ink'">{{ watchdog.length ? (overdue ? `${overdue} Befehl(e) überfällig` : `${watchdog.length} Befund(e)`) : 'alles pünktlich' }}</span>
                            </div>
                            <div class="flex justify-between gap-3 px-3.5 py-[11px]">
                                <span class="text-[16px]">Umgebung</span>
                                <span class="text-right text-[15px]" :class="environment.debug ? 'text-danger-ink' : 'text-ink-3'">Laravel {{ String(environment.laravel).split('.')[0] }} · Log {{ environment.log_level }}<template v-if="environment.debug"> · Debug an</template></span>
                            </div>
                        </div>
                    </AdminSection>
                </div>
            </div>

            <div class="px-1 pt-2 text-[13px] font-semibold uppercase text-ink-3">Im Detail</div>
        <div class="space-y-6">
            <!-- ── Ein Satz zum Zustand ──────────────────────────────── -->
            <div class="flex flex-wrap items-center gap-3 px-4 py-3 border rounded-field text-sm font-medium"
                :class="toneClass[headline.tone]">
                <span>{{ headline.text }}</span>
                <Link :href="route('admin.system.logs')" class="ml-auto text-xs underline">Log ansehen</Link>
            </div>

            <!-- ── Was der Wächter meldet ────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Wächter</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Dieselben Befunde, die <span class="font-mono">perf:watch</span> täglich per Push schickt.
                        Hier nur angesehen — das verbraucht keine Nachricht.
                    </p>
                </div>

                <div v-if="watchdog.length === 0" class="px-6 py-5 text-sm text-ink-3">
                    Keine Auffälligkeiten.
                </div>
                <div v-else class="divide-y divide-line">
                    <div v-for="f in watchdog" :key="f.key" class="px-6 py-3 flex items-start gap-3">
                        <span class="mt-1.5 w-1.5 h-1.5 rounded-full bg-warn shrink-0"></span>
                        <div class="min-w-0">
                            <p class="text-sm text-ink">{{ f.message }}</p>
                            <p class="text-xs text-ink-3 font-mono mt-0.5">{{ f.key }}</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── Queues ────────────────────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Warteschlangen</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Nicht die Menge zählt, sondern das Alter: wartet die älteste Aufgabe seit Minuten,
                        arbeitet der Worker dieser Queue nicht.
                    </p>
                </div>

                <div class="grid gap-px bg-line sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="q in queues" :key="q.queue" class="bg-surface px-6 py-4">
                        <div class="flex items-center justify-between">
                            <p class="text-sm font-semibold text-ink">{{ q.queue }}</p>
                            <span v-if="q.stale" class="px-2 py-0.5 rounded-full text-xs font-medium bg-danger-soft text-danger-ink">steht</span>
                            <span v-else-if="q.pending > 0" class="px-2 py-0.5 rounded-full text-xs font-medium bg-info-soft text-info-ink">läuft</span>
                            <span v-else class="px-2 py-0.5 rounded-full text-xs font-medium bg-success-soft text-success-ink">leer</span>
                        </div>
                        <p class="mt-2 text-2xl font-bold text-ink tabular-nums">{{ q.pending }}</p>
                        <p class="text-xs text-ink-3">
                            wartend<span v-if="q.reserved > 0">, davon {{ q.reserved }} in Arbeit</span>
                        </p>
                        <p v-if="q.pending > 0" class="mt-1 text-xs" :class="q.stale ? 'text-danger-ink font-medium' : 'text-ink-3'">
                            älteste seit {{ q.waiting_min }} min
                        </p>
                    </div>
                </div>
            </div>

            <!-- ── Ruft Strava an? ───────────────────────────────────── -->
            <div id="strava" class="scroll-mt-4 bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Strava-Webhook</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Jeder Anruf von Strava, festgehalten bevor irgendetwas gefiltert wird — in der
                        Datenbank, nicht im Log: der Container schreibt in seinen Ausgabestrom, nicht in
                        eine Datei. Steht hier nichts, ruft Strava nicht an, und dann liegt es nicht an
                        Zone3.
                    </p>
                </div>

                <div class="px-6 py-4">
                    <p v-if="!webhookHits.total" class="text-sm text-warn-ink font-medium">
                        Noch kein einziger Anruf verzeichnet.
                    </p>
                    <p v-else class="text-sm text-ink">
                        {{ webhookHits.total }} Anruf(e), zuletzt {{ when(webhookHits.last_at) }}
                    </p>
                </div>

                <div v-if="webhookHits.recent.length" class="overflow-x-auto border-t border-line">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Wann</th>
                                <th class="px-3 py-2 text-left font-medium">Ereignis</th>
                                <th class="px-3 py-2 text-left font-medium">Athlet</th>
                                <th class="px-6 py-2 text-left font-medium">Ergebnis</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="(h, i) in webhookHits.recent" :key="i">
                                <td class="px-6 py-2 text-ink-3 whitespace-nowrap">{{ when(h.at) }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ h.aspect }}</td>
                                <td class="px-3 py-2 text-ink whitespace-nowrap">{{ h.user ?? h.owner ?? '—' }}</td>
                                <td class="px-6 py-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs"
                                        :class="h.outcome === 'imported'
                                            ? 'bg-success-soft text-success-ink'
                                            : 'bg-surface-3 text-ink-3'">
                                        {{ h.label }}
                                    </span>
                                    <span v-if="h.note" class="ml-2 text-xs text-ink-3">{{ h.note }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ── Rufen WHOOP, Polar und ROUVY an? ─────────────────────────── -->
            <div v-for="(hooks, key) in providerHooks" :id="key" :key="key" class="scroll-mt-4 bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">{{ HOOK_NAMES[key] ?? key }}-Webhook</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Jeder Aufruf, festgehalten bevor gefiltert wird. Steht hier nichts, obwohl ein
                        Athlet verbunden ist und trainiert hat, schickt {{ HOOK_NAMES[key] ?? key }} nichts.
                    </p>
                </div>

                <div class="px-6 py-4">
                    <p v-if="!hooks.total" class="text-sm text-ink-3">Noch kein Aufruf verzeichnet.</p>
                    <p v-else class="text-sm text-ink">
                        {{ hooks.total }} Aufruf(e), zuletzt {{ when(hooks.last_at) }}
                    </p>
                </div>

                <div v-if="hooks.recent.length" class="overflow-x-auto border-t border-line">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Wann</th>
                                <th class="px-3 py-2 text-left font-medium">Ereignis</th>
                                <th class="px-3 py-2 text-left font-medium">Athlet</th>
                                <th class="px-6 py-2 text-left font-medium">Ergebnis</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="(h, i) in hooks.recent" :key="i">
                                <td class="px-6 py-2 text-ink-3 whitespace-nowrap">{{ when(h.at) }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ h.event }}</td>
                                <td class="px-3 py-2 text-ink whitespace-nowrap">{{ h.user ?? '—' }}</td>
                                <td class="px-6 py-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs"
                                        :class="['imported', 'attached', 'deleted'].includes(h.outcome)
                                            ? 'bg-success-soft text-success-ink'
                                            : h.outcome === 'bad_signature'
                                                ? 'bg-warn-soft text-warn-ink'
                                                : 'bg-surface-3 text-ink-3'">
                                        {{ h.label }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ── Live Activities ──────────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Live Activities</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Geräte mit Start-Token und die Activities der letzten sieben Tage, mit Apples Antwort
                        auf den letzten Push. Steht eine laufende Activity hier nicht, hat die App ihr
                        Update-Token nie gemeldet — dann kann der Server sie weder ändern noch beenden.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Gerät von</th>
                                <th class="px-3 py-2 text-left font-medium">Gemeldet</th>
                                <th class="px-3 py-2 text-left font-medium">Zuletzt gestartet</th>
                                <th class="px-6 py-2 text-left font-medium">Letzter Push</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-if="!liveActivities.devices.length"><td colspan="4" class="px-6 py-3 text-ink-3">Kein Gerät gemeldet.</td></tr>
                            <tr v-for="(d, i) in liveActivities.devices" :key="'d' + i">
                                <td class="px-6 py-2 text-ink whitespace-nowrap">{{ d.user ?? '—' }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ when(d.registered) }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ d.started_on ?? '—' }}</td>
                                <td class="px-6 py-2 text-ink-3 whitespace-nowrap">{{ d.last_result ?? '—' }}<span v-if="d.last_push"> · {{ when(d.last_push) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="overflow-x-auto border-t border-line">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Activity von</th>
                                <th class="px-3 py-2 text-left font-medium">Tag</th>
                                <th class="px-3 py-2 text-left font-medium">Token gemeldet</th>
                                <th class="px-3 py-2 text-left font-medium">Beendet</th>
                                <th class="px-6 py-2 text-left font-medium">Letzter Push</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-if="!liveActivities.activities.length"><td colspan="5" class="px-6 py-3 text-ink-3">Keine Activity mit Update-Token.</td></tr>
                            <tr v-for="(a, i) in liveActivities.activities" :key="'a' + i">
                                <td class="px-6 py-2 text-ink whitespace-nowrap">{{ a.user ?? '—' }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ a.day }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ when(a.registered) }}</td>
                                <td class="px-3 py-2 text-ink-3 whitespace-nowrap">{{ a.ended ? when(a.ended) : 'läuft' }}</td>
                                <td class="px-6 py-2 text-ink-3 whitespace-nowrap">
                                    <template v-if="a.last_event">{{ a.last_event }}: {{ a.last_result ?? '—' }} · {{ when(a.last_push) }}</template>
                                    <template v-else>—</template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ── Fehlgeschlagene Aufgaben ──────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-ink-2">Fehlgeschlagene Aufgaben ({{ failedJobs.total }})</h2>
                        <p class="text-xs text-ink-3 mt-0.5">Eine Klasse, die mehrfach auftaucht, ist ein Fehler — kein Pech.</p>
                    </div>
                    <div v-if="failedJobs.total > 0" class="flex gap-2">
                        <button
                            class="px-3 py-1.5 rounded-field text-xs font-medium bg-accent text-on-accent disabled:opacity-50"
                            :disabled="busy === 'retry-all'"
                            @click="act('post', route('admin.system.failed.retry-all'), 'retry-all')">
                            Alle erneut versuchen
                        </button>
                        <button
                            class="px-3 py-1.5 rounded-field text-xs font-medium bg-danger-soft text-danger-ink disabled:opacity-50"
                            :disabled="busy === 'flush'"
                            @click="act('delete', route('admin.system.failed.flush'), 'flush')">
                            Liste leeren
                        </button>
                    </div>
                </div>

                <div v-if="failedJobs.byClass.length" class="px-6 py-3 border-b border-line flex flex-wrap gap-2">
                    <span v-for="c in failedJobs.byClass" :key="c.job"
                        class="px-2 py-1 rounded-full text-xs bg-warn-soft text-warn-ink">
                        {{ c.job.split('\\').pop() }} · {{ c.count }}
                    </span>
                </div>

                <p v-if="!failedJobs.recent.length" class="px-6 py-6 text-sm text-ink-3">
                    Nichts fehlgeschlagen.
                </p>

                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Aufgabe</th>
                                <th class="px-3 py-2 text-left font-medium">Queue</th>
                                <th class="px-3 py-2 text-left font-medium">Wann</th>
                                <th class="px-3 py-2 text-left font-medium">Grund</th>
                                <th class="px-6 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="j in failedJobs.recent" :key="j.uuid">
                                <td class="px-6 py-3 font-medium text-ink whitespace-nowrap">{{ j.job.split('\\').pop() }}</td>
                                <td class="px-3 py-3 text-ink-3 whitespace-nowrap">{{ j.queue }}</td>
                                <td class="px-3 py-3 text-ink-3 whitespace-nowrap">{{ when(j.failed_at) }}</td>
                                <td class="px-3 py-3 text-ink-3 max-w-md truncate" :title="j.reason">{{ j.reason }}</td>
                                <td class="px-6 py-3 text-right whitespace-nowrap">
                                    <button
                                        class="px-2 py-1 rounded-field text-xs bg-accent-soft text-accent-ink disabled:opacity-50"
                                        :disabled="busy === j.uuid"
                                        @click="act('post', route('admin.system.failed.retry', j.uuid), j.uuid)">
                                        Erneut
                                    </button>
                                    <button
                                        class="ml-1 px-2 py-1 rounded-field text-xs text-ink-3 hover:text-danger-ink disabled:opacity-50"
                                        :disabled="busy === j.uuid"
                                        @click="act('delete', route('admin.system.failed.forget', j.uuid), j.uuid)">
                                        Entfernen
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ── Plan-Gesundheit ───────────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Trainingspläne</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        Eine Lücke ist ein Datum innerhalb der eigenen Spanne eines Plans, an dem keine
                        einzige Einheit steht. Gelesen wird die Datenbank, nicht der Verlauf — der zeigt,
                        was das Modell vorhatte.
                    </p>
                </div>

                <div class="grid gap-px bg-line sm:grid-cols-3">
                    <div class="bg-surface px-6 py-4">
                        <p class="text-2xl font-bold tabular-nums" :class="planHealth.gaps.length ? 'text-warn-ink' : 'text-ink'">
                            {{ planHealth.gaps.length }}
                        </p>
                        <p class="text-xs text-ink-3">Pläne mit Lücken</p>
                    </div>
                    <div class="bg-surface px-6 py-4">
                        <p class="text-2xl font-bold tabular-nums" :class="planHealth.orphans_planned ? 'text-warn-ink' : 'text-ink'">
                            {{ planHealth.orphans_planned }}
                        </p>
                        <p class="text-xs text-ink-3">
                            geplante Einheiten ohne Plan — unsichtbar für den Athleten
                            <span class="block">({{ planHealth.orphans_total }} insgesamt ohne Plan)</span>
                        </p>
                    </div>
                    <div class="bg-surface px-6 py-4">
                        <p class="text-2xl font-bold tabular-nums" :class="planHealth.stuck.length ? 'text-danger-ink' : 'text-ink'">
                            {{ planHealth.stuck.length }}
                        </p>
                        <p class="text-xs text-ink-3">hängende Generierungen</p>
                    </div>
                </div>

                <div v-if="planHealth.gaps.length" class="divide-y divide-line border-t border-line">
                    <div v-for="g in planHealth.gaps" :key="g.user_id" class="px-6 py-4 flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <Link :href="route('admin.users.show', g.user_id)" class="text-sm font-medium text-ink hover:text-accent-ink">
                                {{ g.name }}
                            </Link>
                            <p class="text-xs text-ink-3 mt-0.5">
                                <span v-for="d in g.dates.slice(0, 6)" :key="d" class="mr-2">{{ day(d) }}</span>
                                <span v-if="g.dates.length > 6">+{{ g.dates.length - 6 }} weitere</span>
                            </p>
                        </div>
                        <button
                            class="px-3 py-1.5 rounded-field text-xs font-medium bg-warn-soft text-warn-ink disabled:opacity-50"
                            :disabled="busy === `gap-${g.user_id}`"
                            @click="act('post', route('admin.system.plan-gaps.fill', g.user_id), `gap-${g.user_id}`)">
                            Mit Ruhetagen schliessen
                        </button>
                    </div>
                </div>

                <div v-if="planHealth.stuck.length" class="border-t border-line divide-y divide-line">
                    <div v-for="s in planHealth.stuck" :key="s.event_id" class="px-6 py-3 text-sm">
                        <span class="text-ink font-medium">{{ s.name }}</span>
                        <span class="text-ink-3"> — generiert seit {{ when(s.since) }}</span>
                    </div>
                </div>
            </div>

            <!-- ── Anbindungen ───────────────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Strava</h2>
                    <p class="text-xs text-ink-3 mt-0.5">
                        „Verbunden" heisst nur, dass ein Refresh-Token vorliegt — der Zugangstoken
                        selbst laeuft alle paar Stunden ab und wird beim naechsten Abruf automatisch
                        erneuert; das ist kein Fehler. Die Frage, auf die es ankommt, steht rechts:
                        wann zuletzt etwas angekommen ist.
                    </p>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-ink-3 border-b border-line">
                            <tr>
                                <th class="px-6 py-2 text-left font-medium">Athlet</th>
                                <th class="px-3 py-2 text-left font-medium">Verbindung</th>
                                <th class="px-3 py-2 text-left font-medium">Letzte Aktivität</th>
                                <th class="px-3 py-2 text-left font-medium">Zuletzt importiert</th>
                                <th class="px-6 py-2 text-right font-medium">Gesamt</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="s in integrations.strava" :key="s.user_id">
                                <td class="px-6 py-3">
                                    <Link :href="route('admin.users.show', s.user_id)" class="font-medium text-ink hover:text-accent-ink">
                                        {{ s.name }}
                                    </Link>
                                </td>
                                <td class="px-3 py-3">
                                    <span v-if="s.connected" class="px-2 py-0.5 rounded-full text-xs bg-success-soft text-success-ink">verbunden</span>
                                    <span v-else class="px-2 py-0.5 rounded-full text-xs bg-danger-soft text-danger-ink">neu verbinden</span>
                                    <span v-if="s.error" class="block mt-1 text-xs text-danger-ink">{{ s.error }}</span>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap"
                                    :class="daysAgo(s.last_activity_at) > 10 ? 'text-warn-ink font-medium' : 'text-ink-3'">
                                    {{ day(s.last_activity_at) }}
                                    <span v-if="daysAgo(s.last_activity_at) !== null" class="text-xs">
                                        ({{ daysAgo(s.last_activity_at) }} T)
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-ink-3 whitespace-nowrap">{{ when(s.last_import_at) }}</td>
                                <td class="px-6 py-3 text-right text-ink-3 tabular-nums">{{ s.activities }}</td>
                            </tr>
                            <tr v-if="!integrations.strava.length">
                                <td colspan="5" class="px-6 py-6 text-sm text-ink-3">Kein Konto verbunden.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="integrations.garmin.length" class="border-t border-line">
                    <div class="px-6 py-3 border-b border-line">
                        <h3 class="text-sm font-semibold text-ink-2">Garmin</h3>
                    </div>
                    <div class="divide-y divide-line">
                        <div v-for="g in integrations.garmin" :key="g.user_id" class="px-6 py-3 flex items-center justify-between text-sm">
                            <span class="text-ink">{{ g.name }}</span>
                            <span class="text-ink-3">
                                zuletzt {{ day(g.last_date) }} · {{ g.days }} Tage
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── Umgebung ──────────────────────────────────────────── -->
            <div class="bg-surface rounded-card shadow-card">
                <div class="px-6 py-4 border-b border-line">
                    <h2 class="text-sm font-semibold text-ink-2">Umgebung</h2>
                </div>
                <dl class="grid gap-px bg-line sm:grid-cols-2 lg:grid-cols-4">
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Stand</dt>
                        <dd class="text-sm text-ink font-medium">
                            {{ environment.commit || '—' }}<span v-if="environment.built_at" class="text-ink-3"> · gebaut {{ environment.built_at }}</span>
                        </dd>
                    </div>
                    <div class="bg-surface px-6 py-3 lg:col-span-3">
                        <dt class="text-xs text-ink-3">Letzte Migration</dt>
                        <dd class="text-sm text-ink font-medium break-all">{{ environment.last_migration || '—' }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">PHP</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.php }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Laravel</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.laravel }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Umgebung</dt>
                        <dd class="text-sm font-medium" :class="environment.debug ? 'text-danger-ink' : 'text-ink'">
                            {{ environment.env }}<span v-if="environment.debug"> · Debug an</span>
                        </dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Datenbank</dt>
                        <dd class="text-sm text-ink font-medium">
                            {{ environment.db_driver }}<span v-if="environment.db_size_mb"> · {{ environment.db_size_mb }} MB</span>
                        </dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Queue</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.queue_driver }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Cache</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.cache_driver }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Logging</dt>
                        <dd class="text-sm font-medium"
                            :class="['debug','info'].includes(environment.log_level) ? 'text-ink' : 'text-warn-ink'">
                            {{ environment.log_channel }} · {{ environment.log_stack || '—' }} · {{ environment.log_level }}
                        </dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Hauptmodell</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.model }}</dd>
                    </div>
                    <div class="bg-surface px-6 py-3">
                        <dt class="text-xs text-ink-3">Mini-Modell</dt>
                        <dd class="text-sm text-ink font-medium">{{ environment.model_mini }}</dd>
                    </div>
                </dl>
            </div>
        </div>
        </AdminPage>
    </AdminLayout>
</template>
