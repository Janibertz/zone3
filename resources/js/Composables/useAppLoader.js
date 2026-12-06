import { ref } from 'vue';

/**
 * Der große Lade-Bildschirm (`Components/Loader/AppLoader.vue`, im Layout).
 *
 * Wer den ganzen Bildschirm warten lässt, ruft `showAppLoader()` und danach
 * `hideAppLoader()`. Heute: Neuladen nach der Rückkehr in die App
 * (`useFreshOnReturn`), damit niemand die Ansicht von gestern sieht.
 *
 * Er bleibt mindestens MIN_MS stehen: ein Bild, das nach 80 ms wieder weg
 * ist, wirkt wie ein Flackern, nicht wie Laden.
 */
export const MIN_MS = 600;

const visible = ref(false);
const text = ref(null);
let shownAt = 0;
let hideTimer = null;

export function showAppLoader(message = null) {
    clearTimeout(hideTimer);
    text.value = message;
    if (!visible.value) shownAt = Date.now();
    visible.value = true;
}

export function hideAppLoader() {
    const rest = Math.max(0, MIN_MS - (Date.now() - shownAt));
    clearTimeout(hideTimer);
    hideTimer = setTimeout(() => { visible.value = false; }, rest);
}

export function useAppLoader() {
    return { visible, text };
}
