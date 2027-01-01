import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';

/**
 * Telegram und Kalender-Abo verbinden und trennen. Eine Stelle für das Profil
 * (Verbindungen, alter Stand) und die Seiten „Telegram“ und „Kalender-Abo“
 * unter Geräte & Apps (Navigation, Teil 2, 01.01.2027).
 */

/** Verbinden öffnet den Bot mit einem Einmal-Code (Inertia::location auf t.me). */
export function useTelegramLink() {
    const telegramForm = useForm({});
    const linkTelegram = () => telegramForm.post(route('telegram.link'));
    const unlinkTelegram = () => telegramForm.delete(route('telegram.unlink'), { preserveScroll: true });

    return { telegramForm, linkTelegram, unlinkTelegram };
}

/**
 * Die URL ist geheim: wer sie hat, sieht den Plan. Neu erzeugen macht die
 * alte tot. `feed` liefert das aktuelle `calendarFeed` der Seite.
 */
export function useCalendarFeed(feed) {
    const calendarForm = useForm({});
    const calendarCopied = ref(false);
    const confirmCalendarRenew = ref(false);
    const createCalendarFeed = () => calendarForm.post(route('calendar-feed.store'), {
        preserveScroll: true,
        onSuccess: () => { confirmCalendarRenew.value = false; },
    });
    const removeCalendarFeed = () => calendarForm.delete(route('calendar-feed.destroy'), { preserveScroll: true });
    const copyCalendarUrl = async () => {
        const url = feed()?.url;
        try {
            await navigator.clipboard.writeText(url);
            calendarCopied.value = true;
            setTimeout(() => { calendarCopied.value = false; }, 2000);
        } catch {
            window.prompt('Adresse kopieren:', url);
        }
    };

    return { calendarForm, calendarCopied, confirmCalendarRenew, createCalendarFeed, removeCalendarFeed, copyCalendarUrl };
}
