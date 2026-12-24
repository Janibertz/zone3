/**
 * Kaufen und Wählen in Trainingsraum und Trainingsplatz (P3). Dieselben
 * Endpunkte wie das Avatar-Studio: ein eigenes Teil wird gewählt, ein
 * bezahlbares gekauft (und gewählt).
 */
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { fmtNum } from '@/Composables/useFormat';

export function useSpaceShop() {
    const busy = ref(false);
    const error = ref('');
    const last = ref('');

    const tag = (item) => {
        if (item.active) return { text: 'aktiv', color: '#C6F432' };
        if (item.owned) return { text: 'hast du', color: '#C6F432' };
        if (item.earn) return { text: 'verdienen', color: '#FFC21A' };
        if (item.locked) return { text: `ab Stufe ${item.level}`, color: '#8A8A9A' };
        if (item.price) return { text: fmtNum(item.price, 0), color: item.affordable ? '#FF7A1A' : '#8A8A9A' };
        return { text: item.rarity, color: '#8A8A9A' };
    };

    const tap = async (item) => {
        if (busy.value || item.active) return;
        error.value = '';
        if (!item.owned && !item.affordable) {
            if (item.earn) error.value = `„${item.name}“ gibt es nur zu verdienen: ${item.earn}.`;
            else if (item.locked) error.value = `„${item.name}“ gibt es ab Stufe ${item.level}.`;
            else if (item.price) error.value = `Für „${item.name}“ fehlen noch ${fmtNum(item.missing, 0)} Punkte.`;
            return;
        }
        busy.value = true;
        try {
            await axios.post(route(item.owned ? 'avatar.wear' : 'avatar.buy'), { item: item.key }, { headers: { Accept: 'application/json' } });
            last.value = item.owned ? `Gewählt: ${item.name}` : `Gekauft: ${item.name}`;
            router.reload({ preserveScroll: true });
        } catch (e) {
            error.value = e.response?.data?.message ?? 'Das hat nicht geklappt.';
        } finally {
            busy.value = false;
        }
    };

    return { busy, error, last, tag, tap };
}
