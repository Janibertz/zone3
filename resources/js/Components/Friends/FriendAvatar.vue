<script setup>
import { computed, ref } from 'vue';
import PlaceScene from '@/Components/Points/PlaceScene.vue';
import RoomScene from '@/Components/Points/RoomScene.vue';
import SportFigure from '@/Components/Points/SportFigure.vue';

/**
 * Avatar, Platz und Raum eines Freunds (Punkte P3, nur in der Vorschau). Die
 * Daten kommen fertig aus `AvatarShowcase::person()`: nie der Punktestand,
 * nie wofür es Punkte gab; das Poster im Raum bleibt allgemein.
 */
const props = defineProps({
    first:  { type: String, required: true },
    /** `{ run|bike|swim: { figure, place: {scene, caption, title}, room: {name, scene} } }` */
    avatar: { type: Object, required: true },
});

const SPORTS = [['run', 'Laufen'], ['bike', 'Rad'], ['swim', 'Schwimmen']];
const sport = ref('run');
const view = ref('place');
const data = computed(() => props.avatar[sport.value]);
const figureClass = computed(() => ({
    run: 'bottom-0 h-[176px] w-[126px]',
    bike: 'bottom-[6px] w-[210px]',
    swim: 'bottom-[14px] w-[230px]',
})[sport.value]);
</script>

<template>
    <section class="space-y-2" aria-label="Avatar" data-friend-avatar>
        <div class="flex items-center justify-between gap-2 px-1">
            <h2 class="text-[13px] font-semibold text-ink-3">{{ first }}s Avatar</h2>
            <div class="flex gap-1">
                <button v-for="[key, label] in SPORTS" :key="key" type="button"
                    class="rounded-full px-2.5 py-1 text-[13px] font-bold transition active:scale-95"
                    :class="sport === key ? 'bg-ink text-canvas' : 'bg-surface text-ink-2'"
                    :aria-pressed="sport === key" @click="sport = key">{{ label }}</button>
            </div>
        </div>

        <div v-if="view === 'place'" class="relative h-[260px] overflow-hidden rounded-[28px] text-white" data-friend-place>
            <PlaceScene :scene="data.place.scene" />
            <SportFigure :key="sport" :sport="sport" :figure="data.figure" :stage="false"
                class="absolute left-1/2 -translate-x-1/2" :class="figureClass" />
            <div class="absolute left-3 top-3 max-w-[70%] truncate rounded-xl bg-[#0B0B12]/80 px-2.5 py-1.5 text-[13px] font-black">{{ data.place.caption }}</div>
        </div>
        <div v-else class="overflow-hidden rounded-[28px] bg-[#1C1C26]" data-friend-room>
            <RoomScene :key="sport" :sport="sport" :scene="data.room.scene" />
        </div>

        <div class="flex gap-2">
            <button type="button" class="flex-1 rounded-2xl py-2 text-[15px] font-bold transition active:scale-[0.98]"
                :class="view === 'place' ? 'bg-ink text-canvas' : 'bg-surface text-ink'" @click="view = 'place'">{{ data.place.title }}</button>
            <button type="button" class="flex-1 rounded-2xl py-2 text-[15px] font-bold transition active:scale-[0.98]"
                :class="view === 'room' ? 'bg-ink text-canvas' : 'bg-surface text-ink'" data-friend-room-tab @click="view = 'room'">{{ data.room.name }}</button>
        </div>
    </section>
</template>
