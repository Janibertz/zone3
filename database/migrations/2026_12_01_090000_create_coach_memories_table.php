<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stufe 3 des Coaches: das Gedächtnis als einzelne Einträge statt eines
 * Textfelds (Jans Go 30.11.2026). Die bestehenden coach_notes werden
 * übernommen (Art „alt“, Quelle „alt“), das Textfeld bleibt als Notausgang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->text('text');
            $table->string('source', 20);
            $table->unsignedBigInteger('coach_message_id')->nullable();
            $table->date('valid_until')->nullable();
            $table->unsignedBigInteger('replaced_by')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'replaced_by', 'valid_until']);
        });

        DB::table('runner_profiles')->whereNotNull('coach_notes')->where('coach_notes', '!=', '')
            ->orderBy('id')->each(function ($profile) {
                $lines = preg_split('/\R/', (string) $profile->coach_notes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $rows  = [];
                $seen  = [];
                foreach (array_slice($lines, -40) as $line) {
                    $date = null;
                    $text = trim(preg_replace('/^\s*-\s*/', '', $line));
                    if (preg_match('/^\[(\d{2}\.\d{2}\.\d{4})\]\s*(.*)$/u', $text, $m)) {
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d.m.Y', $m[1])->setTime(12, 0);
                        } catch (\Throwable) {
                            $date = null;
                        }
                        $text = trim($m[2]);
                    }
                    $key = mb_strtolower($text);
                    if ($text === '' || isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $stamp      = $date ?? now();
                    $rows[]     = [
                        'user_id'    => $profile->user_id,
                        'kind'       => 'alt',
                        'text'       => $text,
                        'source'     => 'alt',
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ];
                }
                if ($rows !== []) {
                    DB::table('coach_memories')->insert($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_memories');
    }
};
