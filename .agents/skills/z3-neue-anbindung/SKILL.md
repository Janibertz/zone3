---
name: z3-neue-anbindung
description: Checkliste für eine neue Anbindung an Zone3 (Uhr, Gesundheitsdienst, Rad-App, Messenger). Nutzen beim Planen, Bauen und Prüfen jeder Änderung, die einen neuen Anbieter verbindet.
---

# Neue Anbindung

Jan (13.11. und 20.11.2026): jede neue Anbindung steht überall, wo ein Athlet nach Anbindungen sucht, und im Admin. Haken für Haken, jeder mit Ort im Code. Der Prüfer fragt diese Liste ab.

## Verbindung

- [ ] Client mit eigenem Schalter: ohne Schlüssel in der Umgebung keine Verbindung und kein Knopf
- [ ] OAuth-Rückweg ohne Anmeldung über den `state` im Cache (Homescreen-App landet in Safari); Pfad in der AASA-Route und im Android-Manifest (die iOS-Entitlements tragen nur die Domain)
- [ ] Einwilligung für die KI vor dem Verbinden (`ai_consent_at`), wenn Daten an OpenAI gehen
- [ ] Refresh unter `Cache::lock` je Athlet, wenn der Anbieter rotiert
- [ ] Webhook prüft Signatur oder fragt beim Anbieter nach (aus dem Body zählt nur die ID); jeder Aufruf in einer Protokolltabelle
- [ ] Netzfehler sind eine Warnung, erst wiederholt ein Fehler (Sofort-Push)

## Daten

- [ ] Aktivitäten über `ActivityImportService::store()` (Zwillingsabgleich, Sperre, Zuordnung) mit eigener `Activity::SOURCE_*` und Kennung; Grabsteine über `IgnoredActivity`
- [ ] Als Aktivitätsquelle wählbar über `usableActivitySources()` / `activitySource()`; gelesen nur, wenn sie die gewählte ist
- [ ] Erholungswerte: Eintrag in `HealthSources` (`ORDER`, `LABELS`, `delivers()`), Schreiben über `GarminDailyMetric::rowFor()`
- [ ] Trennen: Disconnector in `ConnectedServices::DISCONNECTORS` (sonst bleibt der Anbieter beim Löschen des Kontos verbunden)
- [ ] Was beim Trennen gelöscht wird, wie im Vertrag des Anbieters

## Oberfläche (Jan: überall)

- [ ] Geräte & Apps (`DeviceTiles.vue`), Profil → Verbindungen, Onboarding-Schritt „Verbindungen“
- [ ] Eigene Geräteseite (Navigation, Teil 2): Eintrag in `MoreController::DEVICES` und `DEVICE_NAMES` (`useBackTarget.js`), dieselbe Bedingung in `deviceStatus()`, Verbindungskomponente in `More/Device.vue`
- [ ] Logo in `PartnerLogo.vue` (`BRANDS`), hell und dunkel; Ausnahmen laut Vertrag
- [ ] Startseite „Funktioniert mit“, nur wenn der Vertrag öffentliche Nennung erlaubt
- [ ] „Daten von …“ an der Aktivität, wenn der Anbieter die Herkunft verlangt

## Admin (Jan, 20.11.2026)

- [ ] `AdminInsights::providers()`, `connections()`, `deviceNames()`, Relation in `athleteRows()` und `AdminUserController`
- [ ] Gruppe in `AdminPushService::GROUPS` und `audience()`
- [ ] Webhook-Protokoll in `SystemHealth::providerWebhooks()`, Ergebnisse in `PROVIDER_OUTCOMES`, Name in `HOOK_NAMES`

## Texte

- [ ] `/privacy` (Dienst, Daten, Speicherdauer)
- [ ] FAQ, `ZoneFacts`, Startseite nur, wenn der Vertrag die Nennung erlaubt (WHOOP nicht, Suunto erst mit `SUUNTO_PUBLIC`) und die Anbindung für alle offen ist
- [ ] `CLAUDE.md`-Abschnitt mit „Ungeprüft gegen einen echten Aufruf“, solange es so ist
- [ ] Thread: Blog-Beitrag und Instagram als Entwurf (Redakteur), veröffentlicht erst nach Jans Okay

## Tests

- [ ] Feature-Test mit gefälschten Antworten (`Http::fake`), nie das echte Netz
- [ ] Webhook mit falscher Signatur wird abgewiesen; ohne Signatur beim Anbieter: ein gefälschter Aufruf ändert nichts
