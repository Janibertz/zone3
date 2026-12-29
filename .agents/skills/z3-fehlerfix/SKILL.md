---
name: z3-fehlerfix
description: Checkliste für einen Fehlerfix in Zone3. Nutzen, sobald Jan oder ein Athlet einen Fehler meldet, beim Beheben und beim Prüfen des Fixes.
---

# Fehlerfix

Ein Fix überspringt Konzept und Jans Go, nie Prüfer und Tester.

- [ ] **Nachgestellt:** Konto, Tag und Ansicht bekannt; über `/diagnose/*`, Test oder lokale Kopie gesehen, was Jan gesehen hat
- [ ] **Ursache belegt** mit `datei:zeile`, nicht vermutet
- [ ] **Test rot vorher, grün nachher.** Feste Gegenwart (`Carbon::setTestNow()`), wenn Daten im Spiel sind
- [ ] **Andere Ansichten:** sagt danach jede Ansicht dasselbe (Heute, Plan, Kalender, Details, Widget, Live Activity, Telegram, Coach)?
- [ ] **Derselbe Fehler woanders:** nach demselben Muster im Code gesucht (Grep), nicht nur die gemeldete Stelle
- [ ] **Bestand:** braucht es eine Migration für schon falsch gespeicherte Daten? Nur nach Regel, nie nach Anzahl
- [ ] **Keine Vorschau** nötig (reine Korrektur), außer der Fix ändert sichtbar mehr als den Fehler
- [ ] Thread: **Fehlernotiz für das Gedächtnis** (Jan, 29.12.2026): hätten Prüfer oder Tester den Fehler finden können? Wenn ja, die Rolle in `.claude/agents/` nachschärfen
- [ ] `CLAUDE.md` nachgezogen, wenn eine Regel dahinter stand
