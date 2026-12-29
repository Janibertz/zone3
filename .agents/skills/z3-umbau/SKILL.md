---
name: z3-umbau
description: Checkliste für eine neue Seite oder einen sichtbaren Umbau in Zone3. Nutzen beim Planen, Bauen, Prüfen und Testen jeder Änderung, die der Athlet sieht.
---

# Neue Seite oder Umbau

## Vor dem Bau

- [ ] Thread: Mockup von Jan abgenommen (mutig, am Telefon zuerst, echte Texte); umgesetzt wird 1:1
- [ ] Thread: Fragen nummeriert mit Empfehlung gestellt, Antworten im Gedächtnis

## Ausrollen (Jan, 23.12.2026)

- [ ] Hinter `seesPreview()` / `usePreview()`, alter Stand im `v-else`-Zweig unverändert; mutiges Design, das zum großen Update gehört, über `seesBold()` / `useBold()` (seit 29.12.2026)
- [ ] Unterscheidung Telefon/Desktop über `bold` / `desk` / `useBelowLg`, wo der Mockup nur eins zeigt
- [ ] Eigener Browser-Test mit eingeschalteter Vorschau (`tests/e2e/preview.spec.js`-Muster, fürs mutige Design `auth.bold` umdrehen), alte Tests laufen ohne

## Bauen

- [ ] Farben nur über Tokens (`--z-*`, `sport.*`, `sessionType()`), nie Hex in der Seite
- [ ] Zahlen über `useFormat.js`, Tempo nie selbst formatiert
- [ ] Daten aus der einen Stelle (`TodayView`, `TrainingWeek`, `TrainingToday` …), nicht im Browser neu entschieden
- [ ] Texte laufen nie aus der Box (320 px), Zahl und Einheit `whitespace-nowrap`
- [ ] Safe Area oben und unten, schwebende Leiste nicht überdeckt
- [ ] Neue Seite zum Ansehen: in `PAGE_PATHS` (`public/sw.js`) und `READ_PAGES` (`useFreshOnReturn.js`)
- [ ] Neue Kernseite: Test in `tests/e2e/smoke.spec.js`
- [ ] Seite außerhalb von `AuthenticatedLayout`: Weg zurück
- [ ] Kein Modellaufruf hinter `GET`

## Prüfen (Tester)

- [ ] 320, 390 px und Desktop, hell und dunkel, mit und ohne Vorschau
- [ ] Alle Zustände: offen, erledigt, verpasst, Ruhetag, Pause, leer, langer Titel

## Texte

- [ ] `CLAUDE.md`-Abschnitt
- [ ] `/privacy`, wenn neue Daten verarbeitet werden; ob schon hinter der Vorschau, fragt der Planer Jan
- [ ] FAQ, `ZoneFacts`, Startseite erst, wenn für alle offen
