<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Die Tageszeit steht neben dem Titel, nicht darin (Jan, 04.12.2026,
 * Design-Prüfung): „Morgens: Locker mit Lauf-ABC“ wird „Locker mit
 * Lauf-ABC“ mit `day_part = am`. Neue Titel trennt der Setter am Modell
 * ({@see \App\Models\TrainingSession::splitDayPart()}); hier zieht der
 * Bestand nach, mit derselben Regel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->string('day_part', 2)->nullable();
        });

        DB::table('training_sessions')
            ->where(fn ($q) => $q->where('title', 'like', 'Morgens%')->orWhere('title', 'like', 'Abends%')
                ->orWhere('title', 'like', 'morgens%')->orWhere('title', 'like', 'abends%'))
            ->orderBy('id')
            ->select(['id', 'title'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    [$part, $title] = \App\Models\TrainingSession::splitDayPart($row->title);
                    if ($part) {
                        DB::table('training_sessions')->where('id', $row->id)->update(['title' => $title, 'day_part' => $part]);
                    }
                }
            });
    }

    public function down(): void
    {
        foreach (\App\Models\TrainingSession::DAY_PARTS as $part => $label) {
            DB::table('training_sessions')->where('day_part', $part)->orderBy('id')->select(['id', 'title'])
                ->chunkById(500, function ($rows) use ($label) {
                    foreach ($rows as $row) {
                        DB::table('training_sessions')->where('id', $row->id)->update(['title' => "{$label}: {$row->title}"]);
                    }
                });
        }

        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('day_part');
        });
    }
};
