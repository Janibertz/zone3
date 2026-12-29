---
name: z3-plan-regel
description: Checkliste für eine neue oder geänderte Regel im Trainingsplan von Zone3 (Gerüst, Validator, Periodisierung, Umfang, Bausteine). Nutzen beim Planen, Bauen und Prüfen.
---

# Plan-Regel

- [ ] **Eine Wahrheit:** die Regel steht im Gerüst (`WeeklyPatternService`) oder Validator, nicht nur im Prompt; Prompt und Code widersprechen sich nicht
- [ ] Gerüst und Validator kennen dieselbe Regel (sonst ersetzt `restoreMissingSlots()` das, was das Modell richtig gemacht hat)
- [ ] **Feste Gegenwart** in jedem Test (`Carbon::setTestNow()` in `setUp`, zurück in `tearDown`); Rennen am selben Datum wie das Fenster
- [ ] Ohne Modellaufruf nachweisbar: Gerüst bauen, Antwort durch den echten Validator, Korrekturen lesen
- [ ] Datumsvergleiche mit `whereDate` / `DATE()`, nie `whereIn` mit Datumstexten
- [ ] Bestehende Pläne: ändert die Regel, was `PlanDeltaService` als veraltet sieht? Wie viele Modellaufrufe kostet das beim nächsten Lauf?
- [ ] Wiedereinstieg, Pause, Renn-Erholung, Kennenlernlauf, Doppel-Schwelle, Rad, Kraft, Triathlon: greift die Regel dort richtig oder bewusst nicht?
- [ ] Laufpläne ändern sich nicht, wenn die Regel nur für Triathlon gilt (und umgekehrt)
- [ ] Texte, die die Regel versprechen, nachgezogen: `useOnboardingFeedback.js`, FAQ, `ZoneFacts`, `CLAUDE.md`
- [ ] Sichtbare Folgen für den Athleten hinter der Vorschau, wenn es ein Umbau ist
