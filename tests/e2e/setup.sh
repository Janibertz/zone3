#!/usr/bin/env bash
# Frische Datenbank und das Testkonto für die Browser-Tests.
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
