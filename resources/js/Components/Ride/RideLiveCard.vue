<script setup>
/**
 * Heute am iPhone, während am Laptop eine Fahrt läuft (Board 8 „Einstieg auf
 * Heute“ im Ride-Mockup): die Karte erscheint von selbst und führt in die
 * Live-Ansicht. Nur mit dem Ride-Schalter.
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { clock } from '@/Composables/useFormat';
import { useRideLive } from '@/ride/useRideLive';

const { live } = useRideLive({ url: route('ride.live.state'), every: 4000 });

const running = computed(() => ['riding', 'paused'].includes(live.value?.phase));
const done = computed(() => live.value?.phase === 'done');
</script>

<template>
    <section v-if="running || done" class="-rotate-[1.2deg] rounded-[26px] bg-sport-bike p-[18px] text-white" data-ride-live-card>
        <p class="flex items-center gap-2 text-[12px] font-extrabold uppercase tracking-[0.06em]">
            <span class="h-[10px] w-[10px] rounded-full bg-[#C6F432]"></span>
            {{ done ? 'Deine Fahrt ist gespeichert' : live.phase === 'paused' ? 'Deine Fahrt macht Pause' : 'Deine Fahrt läuft am Laptop' }}
        </p>
        <h2 class="mt-2 text-[28px] font-black leading-tight tracking-[-0.03em] hyphens-auto" lang="de">{{ live.title }}</h2>
        <div v-if="running" class="mt-[10px] flex gap-[18px]">
            <div>
                <p class="text-[34px] font-black leading-none tracking-[-0.03em] tabular-nums">{{ live.power }}</p>
                <p class="mt-1 text-[12px] font-bold opacity-80">Watt</p>
            </div>
            <div v-if="live.heart_rate">
                <p class="text-[34px] font-black leading-none tracking-[-0.03em] tabular-nums">{{ live.heart_rate }}</p>
                <p class="mt-1 text-[12px] font-bold opacity-80">Puls</p>
            </div>
            <div>
                <p class="text-[34px] font-black leading-none tracking-[-0.03em] tabular-nums">{{ clock(live.elapsed) }}</p>
                <p class="mt-1 text-[12px] font-bold opacity-80">gefahren</p>
            </div>
        </div>
        <Link :href="route('ride.live')" class="mt-4 flex min-h-[54px] w-full items-center justify-center rounded-[16px] bg-accent text-[17px] font-extrabold text-on-accent active:opacity-80" data-ride-live-open>
            {{ done ? 'Auswertung ansehen' : 'Live-Ansicht öffnen' }}
        </Link>
    </section>
</template>
