---
name: z3-coach-aenderung
description: Checkliste für jede Änderung am KI-Coach von Zone3 (Chat, Werkzeuge, Prompts, Texte nach einer Einheit, Check-ins). Nutzen beim Bauen und Prüfen.
---

# Coach-Änderung

- [ ] **Neues Eval-Szenario** in `tests/CoachEval/scenarios/` (kein Fix am Coach ohne Szenario)
- [ ] Thread: **Evals danach von Hand** (nur mit Jans Okay oder seiner stehenden Regel) starten (Actions → Coach-Evals, `repeat` 1); ein Push löst sie nicht aus, sie kosten echtes Geld
- [ ] Der Code entscheidet, das Modell schreibt nur: Regeln in PHP, nicht im Prompt
- [ ] Werkzeug ändert nur über `PlanChange` / `SessionWriter`, mit Rückgängig (`coach_changes`) und Bestätigung aus der Datenbank
- [ ] Eigene Ideen des Coaches sind Vorschläge (`propose`), Wünsche des Athleten werden direkt umgesetzt
- [ ] Fremdtext (Bild, weitergeleitete Sprache) erreicht keine schreibenden Werkzeuge
- [ ] Keine Strava-only-Daten im Coach-Kontext (`withoutStravaOnly()`)
- [ ] Jeder `chat()` mit `forUser()`, kein Modell hinter `GET`
- [ ] Ton und feste Sätze nur über `CoachVoice`, Plan bei allen Coaches gleich
- [ ] `ZoneFacts` nachgezogen, wenn der Athlet etwas in der App anders findet
- [ ] Notausgang v1 bleibt lauffähig oder ist bewusst entfernt
- [ ] Tests fälschen OpenAI explizit (`Http::fake`), `preventStrayRequests` bleibt
