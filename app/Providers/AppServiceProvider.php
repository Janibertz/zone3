<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Der Katalog merkt sich die Übungen — je Anfrage bzw. je Job, damit
        // der Queue-Worker eine Änderung im Admin beim nächsten Job sieht.
        $this->app->scoped(\App\Services\Strength\StrengthCatalog::class);

        // COROS-Kalender heute ueber MCP. Bewilligt COROS die Partner API,
        // wird hier die zweite Umsetzung eingetragen.
        $this->app->bind(\App\Services\Coros\CorosCalendar::class, \App\Services\Coros\McpCorosCalendar::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Keine Mail an Adressen ohne Postfach (Demo-Konto für Apple, testdev).
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Mail\Events\MessageSending::class,
            [\App\Services\Mail\SuppressedRecipients::class, 'handle'],
        );

        // Jede Nachricht des Coaches loest eine Benachrichtigung aus —
        // zentral, damit keine Quelle es vergisst.
        \App\Models\CoachMessage::observe(\App\Observers\CoachMessageObserver::class);

        // Vorschlaege des Coaches gehen mit Knoepfen nach Telegram.
        \App\Models\SessionRecommendation::observe(\App\Observers\SessionRecommendationObserver::class);
        \App\Models\TrainingSession::observe(\App\Observers\TrainingSessionObserver::class);
    }
}
