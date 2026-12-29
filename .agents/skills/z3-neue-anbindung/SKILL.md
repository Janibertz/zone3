---
name: z3-neue-anbindung
description: Checkliste für eine neue Anbindung an Zone3 (Uhr, Gesundheitsdienst, Rad-App, Messenger). Nutzen beim Planen, Bauen und Prüfen jeder Änderung, die einen neuen Anbieter verbindet.
---

# Neue Anbindung

Jan (13.11. und 20.11.2026): jede neue Anbindung steht überall, wo ein Athlet nach Anbindungen sucht, und im Admin. Haken für Haken, jeder mit Ort im Code. Der Prüfer fragt diese Liste ab.

## Verbindung

- [ ] Client mit eigenem Schalter: ohne Schlüssel in der Umgebung keine Verbindung und kein Knopf
- [ ] OAuth-Rückweg ohne Anmeldung über den `state` im Cache (Homescreen-App landet in Safari); Pfad in der apple-app-site-association und im Android-Manifest
- [ ] Einwilligung für die KI vor dem Verbinden (`ai_consent_at`), wenn Daten an OpenAI gehen
- [ ] Refresh unter `Cache::lock` je Athlet, wenn der Anbieter rotiert
- [ ] Webhook prüft Signatur oder fragt beim Anbieter nach; jeder Aufruf in einer Protokolltabelle
- [ ] Netzfehler sind eine Warnung, erst wiederholt ein Fehler (Sofort-Push)

## Daten

- [ ] Aktivitäten über `ActivityImportService::store()` (Zwillingsabgleich, Sperre, Zuordnung) mit eigener `Activity::SOURCE_*` und Kennung
- [ ] Erholungswerte: Eintrag in `HealthSources` (`ORDER`, `LABELS`, `delivers()`), Schreiben über `GarminDailyMetric::rowFor()`
- [ ] Trennen: Disconnector in `ConnectedServices::DISCONNECTORS` (sonst bleibt der Anbieter beim Löschen des Kontos verbunden)
- [ ] Was beim Trennen gelöscht wird, wie im Vertrag des Anbieters

## Oberfläche (Jan: überall)

- [ ] Geräte & Apps (`DeviceTiles.vue`), Profil → Verbindungen, Onboarding-Schritt „Verbindungen“
- [ ] Logo in `PartnerLogo.vue` (`BRANDS`), hell und dunkel; Ausnahmen laut Vertrag
- [ ] Startseite „Funktioniert mit“, nur wenn der Vertrag öffentliche Nennung erlaubt
- [ ] „Daten von …“ an der Aktivität, wenn der Anbieter die Herkunft verlangt

## Admin (Jan, 20.11.2026)

- [ ] `AdminInsights::providers()`, `connections()`, `deviceNames()`, Relation in `athleteRows()`
- [ ] Gruppe in `AdminPushService::GROUPS`
- [ ] Webhook-Protokoll in `SystemHealth::providerWebhooks()`

## Texte

- [ ] `/privacy` (Dienst, Daten, Speicherdauer), FAQ, `ZoneFacts`
- [ ] `CLAUDE.md`-Abschnitt mit „Ungeprüft gegen einen echten Aufruf“, solange es so ist
- [ ] Blog-Beitrag und Instagram als Entwurf, veröffentlicht erst nach Jans Okay

## Tests

- [ ] Feature-Test mit gefälschten Antworten (`Http::fake`), nie das echte Netz
- [ ] Webhook mit falscher Signatur wird abgewiesen
