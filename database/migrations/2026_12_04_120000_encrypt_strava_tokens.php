<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strava-Tokens standen im Klartext in `strava_accounts` — als einzige
 * Anbindung (Garmin, COROS, Polar … sind verschlüsselt). Wer die Datenbank
 * oder einen Dump las, konnte damit Stravas API im Namen des Athleten
 * benutzen.
 *
 * Verschlüsselter Text ist länger als 255 Zeichen, darum werden die Spalten
 * zu TEXT. Der Cast `EncryptedToken` liest beides, alt und neu; die
 * Reihenfolge von Deploy und Migration ist deshalb egal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strava_accounts', function (Blueprint $table) {
            $table->text('access_token')->change();
            $table->text('refresh_token')->change();
        });

        DB::table('strava_accounts')->orderBy('id')->each(function ($row) {
            $update = [];

            foreach (['access_token', 'refresh_token'] as $column) {
                $value = $row->{$column};

                if ($value === null || $value === '' || $this->isEncrypted($value)) {
                    continue;
                }

                $update[$column] = Crypt::encryptString($value);
            }

            if ($update) {
                DB::table('strava_accounts')->where('id', $row->id)->update($update);
            }
        });
    }

    public function down(): void
    {
        DB::table('strava_accounts')->orderBy('id')->each(function ($row) {
            $update = [];

            foreach (['access_token', 'refresh_token'] as $column) {
                $value = $row->{$column};

                if ($value !== null && $value !== '' && $this->isEncrypted($value)) {
                    $update[$column] = Crypt::decryptString($value);
                }
            }

            if ($update) {
                DB::table('strava_accounts')->where('id', $row->id)->update($update);
            }
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
