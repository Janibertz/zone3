// Vor `npx cap sync android` aufrufen.
// Push auf Android läuft über Firebase und braucht google-services.json.
// Die Datei steht nicht im Repo, sondern als GitHub-Secret
// GOOGLE_SERVICES_JSON. Mit Secret wird sie nach android/app geschrieben und
// das Push-Plugin in android.includePlugins aufgenommen (nur in dieser Kopie
// des Repos im Workflow). Ohne Secret bleibt das Plugin draußen: ein Build
// mit Plugin, aber ohne Firebase, stürzt beim Einschalten der Mitteilungen
// ab. Die Seite merkt das (nativePlugin() liefert null) und fragt nicht.
// capacitor.config.json selbst bleibt unverändert, damit kein iOS-Build
// (macOS-Minuten, neuer TestFlight-Build) davon ausgelöst wird.
import { readFileSync, writeFileSync } from 'node:fs';

const PLUGIN = '@capacitor/push-notifications';
const json = (process.env.GOOGLE_SERVICES_JSON ?? '').trim();

if (!json) {
    console.log('::warning::Kein GOOGLE_SERVICES_JSON – Android-Build ohne Push');
    process.exit(0);
}

const parsed = JSON.parse(json);
const packages = (parsed.client ?? []).map(c => c.client_info?.android_client_info?.package_name);
if (!packages.includes('run.zone3.app')) {
    console.error('google-services.json gehört nicht zu run.zone3.app:', packages.join(', '));
    process.exit(1);
}
writeFileSync('android/app/google-services.json', json + '\n');

const file = 'capacitor.config.json';
const config = JSON.parse(readFileSync(file, 'utf8'));
const list = config.android?.includePlugins ?? [];
if (!list.includes(PLUGIN)) config.android.includePlugins = [...list, PLUGIN];
writeFileSync(file, JSON.stringify(config, null, 4) + '\n');
console.log('Push an: Firebase-Projekt', parsed.project_info?.project_id);
