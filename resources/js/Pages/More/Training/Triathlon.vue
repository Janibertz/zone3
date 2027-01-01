<script setup>
import BackLink from '@/Components/UI/BackLink.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { TRI } from '@/Composables/useTriathlon';

/**
 * „Deine drei Motoren“ (Mockup T1, Bildschirm 3, von Jan am 20.12.2026
 * abgenommen): drei Karten wie ein Stapel — Schwimmen, Laufen, Rad. Jede
 * Zahl mit Herkunft; was fehlt, ist gestrichelt und sagt, wie es dazukommt.
 */
const props = defineProps({
    swim:    { type: Object, default: null },
    run:     { type: Object, default: null },
    ftp:     { type: Object, default: null },
    ftpTest: { type: Object, default: null },
    bikeEasyHr: { type: Object, default: null },
});

const scheduling = ref(false);
function scheduleTest() {
    scheduling.value = true;
    router.post(route('more.triathlon.ftp-test'), {}, {
        preserveScroll: true,
        onFinish: () => { scheduling.value = false; },
    });
}
</script>

<template>
    <Head title="Drei Motoren" />

    <AuthenticatedLayout>
        <div class="min-h-screen bg-[#0B0B12] pb-12 text-white">
            <div class="mx-auto flex max-w-md flex-col px-[18px] pt-4 lg:pt-10">
                <BackLink :href="route('more')" label="Ich" tone="inherit" class="self-start text-[#FF7A1A]">
                    <Link :href="route('more')" class="tri-k self-start text-[#A1A1AA] active:opacity-60">‹ Ich · Dein Training</Link>
                </BackLink>
                <h1 class="mb-[18px] mt-1.5 text-[38px] font-black leading-[0.95] tracking-[-0.045em]">Deine drei<br>Motoren</h1>

                <!-- Schwimmen -->
                <component :is="swim ? 'div' : Link" :href="swim ? undefined : route('more.swim')"
                    class="relative z-[3] flex -rotate-2 flex-col gap-2 rounded-[22px] p-[18px]"
                    :class="swim ? 'text-[#0B0B12]' : 'border-[2.5px] border-dashed bg-[#0B0B12]'"
                    :style="swim ? { background: TRI.swim } : { borderColor: TRI.swim, color: TRI.swim }">
                    <div class="flex items-center justify-between gap-2.5">
                        <span class="tri-k">Schwimmen · Schwelle</span>
                        <span class="text-xs font-bold">{{ swim ? swim.source : 'fehlt noch' }}</span>
                    </div>
                    <div class="text-[58px] font-black leading-none tracking-[-0.05em]">
                        {{ swim ? swim.value : '? : ? ?' }}<span class="text-lg"> /100 m</span>
                    </div>
                    <p v-if="!swim" class="text-sm leading-snug text-white">
                        Ein Test über 400 und 200 m sagt dein Schwellentempo. Bis dahin schwimmst du nach Gefühl.
                    </p>
                </component>

                <!-- Laufen -->
                <component :is="run ? 'div' : Link" :href="run ? undefined : route('more.run')"
                    class="relative z-[2] -mt-2 flex rotate-[1.5deg] flex-col gap-2 rounded-[22px] p-[18px]"
                    :class="run ? 'text-[#0B0B12]' : 'border-[2.5px] border-dashed bg-[#0B0B12]'"
                    :style="run ? { background: TRI.run } : { borderColor: TRI.run, color: TRI.run }">
                    <div class="flex items-center justify-between gap-2.5">
                        <span class="tri-k">Laufen · Schwelle</span>
                        <span class="text-right text-xs font-bold">{{ run ? run.source : 'fehlt noch' }}</span>
                    </div>
                    <div class="text-[58px] font-black leading-none tracking-[-0.05em]">
                        {{ run ? run.value : '? : ? ?' }}<span class="text-lg"> /km</span>
                    </div>
                    <p v-if="!run" class="text-sm leading-snug text-white">
                        Nach ein paar Läufen mit der Uhr rechnet Zone3 sie aus. Oder du trägst eine Bestzeit ein.
                    </p>
                </component>

                <!-- Rad -->
                <div v-if="ftp" class="relative z-[1] -mt-1.5 flex -rotate-1 flex-col gap-2 rounded-[22px] p-[18px]"
                    :style="{ background: TRI.bike }">
                    <div class="flex items-center justify-between gap-2.5">
                        <span class="tri-k">Rad · FTP</span>
                        <span class="text-xs font-bold">{{ ftp.source }}</span>
                    </div>
                    <div class="text-[58px] font-black leading-none tracking-[-0.05em]">{{ ftp.value }}<span class="text-lg"> W</span></div>
                    <Link :href="route('more.bike', { feld: 'ftp' })" class="self-start text-sm font-extrabold active:opacity-60">Ändern</Link>
                </div>
                <div v-else class="relative z-[1] -mt-1.5 flex -rotate-1 flex-col gap-2 rounded-[22px] border-[2.5px] border-dashed bg-[#0B0B12] p-[18px]"
                    :style="{ borderColor: TRI.bikeLight }">
                    <div class="flex items-center justify-between gap-2.5" :style="{ color: TRI.bikeLight }">
                        <span class="tri-k">Rad · FTP</span>
                        <span class="text-xs font-bold">fehlt noch</span>
                    </div>
                    <div class="text-[58px] font-black leading-none tracking-[-0.05em]" :style="{ color: TRI.bikeLight }">? ? ?<span class="text-lg"> W</span></div>
                    <p class="text-sm leading-snug">
                        <template v-if="ftpTest">Am {{ ftpTest.label }} kommt ein 20-Minuten-Test auf der Rolle.</template>
                        <template v-else>Ein 20-Minuten-Test auf der Rolle sagt deine FTP.</template>
                        <template v-if="bikeEasyHr">Bis dahin fährst du nach Puls: locker heißt {{ bikeEasyHr.hr_low }}–{{ bikeEasyHr.hr_high }}.</template>
                        <template v-else>Bis dahin fährst du nach Gefühl: locker heißt, du kannst dich unterhalten.</template>
                    </p>
                    <div class="mt-1 flex gap-2">
                        <Link v-if="ftpTest" :href="route('plan.home', { open: ftpTest.id })"
                            class="flex-1 rounded-full px-3 py-[11px] text-center text-[15px] font-black text-[#0B0B12] active:scale-[0.98]"
                            :style="{ background: TRI.bikeLight }">Zum Test</Link>
                        <button v-else type="button" :disabled="scheduling" @click="scheduleTest"
                            class="flex-1 rounded-full px-3 py-[11px] text-center text-[15px] font-black text-[#0B0B12] active:scale-[0.98] disabled:opacity-60"
                            :style="{ background: TRI.bikeLight }">Test einplanen</button>
                        <Link :href="route('more.bike', { feld: 'ftp' })"
                            class="flex-1 px-3 py-[11px] text-center text-[15px] font-extrabold active:opacity-60"
                            :style="{ color: TRI.bikeLight }">Selbst eintragen</Link>
                    </div>
                </div>

                <p class="mt-8 text-[13px] leading-snug text-[#A1A1AA]">
                    Jede Zahl mit Herkunft. Eine neue Schwelle zieht die geplanten Einheiten mit.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
