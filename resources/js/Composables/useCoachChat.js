import { ref } from 'vue';
import { useOffline } from '@/Composables/useOffline';

// Module-level singleton — shared across all components
const isOpen = ref(false);

/**
 * Eine Frage, mit der der Chat aufgeht.
 *
 * `open()` öffnete bisher nur das Panel. Für „Erklär mir das" aus der
 * Zielprüfung reicht das nicht: der Athlet käme in einen leeren Chat und
 * müsste die Frage selbst noch einmal formulieren, die die Karte ihm gerade
 * gestellt hat. Wer hier etwas übergibt, schickt es direkt ab.
 */
const pendingMessage = ref(null);

export function useCoachChat() {
    return {
        isOpen,
        pendingMessage,
        open: (message = null) => {
            // Ohne Netz kein Coach (28.12.2026): ein Hinweis statt eines Chats, der nicht antwortet.
            const off = useOffline();
            if (off.offline.value) {
                off.say('Der Coach braucht Internet', 'Sobald du wieder Netz hast, ist er da.');
                return;
            }
            // Nur Text ist eine Frage. `@click="open"` reicht sonst das
            // Klick-Ereignis durch, und der Chat versucht es zu senden.
            if (typeof message === 'string' && message.trim()) pendingMessage.value = message;
            isOpen.value = true;
        },
        close:  () => { isOpen.value = false; },
        toggle: () => { isOpen.value = !isOpen.value; },
        /** Vom Chat aufgerufen, sobald er die Frage übernommen hat. */
        takePending: () => {
            const m = pendingMessage.value;
            pendingMessage.value = null;
            return m;
        },
    };
}
