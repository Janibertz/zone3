<?php

use App\Services\Strength\RepDb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Kraft-Katalog aus RepDB (01.12.2026, Entscheidungen von Jan).
 *
 * Bisher 49 Übungen mit wger-Bildern in fünf Stilen und YouTube-Links als
 * Überbrückung. Jetzt alle 708 Übungen aus RepDB, rund 100 für Läufer aktiv,
 * ein Bildstil (Start- und Endpose), Schritte und Tipps auf Deutsch.
 *
 * - Die 43 zugeordneten alten Übungen behalten Schlüssel, Name, Gruppe,
 *   Equipment, Vorgaben, Muskeln und Garmin-Zuordnung; Ausführung und Bild
 *   kommen von RepDB.
 * - Sechs alte Übungen ohne Gegenstück werden ausgeschaltet (Text bleibt,
 *   alte Einheiten bleiben lesbar).
 * - Eine Übung, die weder zugeordnet noch von RepDB ist, hätte als einzige
 *   kein Bild im neuen Stil — sie wird ausgeschaltet und im Log genannt.
 * - wger-Bilder (Tabelle `strength_exercise_images`) und YouTube fallen weg.
 *
 * Die Datei liest genau diese Migration. Danach gilt die Datenbank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strength_exercises', function (Blueprint $table) {
            $table->string('repdb_id', 80)->nullable()->unique()->after('key');
            $table->json('steps')->nullable()->after('instructions');
            $table->json('tips')->nullable()->after('steps');
            $table->json('tags')->nullable()->after('tips');
            $table->string('variation', 80)->nullable()->after('tags');
            $table->boolean('unilateral')->default(false)->after('variation');
            $table->string('force_type', 20)->nullable()->after('unilateral');
            $table->json('poses')->nullable()->after('force_type');
        });

        $repdb = collect(RepDb::exercises())->keyBy('id');
        $plan = require database_path('data/strength/repdb-map.php');
        $now = now();

        $fields = fn (array $x) => [
            'repdb_id'     => $x['id'],
            'instructions' => $x['description'],
            'steps'        => json_encode($x['steps'], JSON_UNESCAPED_UNICODE),
            'tips'         => json_encode($x['tips'], JSON_UNESCAPED_UNICODE),
            'tags'         => json_encode($x['tags']),
            'variation'    => $x['variation'],
            'unilateral'   => (bool) $x['unilateral'],
            'force_type'   => $x['force'],
            'poses'        => json_encode($x['poses']),
            'updated_at'   => $now,
        ];

        // 1. Alte Übungen mit Gegenstück: Text und Bild von RepDB.
        foreach ($plan['map'] as $key => $id) {
            DB::table('strength_exercises')->where('key', $key)->update($fields($repdb[$id]));
        }

        // 2. Ohne Gegenstück: ausschalten.
        DB::table('strength_exercises')->whereIn('key', $plan['retire'])->update(['active' => false, 'updated_at' => $now]);

        // 3. Was sonst noch ohne RepDB dasteht (im Admin angelegt), passt nicht
        //    mehr in den einen Stil.
        $orphans = DB::table('strength_exercises')->whereNull('repdb_id')->where('active', true)->pluck('key');
        if ($orphans->isNotEmpty()) {
            DB::table('strength_exercises')->whereIn('key', $orphans)->update(['active' => false, 'updated_at' => $now]);
            Log::warning('Kraft-Katalog: Übungen ohne RepDB ausgeschaltet', ['keys' => $orphans->all()]);
        }

        // 4. Alle übrigen RepDB-Übungen neu, die für Läufer aktiv.
        $mapped = array_flip($plan['map']);
        $active = array_flip($plan['active']);
        $taken = DB::table('strength_exercises')->pluck('key')->flip();
        $sort = (int) DB::table('strength_exercises')->max('sort') + 1;
        $rows = [];

        foreach ($repdb as $id => $x) {
            if (isset($mapped[$id])) {
                continue;
            }
            $key = RepDb::key($id);
            if (isset($taken[$key])) {
                $key = substr($key, 0, 54).'_repdb';
            }
            $taken[$key] = true;
            [$sets, $reps] = RepDb::defaults($x);

            $rows[] = array_merge($fields($x), [
                'key'          => $key,
                'name'         => mb_substr($x['name'], 0, 120),
                'group'        => RepDb::group($x),
                'equipment'    => json_encode(RepDb::equipment($x['equipment'])),
                'level'        => $x['difficulty'],
                'default_sets' => $sets,
                'default_reps' => $reps,
                'default_load' => null,
                'active'       => isset($active[$id]),
                'sort'         => $sort++,
                'muscles'      => json_encode(RepDb::muscles($x)),
                'created_at'   => $now,
            ]);
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('strength_exercises')->insert($chunk);
        }

        Schema::dropIfExists('strength_exercise_images');
        Schema::table('strength_exercises', function (Blueprint $table) {
            $table->dropColumn(['wger_id', 'license', 'license_author', 'youtube_id']);
        });
    }

    public function down(): void
    {
        Schema::table('strength_exercises', function (Blueprint $table) {
            $table->unsignedInteger('wger_id')->nullable();
            $table->string('license', 40)->nullable();
            $table->string('license_author', 120)->nullable();
            $table->string('youtube_id', 11)->nullable();
        });
        Schema::create('strength_exercise_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strength_exercise_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mime', 40)->default('image/jpeg');
            $table->longText('data');
            $table->timestamps();
        });

        DB::table('strength_exercises')->whereNotNull('repdb_id')
            ->whereNotIn('key', array_keys((require database_path('data/strength/repdb-map.php'))['map']))
            ->delete();

        Schema::table('strength_exercises', function (Blueprint $table) {
            $table->dropUnique(['repdb_id']);
            $table->dropColumn(['repdb_id', 'steps', 'tips', 'tags', 'variation', 'unilateral', 'force_type', 'poses']);
        });
    }
};
