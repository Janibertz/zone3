<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\AdminMfa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Notausgang, wenn Handy und Notfall-Codes weg sind: im Coolify-Terminal
 * `php artisan admin:mfa-reset <id oder E-Mail>`. Beim nächsten Besuch im
 * Admin wird der zweite Faktor neu eingerichtet.
 */
class ResetAdminMfa extends Command
{
    protected $signature = 'admin:mfa-reset {user : Konto-ID oder E-Mail}';

    protected $description = 'Setzt den zweiten Faktor eines Admins zurück';

    public function handle(): int
    {
        $key = (string) $this->argument('user');
        $user = ctype_digit($key) ? User::find((int) $key) : User::where('email', $key)->first();

        if (! $user) {
            $this->error('Kein Konto gefunden.');

            return self::FAILURE;
        }

        AdminMfa::reset($user);
        Log::warning('Admin-MFA zurückgesetzt (Konsole)', ['user_id' => $user->id]);
        $this->info("Zweiter Faktor für Konto {$user->id} zurückgesetzt. Beim nächsten Admin-Besuch neu einrichten.");

        return self::SUCCESS;
    }
}
