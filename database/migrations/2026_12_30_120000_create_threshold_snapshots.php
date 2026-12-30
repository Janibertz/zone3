<?php

use App\Models\RunnerProfile;
use App\Services\Run\ThresholdTrend;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Verlauf der geltenden Schwelle (Jan, 30.12.2026: „Statistik für die
 * Schwellenpace Entwicklung“). Rückwirkend lässt sie sich nicht
 * rekonstruieren; jedes Konto mit Profil bekommt den heutigen Stand als
 * ersten Eintrag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('threshold_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('pace_sec');
            $table->string('source', 32)->nullable();
            $table->string('label', 160)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date']);
        });

        RunnerProfile::query()->whereHas('user')->each(function (RunnerProfile $profile) {
            try {
                ThresholdTrend::record($profile);
            } catch (\Throwable $e) {
                Log::warning('Schwelle merken fehlgeschlagen', ['user_id' => $profile->user_id, 'error' => $e->getMessage()]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('threshold_snapshots');
    }
};
