// Vor `npx cap sync android` aufrufen (neben push-config.mjs).
// Health Connect (08.12.2026): nimmt @capgo/capacitor-health in
// android.includePlugins auf — nur in der Kopie des Repos im Workflow, damit
// eine Änderung an capacitor.config.json keinen iOS-Build auslöst. Welche
// Berechtigungen das Plugin behalten darf, regelt
// android/app/src/main/AndroidManifest.xml (tools:node="remove").
import { readFileSync, writeFileSync } from 'node:fs';

const PLUGIN = '@capgo/capacitor-health';
const file = 'capacitor.config.json';
const config = JSON.parse(readFileSync(file, 'utf8'));
config.android ??= {};
const list = config.android.includePlugins ?? [];
if (!list.includes(PLUGIN)) config.android.includePlugins = [...list, PLUGIN];
writeFileSync(file, JSON.stringify(config, null, 4) + '\n');
console.log('Health Connect an:', config.android.includePlugins.join(', '));
