<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * „Wie war deine Woche?“ (Jan, 02.01.2027, Schritt 4 der Wochenkurve, nur in
 * der Vorschau): je Konto und bewerteter Woche eine Antwort easy · ok · hard.
 * Sie wirkt auf die Woche danach ({@see \App\Models\WeekFeeling::effectFor()}).
 *
 * Jede Einheit merkt sich, auf welche Wirkung sie gebaut wurde
 * (`training_sessions.week_feel`), damit {@see \App\Services\PlanDeltaService}
 * eine schon geschriebene Woche nach einer Antwort neu schreibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('week_feelings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->date('week_start');
            $table->string('answer', 8);
            $table->timestamps();
            $table->unique(['user_id', 'week_start']);
        });

        Schema::table('training_sessions', function (Blueprint $table) {
            $table->string('week_feel', 8)->nullable()->after('volume_step');
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('week_feel');
        });
        Schema::dropIfExists('week_feelings');
    }
};
