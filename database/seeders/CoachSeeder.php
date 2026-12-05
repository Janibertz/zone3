<?php

namespace Database\Seeders;

use App\Models\Coach;
use App\Services\Coach\CoachVoice;
use Illuminate\Database\Seeder;

/**
 * Schreibt die vier Coaches aus {@see CoachVoice} in die Tabelle. Läuft bei
 * jedem Deploy (`startup.sh`): gepflegt werden die Texte im Code, nicht im
 * Admin. Gesucht wird über den Schlüssel (`slug`), also behält ein Coach
 * seine ID und jeder Athlet seinen Coach.
 */
class CoachSeeder extends Seeder
{
    public function run(): void
    {
        foreach (CoachVoice::rows() as $data) {
            Coach::updateOrCreate(['slug' => $data['slug']], $data);
        }
    }
}
