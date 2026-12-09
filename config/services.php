<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'strava' => [
        'client_id'              => env('STRAVA_CLIENT_ID'),
        'client_secret'          => env('STRAVA_CLIENT_SECRET'),
        'redirect'               => env('STRAVA_REDIRECT_URI'),
        'webhook_callback_url'   => env('STRAVA_WEBHOOK_CALLBACK_URL', env('APP_URL') . '/strava/webhook'),
        'webhook_verify_token'   => env('STRAVA_WEBHOOK_VERIFY_TOKEN', 'zone3_webhook'),
    ],

    // Garmin Connect Developer Program (OAuth2 mit PKCE). Die Token-URL steht
    // hier und nicht im Code: Garmins PKCE-Spezifikation nennt diauth, ein
    // anderer Entwurf connectapi — umstellbar ohne Deploy von Code.
    'garmin' => [
        'client_id'     => env('GARMIN_CLIENT_ID'),
        'client_secret' => env('GARMIN_CLIENT_SECRET'),
        'redirect'      => env('GARMIN_REDIRECT_URI', env('APP_URL') . '/garmin/callback'),
        'authorize_url' => env('GARMIN_AUTHORIZE_URL', 'https://connect.garmin.com/oauth2Confirm'),
        'token_url'     => env('GARMIN_TOKEN_URL', 'https://diauth.garmin.com/di-oauth2-service/oauth/token'),
        'api_url'       => env('GARMIN_API_URL', 'https://apis.garmin.com'),
    ],

    // COROS ueber MCP (seit 05.11.2026). Keine Freigabe noetig: Zone3
    // registriert sich selbst als OAuth-Client (dynamische Registrierung).
    // EU-Endpunkt, weil die Athleten in Deutschland sind (Auskunft COROS).
    // `enabled` blendet die Verbindung im Profil ein — aus, bis sie mit
    // echten Konten geprueft ist.
    'coros' => [
        'enabled'   => (bool) env('COROS_ENABLED', false),
        'base_url'  => env('COROS_MCP_BASE_URL', 'https://mcpeu.coros.com'),
        'client_id' => env('COROS_CLIENT_ID'),
        'redirect'  => env('COROS_REDIRECT_URI', env('APP_URL') . '/coros/callback'),
    ],

    // Polar AccessLink (seit 13.11.2026). Client im Polar-Admin
    // (admin.polaraccesslink.com), kein Antrag. Ohne ID/Secret ist die
    // Verbindung ausgeblendet.
    'polar' => [
        'client_id'     => env('POLAR_CLIENT_ID'),
        'client_secret' => env('POLAR_CLIENT_SECRET'),
        'redirect'      => env('POLAR_REDIRECT_URI', env('APP_URL') . '/polar/callback'),
        'auth_url'      => 'https://flow.polar.com/oauth2/authorization',
        'token_url'     => 'https://polarremote.com/v2/oauth2/token',
        'api_url'       => env('POLAR_API_URL', 'https://www.polaraccesslink.com'),
    ],

    // WHOOP (seit 13.11.2026). App im WHOOP Developer Dashboard, Sandbox =
    // 10 Mitglieder ohne Freigabe. Ohne ID/Secret ist die Verbindung ausgeblendet.
    // Instagram API mit Instagram-Login (seit 27.11.2026): Zone3 veröffentlicht
    // die Beiträge aus resources/content/instagram selbst (instagram:publish).
    // App „Zone3“ im Meta-Entwicklerportal (Portfolio Boostlife, Entwicklungsmodus,
    // @zone3.run als Instagram-Tester). Ohne beide Werte passiert nichts.
    'instagram' => [
        'account_id'   => env('INSTAGRAM_ACCOUNT_ID'),
        'access_token' => env('INSTAGRAM_ACCESS_TOKEN'),
        'api_url'      => env('INSTAGRAM_API_URL', 'https://graph.instagram.com'),
    ],

    'whoop' => [
        'client_id'     => env('WHOOP_CLIENT_ID'),
        'client_secret' => env('WHOOP_CLIENT_SECRET'),
        'redirect'      => env('WHOOP_REDIRECT_URI', env('APP_URL') . '/whoop/callback'),
        'auth_url'      => 'https://api.prod.whoop.com/oauth/oauth2/auth',
        'token_url'     => 'https://api.prod.whoop.com/oauth/oauth2/token',
        'api_url'       => env('WHOOP_API_URL', 'https://api.prod.whoop.com/developer'),
    ],

    // Freunde: `public` = die Funktion ist für alle offen. Solange aus, nennt
    // die Startseite Freunde nicht (Abschnitt „Mit deinen Freunden“). Schaltet
    // kein Konto frei, das bleibt `users.friends_enabled` im Admin.
    'friends' => [
        'public' => (bool) env('FRIENDS_PUBLIC', false),
    ],

    // Suunto Cloud API (seit 03.12.2026). OAuth-App im Profil der Suunto API
    // Zone (apizone.suunto.com). Jeder API-Aufruf braucht zusätzlich den
    // Subscription Key (Developer API zum Bauen, Production API zum Start).
    // Ohne ID/Secret/Key ist die Verbindung ausgeblendet. `public` = für alle
    // Athleten; aus, bis Suunto OpenAI als Subunternehmer zugestimmt hat
    // (Vertrag §11) — bis dahin sehen nur Admins Suunto.
    'suunto' => [
        'client_id'        => env('SUUNTO_CLIENT_ID'),
        'client_secret'    => env('SUUNTO_CLIENT_SECRET'),
        'subscription_key' => env('SUUNTO_SUBSCRIPTION_KEY'),
        'webhook_secret'   => env('SUUNTO_WEBHOOK_SECRET'),
        'public'           => (bool) env('SUUNTO_PUBLIC', false),
        'redirect'         => env('SUUNTO_REDIRECT_URI', env('APP_URL') . '/suunto/callback'),
        'auth_url'         => 'https://cloudapi-oauth.suunto.com/oauth/authorize',
        'token_url'        => 'https://cloudapi-oauth.suunto.com/oauth/token',
        'deauth_url'       => 'https://cloudapi-oauth.suunto.com/oauth/deauthorize',
        'api_url'          => env('SUUNTO_API_URL', 'https://cloudapi.suunto.com'),
    ],

    // intervals.icu (seit 15.11.2026), nur als Brücke zu Zwift: Radeinheiten in
    // den intervals-Kalender, Zwift-Fahrten zurück. OAuth-App unter
    // intervals.icu/settings/apps. Ohne ID/Secret ist die Verbindung ausgeblendet.
    // ROUVY Public API (seit 18.11.2026): Radeinheiten in die ROUVY-Bibliothek,
    // Fahrten per signiertem Webhook zurück. Client-ID/Secret vergibt ROUVY
    // (api@rouvy.com). Ohne ID/Secret ist die Verbindung ausgeblendet.
    'rouvy' => [
        'client_id'     => env('ROUVY_CLIENT_ID'),
        'client_secret' => env('ROUVY_CLIENT_SECRET'),
        'redirect'      => env('ROUVY_REDIRECT_URI', env('APP_URL') . '/rouvy/callback'),
        'api_url'       => env('ROUVY_API_URL', 'https://api.rouvy.com'),
    ],

    'intervals' => [
        'client_id'      => env('INTERVALS_CLIENT_ID'),
        'client_secret'  => env('INTERVALS_CLIENT_SECRET'),
        // Steht in der App bei intervals.icu unter „Webhook Authorization Header“.
        'webhook_secret' => env('INTERVALS_WEBHOOK_SECRET'),
        'redirect'       => env('INTERVALS_REDIRECT_URI', env('APP_URL') . '/intervals/callback'),
        'auth_url'       => 'https://intervals.icu/oauth/authorize',
        'token_url'      => 'https://intervals.icu/api/oauth/token',
        'api_url'        => env('INTERVALS_API_URL', 'https://intervals.icu/api/v1'),
    ],

    'openai' => [
        'api_key'    => env('OPENAI_API_KEY'),
        'model'      => env('OPENAI_MODEL',      'gpt-5.6-sol'),     // Plan
        'model_mid'  => env('OPENAI_MODEL_MID',  'gpt-5.6-terra'),   // Coach-Chat, Schwellenpace
        'model_mini' => env('OPENAI_MODEL_MINI', 'gpt-5.6-luna'),    // alles Kurze

        // Bilder und Sprachnachrichten an den Coach (Telegram). Ohne Angabe
        // liest das kleine Modell die Bilder.
        'model_vision'     => env('OPENAI_MODEL_VISION'),
        'model_transcribe' => env('OPENAI_MODEL_TRANSCRIBE', 'gpt-4o-mini-transcribe'),

        // Hintergrund-Aufrufe ueber Flex: halber Preis, langsamer.
        'flex'       => env('OPENAI_FLEX', true),

        // Coach-Chat (seit 22.11.2026): Responses API mit Reasoning. `chat`
        // ist der Notausgang zurück auf Chat Completions ohne Reasoning;
        // `app_settings.coach_engine` schlägt die Umgebung.
        'coach_engine'    => env('OPENAI_COACH_ENGINE', 'responses'),
        'coach_reasoning' => env('OPENAI_COACH_REASONING', 'low'),
        // Stufe 2 (22.11.2026): v2 = plan_change mit IDs, Prüfer und Rückgängig;
        // v1 = die alten Werkzeuge. Notausgang auch über app_settings.coach_tools.
        'coach_tools'     => env('OPENAI_COACH_TOOLS', 'v2'),
        // Stufe 3 (01.12.2026): v3 = Gedächtnis in coach_memories; notes = das
        // alte Textfeld coach_notes. Notausgang auch über app_settings.coach_memory.
        'coach_memory'    => env('OPENAI_COACH_MEMORY', 'v3'),

        // Tagesbudgets in Euro (0 = aus). Das Monatslimit steht zusaetzlich
        // hart auf der OpenAI-Plattform; diese hier fangen eine Schleife ab,
        // bevor sie den Monat aufbraucht.
        'budget' => [
            'daily_eur'      => (float) env('OPENAI_BUDGET_DAILY_EUR', 1.00),
            'user_daily_eur' => (float) env('OPENAI_BUDGET_USER_DAILY_EUR', 1.00),
            // Das harte Limit auf der OpenAI-Plattform, nur zum Anzeigen
            // (KI-Kosten im Admin). Ändert man es dort, hier nachziehen.
            'monthly_usd'    => (float) env('OPENAI_BUDGET_MONTHLY_USD', 15),
        ],
    ],

    // Telegram-Bot fuer den Coach. Das Webhook-Geheimnis wird aus APP_KEY
    // abgeleitet, wenn es nicht gesetzt ist — eine Variable weniger, die in
    // Coolify fehlen kann.
    // Empfänger des Kontaktformulars im Impressum (dieselbe Adresse wie in
    // resources/js/legal.js).
    // Lesender Diagnose-Zugang /diagnose/* (mindestens 32 Zeichen, sonst aus).
    'diagnose' => [
        'token' => env('DIAGNOSE_TOKEN'),
    ],

    'contact' => [
        'address' => env('CONTACT_MAIL_ADDRESS', 'jan.anders@zone3.run'),
    ],

    // Ortssuche für den Treffpunkt (Freunde). Kein Schlüssel; siehe PlaceSearch.
    'place_search' => [
        'url' => env('PLACE_SEARCH_URL', 'https://nominatim.openstreetmap.org'),
    ],

    'telegram' => [
        'bot_token'      => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    // Push an die iOS-App (Apple Push Notification service). Schlüssel unter
    // developer.apple.com → Keys, Inhalt der .p8-Datei in APNS_KEY.
    'apns' => [
        'key_id'     => env('APNS_KEY_ID'),
        'team_id'    => env('APNS_TEAM_ID'),
        'key'        => env('APNS_KEY'),
        'bundle_id'  => env('APNS_BUNDLE_ID', 'run.zone3.app'),
        'production' => env('APNS_PRODUCTION', true),
    ],

    // Push an die Android-App: Inhalt der Dienstkonto-JSON aus Firebase
    // (Projekteinstellungen → Dienstkonten). Ohne bekommt Android keinen Push.
    // Android App Links (/.well-known/assetlinks.json): SHA-256 des
    // App-Signaturschlüssels aus der Play Console, mehrere mit Komma.
    'android' => [
        'package'     => 'run.zone3.app',
        'cert_sha256' => env('ANDROID_CERT_SHA256', 'B1:D3:26:4D:C6:06:3A:3A:0E:52:AD:F3:98:5E:39:1D:92:3A:18:75:8A:74:E7:ED:6A:B6:4D:31:95:3D:3D:17'),
    ],

    'fcm' => [
        'service_account' => env('FCM_SERVICE_ACCOUNT'),
    ],

    // „Mit Apple fortfahren“. In der iOS-App gilt die Bundle-ID, im Browser
    // die Services-ID (Developer-Konto → Identifiers → Services IDs). Ohne
    // Services-ID gibt es den Knopf nur in der App. Ein Schlüssel ist nicht
    // nötig: Zone3 prüft nur das id_token, es tauscht keinen Code.
    'apple_signin' => [
        'client_id' => env('APPLE_SIGNIN_CLIENT_ID'),
        'bundle_id' => env('APNS_BUNDLE_ID', 'run.zone3.app'),
    ],

    'webpush' => [
        'public_key'  => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject'     => env('VAPID_SUBJECT', 'mailto:admin@zone3.app'),
    ],

];
