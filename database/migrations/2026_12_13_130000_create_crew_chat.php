<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crew-Chat (Jan, 13.12.2026): fortlaufende Nachrichten in der Crew, nur
 * Text bis 280 Zeichen plus Reaktionen, dazu automatische Zeilen von Zone3.
 * Nachrichten bleiben unbegrenzt; neue Mitglieder sehen sie ab ihrem Beitritt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crew_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crew_id')->constrained()->cascadeOnDelete();
            // text = von einem Mitglied, system = Zeile von Zone3.
            $table->string('kind', 12)->default('text');
            // Autor einer Nachricht. Ein gelöschtes Konto nimmt seine Nachrichten mit.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('body', 280)->nullable();
            // Systemzeilen: was passiert ist (done, all, reached, missed, joined),
            // um wen es geht und, je Crew eindeutig, woran die Zeile hängt.
            $table->string('event', 16)->nullable();
            $table->string('event_key', 64)->nullable();
            $table->foreignId('subject_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('training_session_id')->nullable()->constrained()->cascadeOnDelete();
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['crew_id', 'event_key']);
            $table->index(['crew_id', 'id']);
        });

        Schema::create('crew_message_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crew_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->timestamps();
            $table->unique(['crew_message_id', 'user_id']);
        });

        Schema::table('crew_members', function (Blueprint $table) {
            // Bis wohin gelesen, bis wohin benachrichtigt (höchstens eine Mitteilung je Stunde), stumm.
            $table->dateTime('chat_read_at')->nullable();
            $table->dateTime('chat_notified_at')->nullable();
            $table->boolean('chat_muted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('crew_members', function (Blueprint $table) {
            $table->dropColumn(['chat_read_at', 'chat_notified_at', 'chat_muted']);
        });
        Schema::dropIfExists('crew_message_reactions');
        Schema::dropIfExists('crew_messages');
    }
};
