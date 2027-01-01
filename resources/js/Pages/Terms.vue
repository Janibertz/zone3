<script setup>
import LegalNav from '@/Components/Legal/LegalNav.vue';
import { isIosApp } from '@/Composables/useNativeApp';
import { Head, Link } from '@inertiajs/vue3';
import { LEGAL } from '@/legal';

/**
 * Nutzungsbedingungen (/nutzungsbedingungen), öffentlich.
 *
 * Angefragt von Partnern (ROUVY verlangt eine Terms-of-Service-URL für die
 * OAuth-App). Was hier steht, ist eine Zusage an die Athleten — wer an
 * Preis, Haftung oder Kontoregeln etwas ändert, zieht die Seite und STAND nach.
 */
const STAND = '29. Dezember 2026';
const MAIL = LEGAL.email;

// App Store (Guideline 2.2): in der iOS-App ist von keiner Beta die Rede.
const inApp = isIosApp();
</script>

<template>
    <Head title="Nutzungsbedingungen – Zone3" />

    <div class="dark min-h-screen overflow-x-hidden bg-canvas text-ink">

        <LegalNav />

        <main class="mx-auto max-w-3xl space-y-10 px-5 py-10 text-[15px] leading-relaxed text-ink-2">

            <header>
                <h1 lang="de" class="hyphens-auto break-words text-[34px] font-bold leading-[41px] tracking-tight text-ink max-[359px]:text-[28px] max-[359px]:leading-[34px]">Nutzungs&shy;bedingungen</h1>
                <p class="mt-2 text-[13px] text-ink-3">Stand: {{ STAND }}</p>
                <p class="mt-4">
                    Diese Bedingungen regeln, wie du Zone3 nutzen kannst — auf zone3.run, als Web-App und in
                    den Apps für iPhone und Android. Wie wir mit deinen Daten umgehen, steht in der
                    <Link :href="route('privacy')" class="text-accent">Datenschutzerklärung</Link>.
                </p>
            </header>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">1. Anbieter</h2>
                <p class="select-text">
                    Zone3 wird privat betrieben von {{ LEGAL.name }},
                    {{ LEGAL.address.filter(l => l !== 'Deutschland').join(', ') }}.
                    E-Mail: <a :href="`mailto:${MAIL}`" class="text-accent">{{ MAIL }}</a>.
                    Weitere Angaben im <Link :href="route('impressum')" class="text-accent">Impressum</Link>.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">2. Was Zone3 ist</h2>
                <p>
                    Zone3 ist ein Trainingscoach für Läuferinnen und Läufer. Zone3 erstellt Trainingspläne,
                    wertet deine Einheiten aus und gibt dir Rückmeldungen. Ein Teil davon wird mit
                    künstlicher Intelligenz erzeugt (siehe Abschnitt 4).
                </p>
                <p class="mt-3">
                    Zone3 ist {{ inApp ? 'derzeit kostenlos.' : 'derzeit eine kostenlose Beta.' }}
                    Es kann sein, dass Funktionen sich ändern, wegfallen oder zeitweise nicht erreichbar sind.
                    Sollte Zone3 später kostenpflichtig werden, erfährst du das vorher, und ein Abo kommt nur
                    zustande, wenn du es ausdrücklich abschließt. Dafür gelten dann eigene Bedingungen.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">3. Gesundheit und Eigenverantwortung</h2>
                <p>
                    Zone3 ist <strong class="text-ink">kein Medizinprodukt</strong> und ersetzt keine ärztliche
                    Beratung, Diagnose oder Behandlung. Pläne, Paces, Hinweise zu Erholung und Aussagen des
                    Coaches sind allgemeine Trainingsempfehlungen auf Grundlage deiner Angaben und Daten.
                </p>
                <p class="mt-3">
                    Du trainierst auf eigene Verantwortung. Lass dich vor intensivem Training ärztlich
                    untersuchen, wenn du gesundheitliche Beschwerden, Vorerkrankungen oder Zweifel hast.
                    Brich eine Einheit ab, wenn du Schmerzen, Schwindel oder Atemnot spürst, und richte dich
                    nach deinem Körper statt nach dem Plan. Achte im Straßenverkehr auf deine Sicherheit.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">4. Inhalte von der KI</h2>
                <p>
                    Trainingspläne, Auswertungen und Antworten des Coaches entstehen teilweise mit einem
                    KI-Modell. Solche Inhalte können unvollständig oder falsch sein. Prüfe sie mit gesundem
                    Menschenverstand, bevor du danach trainierst. Ob und wie deine Daten dafür verarbeitet
                    werden, entscheidest du mit deiner Einwilligung; Einzelheiten stehen in der
                    Datenschutzerklärung.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">5. Dein Konto</h2>
                <ul class="list-disc space-y-2 pl-5">
                    <li>Zone3 richtet sich an Personen ab 18 Jahren.</li>
                    <li>Gib bei der Anmeldung zutreffende Angaben an und halte deinen Zugang geheim.</li>
                    <li>Ein Konto gehört einer Person. Gib es nicht an andere weiter.</li>
                    <li>
                        Die Teilnahme kann über eine Warteliste oder Einladung laufen. Einen Anspruch auf ein Konto
                        gibt es nicht.
                    </li>
                    <li>
                        Punkte gibt es in Zone3 nur für Plantreue. Punkte, Stufen und die Teile, die du dafür
                        bekommst (Avatar, Trainingsraum, Trainingsplatz), sind reine Optik: Sie lassen sich nicht
                        mit Geld kaufen, nicht verkaufen, nicht auszahlen und nicht auf ein anderes Konto übertragen,
                        und sie haben keinen Geldwert. Wir können Regeln, Preise und Teile anpassen. Mit dem Konto
                        enden auch Punkte und Teile.
                    </li>
                    <li>
                        Du kannst dein Konto jederzeit unter <strong class="text-ink">Ich → Einstellungen → Konto</strong>
                        löschen. Damit endet die Nutzung.
                    </li>
                </ul>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">6. Verbindungen zu anderen Diensten</h2>
                <p>
                    Du kannst Zone3 mit anderen Diensten verbinden, etwa Uhren, Trainings-Apps oder Messengern.
                    Für diese Dienste gelten zusätzlich deren eigene Bedingungen. Zone3 ruft dort nur ab und
                    überträgt nur, was du bei der Verbindung freigibst. Du kannst jede Verbindung in Zone3
                    trennen oder die Freigabe beim jeweiligen Dienst widerrufen. Für die Verfügbarkeit und die
                    Daten dieser Dienste ist Zone3 nicht verantwortlich.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">7. Was du teilst</h2>
                <p>
                    Teilst du ein eigenes Workout mit anderen, darf Zone3 es den anderen Athleten anzeigen,
                    damit sie es in ihren Plan übernehmen können. Die Rechte daran bleiben bei dir. Du kannst
                    das Teilen jederzeit beenden.
                </p>
                <p class="mt-3">
                    Bist du mit Freunden verbunden, zeigt Zone3 ihnen, was du in den Einstellungen für Freunde
                    freigibst: erledigte Einheiten, auf Wunsch deinen Plan, deinen Satz für Freunde, Kommentare,
                    Anfeuerungen und gemeinsame Läufe. Bei einem offenen Lauf sieht jeder mit dem Link Titel,
                    Zeit, Treffpunkt und deinen Vornamen. In einer Crew sehen die Mitglieder den Namen der Crew,
                    deinen Vornamen, wie viele deiner Planeinheiten der Woche erledigt sind und was du in den Chat der Crew schreibst. Teilst du eine Einheit oder ein
                    Workout, sehen die Empfänger Titel, Ablauf und deinen Satz dazu, über einen Link jeder mit dem Link deinen Vornamen
                    und den Ablauf, deine Tempi nur mit deiner Freigabe. Du kannst jede
                    Freigabe ändern, eine Freundschaft beenden, eine Crew verlassen und Personen blockieren.
                </p>
                <p class="mt-3">
                    Teile und schreibe nur, was du teilen darfst. Beleidigende, belästigende, diskriminierende
                    oder rechtswidrige Inhalte dulden wir nicht. Das gilt auch für den Namen einer Crew und für Nachrichten im Chat einer Crew.
                    Kommentare, Workouts, offene Läufe, Crews und Nachrichten im Crew-Chat (auch geteilte Einheiten darin) lassen sich in Zone3 melden. Gemeldete Inhalte prüfen wir zügig, entfernen sie, wenn sie gegen
                    diese Regeln verstoßen, und können Konten sperren, die das wiederholt tun.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">8. Faire Nutzung</h2>
                <p>Bitte nutze Zone3 nicht, um</p>
                <ul class="mt-2 list-disc space-y-2 pl-5">
                    <li>Zone3 oder andere Athleten anzugreifen, zu stören oder auszuspähen,</li>
                    <li>automatisiert Daten abzurufen oder die KI-Funktionen über das übliche Maß hinaus zu belasten,</li>
                    <li>Sicherheitsmaßnahmen oder Nutzungsgrenzen zu umgehen.</li>
                </ul>
                <p class="mt-3">
                    Bei einem Verstoß können wir dein Konto sperren oder löschen. Wir sagen dir vorher Bescheid,
                    außer es ist wegen der Schwere des Verstoßes nicht zumutbar.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">9. Haftung</h2>
                <p>
                    Zone3 ist unentgeltlich. Wir haften unbeschränkt für Vorsatz und grobe Fahrlässigkeit sowie
                    für Schäden an Leben, Körper oder Gesundheit, die auf einer vorsätzlichen oder fahrlässigen
                    Pflichtverletzung von uns beruhen. Im Übrigen ist die Haftung ausgeschlossen, soweit das
                    Gesetz es zulässt. Zwingende gesetzliche Haftung, etwa nach dem Produkthaftungsgesetz,
                    bleibt unberührt.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">10. Ende der Nutzung</h2>
                <p>
                    Du kannst jederzeit aufhören und dein Konto löschen. Wir können Zone3 oder dein Konto mit
                    einer Frist von 30 Tagen beenden; aus wichtigem Grund (Abschnitt 8) auch sofort. Endet
                    Zone3 als Ganzes, sagen wir rechtzeitig Bescheid, damit du deine Daten vorher sichern kannst.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">11. Änderungen</h2>
                <p>
                    Ändern sich diese Bedingungen, informieren wir dich vorher in der App oder per E-Mail.
                    Es gilt die jeweils hier veröffentlichte Fassung. Bist du mit einer Änderung nicht
                    einverstanden, kannst du dein Konto löschen.
                </p>
            </section>

            <section>
                <h2 class="mb-3 text-[22px] font-bold text-ink">12. Recht</h2>
                <p>
                    Es gilt deutsches Recht. Bist du Verbraucher mit gewöhnlichem Aufenthalt in einem anderen
                    Land, bleiben die zwingenden Verbraucherschutzvorschriften dieses Landes unberührt.
                </p>
            </section>

            <section class="rounded-card bg-surface p-5">
                <h2 class="mb-2 text-[22px] font-bold text-ink">Fragen?</h2>
                <p>Schreib uns, wir antworten in der Regel innerhalb von 24 bis 48 Stunden.</p>
                <a :href="`mailto:${MAIL}`"
                    class="mt-4 inline-flex h-11 items-center rounded-full bg-accent px-5 text-sm font-semibold text-on-accent transition hover:opacity-90 active:scale-[0.98]">
                    {{ MAIL }}
                </a>
            </section>
        </main>

        <footer class="border-t border-line px-5 pb-[calc(2rem+env(safe-area-inset-bottom))] pt-8">
            <div class="mx-auto flex max-w-3xl items-center justify-between text-[13px] text-ink-3">
                <div class="flex gap-4">
                    <Link :href="route('privacy')" class="transition hover:text-ink-2 active:opacity-60">Datenschutz</Link>
                    <Link :href="route('impressum')" class="transition hover:text-ink-2 active:opacity-60">Impressum</Link>
                </div>
                <Link v-if="$page.props.auth?.user" :href="route('dashboard')" class="transition hover:text-ink-2 active:opacity-60">Zurück zur App</Link>
                <Link v-else href="/" class="transition hover:text-ink-2 active:opacity-60">Zur Startseite</Link>
            </div>
        </footer>
    </div>
</template>
