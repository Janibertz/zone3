<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gelöschte Konten nachvollziehen (Jan, 04.12.2026, nachdem ein Tester
 * verschwunden war und niemand sagen konnte, wer gelöscht hatte). Bewusst
 * ohne Namen und Mail: wer sein Konto löscht, darf erwarten, dass er weg ist.
 * Es bleibt nur, was die Frage „wer, wann, warum“ beantwortet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_deletions', function (Blueprint $table) {
            $table->id();
            // Die alte ID, kein Fremdschlüssel — das Konto gibt es nicht mehr.
            $table->unsignedBigInteger('user_id');
            $table->date('registered_on')->nullable();
            $table->string('signup_source', 40)->nullable();
            $table->boolean('was_waitlisted')->default(false);
            // self = im Profil, admin = im Admin, waitlist = auf der Warteliste
            // abgelehnt, other = anderer Weg (Konsole).
            $table->string('deleted_by', 16);
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            // Ein Admin hat in der Übernahme „Konto löschen“ gedrückt.
            $table->boolean('while_impersonating')->default(false);
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletions');
    }
};
