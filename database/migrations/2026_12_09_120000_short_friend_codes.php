<?php

use App\Services\Friends\Friends;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Freundescodes zum Abtippen (Jan, 09.12.2026): acht Zeichen statt der zwölf
 * im ersten Link. Wer schon einen Link hatte (seit dem Vormittag desselben
 * Tages), bekommt einen neuen Code; bestehende Freundschaften bleiben.
 */
return new class extends Migration
{
    public function up(): void
    {
        $friends = app(Friends::class);

        DB::table('users')->whereNotNull('friend_code')->orderBy('id')->get(['id', 'friend_code'])
            ->reject(fn ($u) => Friends::isCode($u->friend_code))
            ->each(fn ($u) => DB::table('users')->where('id', $u->id)->update(['friend_code' => $friends->freshCode()]));
    }

    public function down(): void {}
};
