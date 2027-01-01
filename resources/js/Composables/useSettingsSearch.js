/**
 * Die Suche auf „Ich“ (Konzept 3, Mockup „Suche“): jede Einstellung, die man
 * suchen könnte, mit Ort und Wörtern, unter denen man sie sucht. Ein Treffer
 * führt mit `?feld=` genau an die Stelle, die dort kurz aufleuchtet
 * (`useFieldFocus()` in `useTrainingSetup.js`). Den Stand rechts liefert der
 * Server (`TrainingSetup::searchValues()`).
 *
 * Wer eine Einstellung verschiebt oder neu baut, trägt sie hier ein.
 */

const RUN = '#0A84FF';
const STRENGTH = '#8E8E93';
const BIKE = '#BF5AF2';
const SWIM = '#64D2FF';
const WEEK = '#34C759';
const APP = '#8E8E93';

const at = (name, feld, params = {}) => () => route(name, feld ? { ...params, feld } : params);
const profile = (section) => () => route('profile.edit', { section, from: 'einstellungen' });

export const SETTINGS = [
    { key: 'week',      name: 'Trainingszeit pro Woche', group: 'Deine Woche', color: WEEK, href: at('more.week', 'woche'), value: 'week',
      words: 'woche zeit tage minuten stunden verfügbarkeit verfuegbarkeit wochenraster training tage frei ruhetag' },
    { key: 'fixed',     name: 'Laufclub und feste Termine', group: 'Deine Woche', color: WEEK, href: at('more.week', 'woche'), value: 'fixed',
      words: 'laufclub verein termin fester gruppe lauftreff trainer' },
    { key: 'long',      name: 'Tag für den langen Lauf', group: 'Deine Woche', color: WEEK, href: at('more.week', 'woche'), value: 'long',
      words: 'langer lauf long run sonntag samstag' },
    { key: 'once',      name: 'Nur eine Woche anders', group: 'Deine Woche', color: WEEK, href: at('more.week', 'einmal'),
      words: 'urlaub feiertag weihnachten ausnahme einmal spätere woche reise' },

    { key: 'run',       name: 'Laufen', group: 'Sportart', color: RUN, href: at('more.run'), value: 'threshold',
      words: 'laufen lauf tempo pace' },
    { key: 'threshold', name: 'Schwelle und Tempozonen', group: 'Laufen', color: RUN, href: at('more.run', 'schwelle'), value: 'threshold',
      words: 'schwelle schwellentempo tempo pace zonen zone vdot laktat' },
    { key: 'pulse',     name: 'Puls', group: 'Laufen', color: RUN, href: at('more.run', 'puls'), value: 'pulse',
      words: 'puls herzfrequenz hf max maximalpuls schwellenpuls' },
    { key: 'model',     name: 'Trainingsmodell', group: 'Laufen', color: RUN, href: at('more.run', 'modell'), value: 'model',
      words: 'trainingsmodell 80/20 norwegisch doppel schwelle double threshold modell hügel hang berg laktatmessgerät' },

    { key: 'strength',  name: 'Kraft', group: 'Sportart', color: STRENGTH, href: at('more.strength'), value: 'strength',
      words: 'kraft krafttraining rumpf mobilität stabi' },
    { key: 'strength_days', name: 'Kraft pro Woche', group: 'Kraft', color: STRENGTH, href: at('more.strength', 'kraft-tage'), value: 'strength',
      words: 'kraft wie oft tage pro woche' },
    { key: 'strength_level', name: 'Kraft-Erfahrung', group: 'Kraft', color: STRENGTH, href: at('more.strength', 'kraft-stufe'), value: 'strength_level',
      words: 'kraft erfahrung stufe anfänger fortgeschritten' },
    { key: 'strength_gear', name: 'Kraft-Ausrüstung', group: 'Kraft', color: STRENGTH, href: at('more.strength', 'kraft-ausruestung'), value: 'strength_gear',
      words: 'kraft ausrüstung ausruestung hanteln kettlebell band fitnessstudio gym equipment' },

    { key: 'bike',      name: 'Rad', group: 'Sportart', color: BIKE, href: at('more.bike'), value: 'bike',
      words: 'rad fahrrad radfahren bike zwift rolle indoor' },
    { key: 'ftp',       name: 'FTP', group: 'Rad', color: BIKE, href: at('more.bike', 'ftp'), value: 'ftp',
      words: 'ftp watt leistung rad' },
    { key: 'bike_season', name: 'Rad-Saison', group: 'Rad', color: BIKE, href: at('more.bike', 'rad-saison'), value: 'bike_season',
      words: 'rad saison winter ganzes jahr' },
    { key: 'bike_days', name: 'Lieblingstage Rad', group: 'Rad', color: BIKE, href: at('more.bike', 'rad-tage'), value: 'bike_days',
      words: 'rad tage lieblingstage wochentag' },
    { key: 'bike_purpose', name: 'Wofür Rad', group: 'Rad', color: BIKE, href: at('more.bike', 'rad-zweck'),
      words: 'rad intervalle locker zweck wofür' },
    { key: 'indoor',    name: 'Zwift und ROUVY', group: 'Geräte & Apps', color: APP, href: () => route('more.devices'), value: 'indoor',
      words: 'zwift rouvy intervals mywhoosh rolle indoor rad' },

    { key: 'swim',      name: 'Schwimmtempo', group: 'Schwimmen', color: SWIM, href: at('more.swim', 'schwimmtempo'), value: 'swim',
      words: 'schwimmen schwimmtempo css becken 100 m kraul' },

    { key: 'race',      name: 'Rennen und Zielzeit', group: 'Plan', color: '#FF3B30', href: () => route('events.index'),
      words: 'rennen ziel zielzeit wettkampf halbmarathon marathon 10 km 5 km event' },
    { key: 'devices',   name: 'Uhr verbinden', group: 'Geräte & Apps', color: APP, href: () => route('more.devices'),
      words: 'uhr garmin coros polar suunto whoop apple watch health strava verbinden geräte' },
    { key: 'coach',     name: 'Coach', group: 'Einstellungen', color: APP, href: () => route('profile.edit', { section: 'coach' }), value: 'coach',
      nav: { group: 'Dein Training' },
      words: 'coach trainer alex sara max lasse persönlichkeit' },
    { key: 'memory',    name: 'Was der Coach sich merkt', group: 'Training', color: APP, href: () => route('more.memory'),
      nav: { group: 'Dein Training' },
      words: 'gedächtnis merken notizen coach erinnerung' },
    { key: 'notifications', name: 'Mitteilungen', group: 'Einstellungen', color: APP, href: profile('notifications'),
      words: 'mitteilungen push benachrichtigung erinnerung uhrzeit tagesform' },
    { key: 'telegram',  name: 'Telegram', group: 'Einstellungen', color: APP, href: profile('connections'), value: 'telegram',
      nav: { group: 'Geräte & Apps', href: () => route('more.device', { provider: 'telegram' }) },
      words: 'telegram messenger chat bot' },
    { key: 'calendar',  name: 'Kalender-Abo', group: 'Einstellungen', color: APP, href: profile('connections'), value: 'calendar',
      nav: { group: 'Geräte & Apps', href: () => route('more.device', { provider: 'kalender' }) },
      words: 'kalender abo ical google outlook' },
    { key: 'personal',  name: 'Name, Alter, E-Mail', group: 'Einstellungen', color: APP, href: profile('personal'),
      words: 'name alter geburtstag email e-mail profilbild foto gewicht persönlich' },
    { key: 'security',  name: 'Passwort', group: 'Einstellungen', color: APP, href: profile('security'),
      words: 'passwort sicherheit anmelden' },
    { key: 'account',   name: 'Konto löschen', group: 'Einstellungen', color: APP, href: profile('account'),
      words: 'konto löschen account daten export' },
    { key: 'theme',     name: 'Darstellung', group: 'Einstellungen', color: APP, href: () => route('more.settings'),
      words: 'dunkel hell darkmode dark mode darstellung farbe' },
];

/** Was unter „Auch gesucht“ steht, solange nichts eingegeben ist. */
export const POPULAR = ['FTP', 'Laufclub', 'Puls', 'Schwimmtempo', 'Kraft-Ausrüstung'];

export function normalize(text) {
    return String(text ?? '')
        .toLowerCase()
        .replace(/ä/g, 'a').replace(/ö/g, 'o').replace(/ü/g, 'u').replace(/ß/g, 'ss')
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .trim();
}

/**
 * Treffer in der Reihenfolge: Name beginnt mit der Eingabe, Name enthält sie,
 * sonst eines der Suchwörter. Jedes Wort der Eingabe muss passen.
 */
export function searchSettings(query, values = {}, { nav = false } = {}) {
    const words = normalize(query).split(/\s+/).filter(Boolean);
    if (!words.length) return [];

    return SETTINGS
        // Navigation, Teil 2 (nur in der Vorschau): Telegram und Kalender-Abo
        // stehen unter Geräte & Apps, Coach und Gedächtnis unter „Dein Training“.
        .map((s) => (nav && s.nav ? { ...s, ...s.nav } : s))
        .map((s) => {
            const name = normalize(s.name);
            const hay = `${name} ${normalize(s.group)} ${normalize(s.words)}`;
            if (!words.every((w) => hay.includes(w))) return null;
            const rank = name.startsWith(words[0]) ? 0 : name.includes(words[0]) ? 1 : 2;
            const { nav: _nav, ...rest } = s;
            return { ...rest, rank, href: rest.href(), current: s.value ? values[s.value] ?? null : null };
        })
        .filter(Boolean)
        .sort((a, b) => a.rank - b.rank)
        .slice(0, 8);
}
