<script setup>
/**
 * „Aktivitäten kommen von“: eine Quelle je Athlet. Wählbar nur, wenn
 * mindestens zwei liefern können. Eine Stelle für das Profil (alter Stand)
 * und Geräte & Apps (Navigation, Teil 2, 01.01.2027).
 */
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import FormGroup from '@/Components/UI/FormGroup.vue';
import SegmentedControl from '@/Components/UI/SegmentedControl.vue';

const props = defineProps({
    source: { type: Object, default: () => ({ current: 'strava', usable: [] }) },
});

const OPTIONS = [
    { value: 'strava', label: 'Strava' }, { value: 'garmin', label: 'Garmin' }, { value: 'coros', label: 'COROS' },
    { value: 'suunto', label: 'Suunto' }, { value: 'polar', label: 'Polar' }, { value: 'whoop', label: 'WHOOP' }, { value: 'apple', label: 'Apple' },
    { value: 'health_connect', label: 'Health Connect' },
];
const options = computed(() => OPTIONS.filter((o) => (props.source?.usable ?? []).includes(o.value)));
const choosable = computed(() => (props.source?.usable ?? []).length > 1);
const value = ref(props.source?.current ?? 'strava');
watch(() => props.source?.current, (current) => { if (current) value.value = current; });
watch(value, (source, previous) => {
    if (source === props.source?.current) return;
    router.patch(route('profile.activity-source'), { source }, {
        preserveScroll: true,
        onError: () => { value.value = previous; },
    });
});
</script>

<template>
    <FormGroup v-if="choosable" title="Aktivitäten kommen von" plain data-activity-source
        footer="Neue Läufe kommen nur aus dieser Quelle, damit nichts doppelt im Plan steht. Lädt die Uhr zu beiden hoch, wird dieselbe Einheit zusammengeführt.">
        <SegmentedControl v-model="value" :options="options" />
    </FormGroup>
</template>
