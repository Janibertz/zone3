#!/usr/bin/env bash
# Frische Datenbank und das Testkonto für die Browser-Tests.
#
# E2E_BIG_UPDATE=1 setzt danach den Zeitpunkt des großen Updates in die
# Vergangenheit (mutiges Design und Punkte für alle), siehe `npm run
# e2e:nach-update`. Ohne die Variable steht kein Zeitpunkt in der Datenbank.
set -euo pipefail
cd "$(dirname "$0")/../.."
source tests/e2e/env.sh
rm -f "$DB_DATABASE"
touch "$DB_DATABASE"
php artisan config:clear --no-interaction >/dev/null
# Der Datei-Cache überlebt die neue Datenbank: die Marke `points-today:{id}`
# (10 min) hielt beim zweiten Lauf den Punkte-Abgleich auf Heute zurück, und
# der Zeitpunkt des großen Updates steht dort 30 s.
php artisan cache:clear --no-interaction >/dev/null
php artisan migrate --force --no-interaction >/dev/null
php artisan db:seed --class=CoachSeeder --force --no-interaction >/dev/null
php artisan testdev:create --no-interaction
if [ "${E2E_BIG_UPDATE:-}" = "1" ]; then
    php artisan tinker --execute='app(\App\Services\Release\BigUpdate::class)->set("2026-12-29 00:00:00");' >/dev/null
    echo "Großes Update: live für alle (E2E_BIG_UPDATE=1)"
fi
