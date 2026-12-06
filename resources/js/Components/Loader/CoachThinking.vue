<script setup>
/**
 * Wartezeit auf die KI: das Porträt des Coaches mit einem atmenden Ring und
 * „Alex überlegt…“ mit drei Punkten (Mockup „Zone3 Lade-Animation“, Einsatz 3).
 * Ohne Coach steht der Ring um das Zone3-Zeichen.
 */
import CoachAvatar from '@/Components/Coach/CoachAvatar.vue';
import ZoneIcon from '@/Components/Brand/ZoneIcon.vue';

defineProps({
    coach: { type: Object, default: null },
    /** Der Satz vor den Punkten; ohne: „{Name} überlegt“. */
    text: { type: String, default: null },
});
</script>

<template>
    <div class="flex items-center gap-3.5" role="status">
        <span class="relative h-11 w-11 shrink-0">
            <span class="z3-breathe absolute inset-0 rounded-full border-2 border-accent" aria-hidden="true" />
            <CoachAvatar v-if="coach" :coach="coach" class="h-11 w-11 text-[15px]" />
            <ZoneIcon v-else class="h-11 w-11 rounded-full" />
        </span>
        <p class="text-[15px] text-ink">
            {{ text ?? (coach ? `${coach.name} überlegt` : 'Zone3 überlegt') }}
            <span class="z3-dots" aria-hidden="true"><span>●</span><span>●</span><span>●</span></span>
        </p>
    </div>
</template>
