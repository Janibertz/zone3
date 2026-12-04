<?php

namespace App\Services\AI;

use App\Models\AiLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Der Zugang zu OpenAI: ein Aufruf, ein Protokolleintrag.
 *
 * Vorher steckte dieser Transport in derselben Klasse wie zweiundzwanzig
 * Prompt-Bauer — 2786 Zeilen, in denen die Fachlichkeit und die Technik
 * nicht zu trennen waren. Hier bleibt nur noch, was jeder Aufruf braucht:
 * Modellwahl, Zeitlimit, Kostenprotokoll und Fehlerbehandlung.
 *
 * Der Zustand (Nutzer, Coach-Persoenlichkeit) ist bewusst veraenderlich und
 * gilt fuer die Dauer eines Requests beziehungsweise eines Jobs.
 *
 * Seit dem 28.10.2026 kostet jeder Aufruf echtes Geld (das Teilen der Daten
 * mit OpenAI ist aus, und damit das Freikontingent). Deshalb stehen hier
 * auch die Bremsen: Flex fuer alles im Hintergrund, ein Tagesbudget pro
 * Athlet und fuer alle zusammen, und eine Notbremse, wenn OpenAI meldet,
 * dass Guthaben oder Ausgabenlimit erschoepft sind.
 */
class OpenAIClient
{
    /**
     * Aufrufarten, die das Tagesbudget eines Athleten nicht sperrt.
     *
     * Der Plan ist der Kern der App und laeuft fast immer ohne Zutun des
     * Athleten (Sonntag 19:00, Lueckenschluss um 05:00). Ein Athlet, der
     * tagsueber viel mit dem Coach schreibt, soll dadurch nicht ohne Woche
     * dastehen. Das Tagesbudget fuer alle gilt trotzdem.
     */
    public const BUDGET_EXEMPT = ['event_plan'];

    /** Anfang des Grundes, wenn das Tagesbudget eines Athleten sperrt. */
    public const USER_BUDGET_REASON = 'Tagesbudget des Athleten erreicht';

    /** Cache-Schluessel der Notbremse. */
    public const BLOCK_KEY = 'openai:blocked';

    /** Steht im KI-Log an einem Aufruf, dessen Antwort kein lesbares JSON war. */
    public const UNREADABLE = 'Antwort war kein lesbares JSON.';

    /** Die `ai_logs`-Zeile des letzten `chat()` — für {@see noteUnreadable()}. */
    private ?int $lastLogId = null;

    /** Wie lange die Notbremse nach einem Quota-Fehler haelt. */
    private const BLOCK_MINUTES = 60;

    /**
     * Flex antwortet langsamer als Standard. Das Zeitlimit wird deshalb
     * verdoppelt; laeuft es trotzdem ab, folgt ein Versuch auf Standard.
     * Die Jobs, die Flex benutzen, haben ihr Zeitlimit darauf ausgelegt.
     */
    public const FLEX_TIMEOUT_FACTOR = 2;

    protected string $apiKey;
    protected string $model;
    protected string $modelMid;
    protected string $modelMini;
    protected string $modelVision;
    protected string $modelTranscribe;
    protected string $baseUrl = 'https://api.openai.com/v1';
    protected ?string $coachPersonality = null;
    protected ?int $userId = null;

    public function __construct()
    {
        // Ohne die Umgebungsvariablen liefert config() null. Die Eigenschaften
        // sind als string deklariert — die Klasse liess sich dann nicht einmal
        // erzeugen, und der Container warf einen TypeError, lange bevor
        // irgendjemand einen Aufruf machen wollte. Ein fehlender Schluessel
        // soll beim Aufruf scheitern, nicht beim Hochfahren.
        //
        // Die Vorgaben stehen in config/services.php — hier nur ein Rueckfall
        // auf dieselben Namen, nicht auf eine zweite, veraltende Liste.
        $this->apiKey    = config('services.openai.api_key')    ?? '';
        $this->model     = config('services.openai.model')      ?: 'gpt-5.6-sol';
        $this->modelMid  = config('services.openai.model_mid')  ?: 'gpt-5.6-terra';
        $this->modelMini = config('services.openai.model_mini') ?: 'gpt-5.6-luna';
        $this->modelVision     = config('services.openai.model_vision')     ?: $this->modelMini;
        $this->modelTranscribe = config('services.openai.model_transcribe') ?: 'gpt-4o-mini-transcribe';
    }

    /** Liest Bilder, die der Athlet dem Coach schickt. Vorgabe: das kleine Modell. */
    public function vision(): string
    {
        return $this->modelVision;
    }

    /** Schreibt Sprachnachrichten ab. */
    public function transcriber(): string
    {
        return $this->modelTranscribe;
    }

    /** Das grosse Modell — nur noch fuer den Plan. */
    public function main(): string
    {
        return $this->model;
    }

    /**
     * Das mittlere Modell — Coach-Chat und Schwellenpace.
     *
     * Der Chat laeuft mit `reasoning_effort: none` (siehe chatWithTools()),
     * also ohne das, wofuer das grosse Modell den Aufpreis nimmt. Die
     * Schwellenpace wird plausibilisiert und ist nur eine von drei Quellen
     * des VDOT. Fuer beide reicht die Mitte zum halben Preis.
     */
    public function mid(): string
    {
        return $this->modelMid;
    }

    /** Das kleine Modell — fuer alles Kurze. */
    public function mini(): string
    {
        return $this->modelMini;
    }

    public function withCoach(?string $personalityPrompt): static
    {
        $this->coachPersonality = $personalityPrompt;

        return $this;
    }

    public function forUser(?int $userId): static
    {
        $this->userId = $userId;

        return $this;
    }

    /**
     * Darf der Athlet heute noch mit dem Coach schreiben?
     *
     * Zwei Grenzen: die Anzahl (`ai_daily_limit`, im Admin pro Athlet
     * einstellbar) und das Geld ({@see blockReason()}). Die Anzahl allein
     * sagte nichts darueber, was ein Gespraech mit drei Werkzeugrunden kostet.
     */
    public function isRateLimited(): bool
    {
        return $this->chatBlockReason() !== null;
    }

    /**
     * Warum ein Aufruf jetzt nicht stattfinden darf — oder null.
     *
     * Drei Bremsen, die teuerste zuerst:
     *
     *  1. **Notbremse.** OpenAI hat `insufficient_quota` oder ein
     *     Ausgabenlimit gemeldet. Jeder weitere Aufruf scheitert ohnehin;
     *     ohne Sperre rennt jeder Job und jeder Tagesform-Eintrag einzeln
     *     gegen dieselbe Wand.
     *  2. **Tagesbudget fuer alle** (`budget.daily_eur`). Faengt eine
     *     Schleife ab, die das Monatslimit der Plattform sonst erst am
     *     Monatsende stoppt.
     *  3. **Tagesbudget pro Athlet** (`users.ai_daily_budget_eur`, sonst
     *     `budget.user_daily_eur`), ausser fuer
     *     die Aufrufarten in {@see BUDGET_EXEMPT}.
     *
     * Gezaehlt wird in Euro aus `ai_logs.cost_eur`, nicht in Aufrufen: ein
     * Plan kostet so viel wie hundert Tagessprueche.
     */
    public function blockReason(?string $callType = null): ?string
    {
        if ($reason = Cache::get(self::BLOCK_KEY)) {
            return 'Notbremse: ' . $reason;
        }

        $daily = self::dailyBudgetEur();
        if ($daily > 0 && AiLog::todayCost() >= $daily) {
            return sprintf('Tagesbudget fuer alle erreicht (%.2f EUR)', $daily);
        }

        if ($this->userId && ! in_array($callType, self::BUDGET_EXEMPT, true)) {
            $perUser = $this->userBudgetEur();
            if ($perUser > 0 && AiLog::todayCost($this->userId) >= $perUser) {
                return sprintf(self::USER_BUDGET_REASON . ' (%.2f EUR)', $perUser);
            }
        }

        return null;
    }

    /**
     * Das Euro-Budget des Athleten fuer heute: was im Admin an ihm steht,
     * sonst die Vorgabe aus der Umgebung. 0 = unbegrenzt.
     */
    public function userBudgetEur(): float
    {
        $own = $this->userId ? User::whereKey($this->userId)->value('ai_daily_budget_eur') : null;

        return $own !== null
            ? (float) $own
            : self::userDefaultBudgetEur();
    }

    /** Schlüssel in `app_settings` — im Admin unter Einstellungen änderbar (seit 22.11.2026). */
    public const SETTING_DAILY_BUDGET = 'openai_budget_daily_eur';
    public const SETTING_USER_BUDGET  = 'openai_budget_user_daily_eur';

    /**
     * Tagesbudget für alle in Euro: was im Admin eingetragen ist, sonst
     * `OPENAI_BUDGET_DAILY_EUR`. 0 = unbegrenzt.
     */
    public static function dailyBudgetEur(): float
    {
        return self::setting(self::SETTING_DAILY_BUDGET) ?? (float) config('services.openai.budget.daily_eur', 0);
    }

    /** Vorgabe je Athlet in Euro (Admin, sonst `OPENAI_BUDGET_USER_DAILY_EUR`). 0 = unbegrenzt. */
    public static function userDefaultBudgetEur(): float
    {
        return self::setting(self::SETTING_USER_BUDGET) ?? (float) config('services.openai.budget.user_daily_eur', 0);
    }

    private static function setting(string $key): ?float
    {
        $value = AppSetting::get($key);

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Warum der Coach-Chat dem Athleten gerade nicht antwortet — oder null.
     * Dieselben Grenzen wie {@see isRateLimited()}, aber mit Grund, damit
     * Admin und Athlet sehen, welche Grenze greift.
     */
    public function chatBlockReason(): ?string
    {
        if ($reason = $this->blockReason('coach_chat')) return $reason;

        if (! $this->userId) return null;
        $limit = User::whereKey($this->userId)->value('ai_daily_limit') ?? 20;
        if (AiLog::todayCountForUser($this->userId) >= $limit) {
            return sprintf('Anzahl der Anfragen erreicht (%d)', $limit);
        }

        return null;
    }

    public function todayUsage(): array
    {
        if (!$this->userId) return ['used' => 0, 'limit' => 20];
        $user  = User::find($this->userId);
        $limit = $user?->ai_daily_limit ?? 20;
        return ['used' => AiLog::todayCountForUser($this->userId), 'limit' => $limit];
    }

    /**
     * Shared coaching stance injected into every coaching-text prompt (chat, daily
     * message, weekly review, race messages, plan generation). Makes the coach
     * ambitious and honest instead of merely reassuring: it takes the athlete's
     * goal seriously, warns clearly when the goal is at risk, and pushes the
     * athlete to aim higher when the data shows they are ahead — while staying
     * supportive and fair, never demeaning.
     */
    protected const COACHING_PHILOSOPHY =
        'Coaching-Grundhaltung: Sei ehrgeizig, ehrlich und anspornend. Nimm das Ziel des Athleten ernst und arbeite zielgerichtet darauf hin. '
        . 'Zeigen Daten/Fortschritt, dass das Ziel beim aktuellen Training gefährdet ist, benenne das klar und respektvoll und sag konkret, was sich ändern muss (mehr Umfang, Tempoeinheiten nicht auslassen o.Ä.). '
        . 'Ist der Athlet besser als sein Ziel, ermutige ihn ausdrücklich, sich ein ehrgeizigeres Ziel zu setzen. '
        . 'Motiviere, fordere und spornt an – bleib dabei immer unterstützend, fair und respektvoll, niemals abwertend oder entmutigend.';

    public function systemPrompt(string $base): string
    {
        $philosophy = self::COACHING_PHILOSOPHY;
        if ($this->coachPersonality) {
            return $this->coachPersonality . ' ' . $philosophy . ' ' . $base;
        }
        return $philosophy . ' ' . $base;
    }

    /**
     * Central OpenAI HTTP call with automatic AiLog entry.
     * Returns content string from choices[0].message.content, or null on failure.
     *
     * `$background` heisst: niemand wartet auf die Antwort (Plan, Reviews,
     * Schwellenpace). Dann geht der Aufruf ueber Flex — dasselbe Modell zum
     * halben Preis, nur langsamer. Ein Aufruf, auf den ein Athlet im Browser
     * wartet, bleibt auf Standard.
     */
    public function chat(
        string  $callType,
        array   $messages,
        float   $temperature,
        int     $maxTokens,
        int     $timeout    = 30,
        ?string $model      = null,
        bool    $background = false,
    ): ?string {
        $model = $model ?? $this->model;

        $this->lastLogId = null;

        $userContent = '';
        foreach (array_reverse($messages) as $m) {
            if ($m['role'] === 'user') { $userContent = self::textOf($m['content']); break; }
        }

        if ($blocked = $this->blockReason($callType)) {
            $this->logSkipped($callType, $model, $blocked);

            return null;
        }

        $startMs = (int) round(microtime(true) * 1000);

        try {
            $response = $this->send([
                'model'                 => $model,
                'messages'              => $messages,
                'max_completion_tokens' => $maxTokens,
            ], $timeout, $background);

            $durationMs   = (int) round(microtime(true) * 1000) - $startMs;
            $body         = $response->json() ?? [];
            $content      = data_get($body, 'choices.0.message.content', '');
            $finishReason = data_get($body, 'choices.0.finish_reason');

            // A 200 response can still be unusable: a reasoning model may burn the
            // entire max_completion_tokens budget on internal reasoning and return
            // empty content (finish_reason "length"). Treat that as a failure so it
            // shows up in the AI log instead of a misleading "success".
            $failed          = $response->failed();
            $emptyCompletion = ! $failed && trim((string) $content) === '';

            $this->lastLogId = AiLog::create([
                'user_id'          => $this->userId,
                'call_type'        => $callType,
                'model'            => $model,
                ...$this->usage($body, $model),
                'duration_ms'      => $durationMs,
                'prompt_preview'   => mb_substr($userContent, 0, 500),
                'response_preview' => mb_substr($content, 0, 500),
                'full_prompt'      => $userContent,
                'full_response'    => $content,
                'status'           => ($failed || $emptyCompletion) ? 'error' : 'success',
                'error_message'    => match (true) {
                    $failed          => 'HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 500),
                    $emptyCompletion => "Leere Antwort (finish_reason: " . ($finishReason ?? 'unbekannt') . ", completion_tokens: " . (data_get($body, 'usage.completion_tokens', 0)) . ") – Token-Budget vermutlich durch Reasoning erschöpft, max_completion_tokens erhöhen.",
                    default          => null,
                },
            ])->id;

            if ($failed) {
                $this->tripIfQuotaExhausted($response);
                Log::error("OpenAI {$callType} Error", ['status' => $response->status(), 'body' => $response->body()]);
                return null;
            }

            if ($emptyCompletion) {
                Log::warning("OpenAI {$callType} empty completion", ['finish_reason' => $finishReason, 'completion_tokens' => data_get($body, 'usage.completion_tokens', 0)]);
                return null;
            }

            return $content;

        } catch (\Exception $e) {
            $durationMs = (int) round(microtime(true) * 1000) - $startMs;

            AiLog::create([
                'user_id'       => $this->userId,
                'call_type'     => $callType,
                'model'         => $model,
                'duration_ms'   => $durationMs,
                'status'        => 'error',
                'error_message' => $e->getMessage(),
            ]);

            Log::error("OpenAI {$callType} Exception", ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Ein Aufruf mit Werkzeugen.
     *
     * Anders als {@see chat()} liefert er die ganze Antwort zurueck: der
     * Coach-Chat muss zwischen einer Textantwort und einem Werkzeugaufruf
     * unterscheiden und die Schleife selbst weiterdrehen. Vorher baute er
     * sich diesen Aufruf samt Schluessel und Protokolleintrag selbst
     * zusammen — beim Zerlegen waere ihm der Schluessel abhanden gekommen.
     *
     * Kein Flex: hier wartet ein Athlet auf seine Antwort.
     *
     * @return array|null Der dekodierte Antwortkoerper, null bei Fehler.
     */
    /**
     * Fehlercode des letzten {@see chatWithTools()}-Aufrufs (`error.code` von
     * OpenAI, sonst `http_<status>`), null nach Erfolg.
     */
    public ?string $lastErrorCode = null;

    /** Ist der letzte Coach-Aufruf vom Responses-Weg auf Chat Completions zurückgefallen? */
    public bool $lastFellBack = false;

    /** OpenAIs Inhaltsfilter hat den Prompt abgelehnt (HTTP 400, `invalid_prompt`). */
    public const FLAGGED_PROMPT = 'invalid_prompt';

    public function chatWithTools(
        string  $callType,
        array   $messages,
        array   $tools,
        int     $maxTokens = 2500,
        int     $timeout   = 90,
        ?string $model     = null,
        ?string $engine    = null,
    ): ?array {
        $model = $model ?? $this->model;

        $this->lastErrorCode = null;

        if ($blocked = $this->blockReason($callType)) {
            $this->logSkipped($callType, $model, $blocked);

            return null;
        }

        $startMs = (int) round(microtime(true) * 1000);
        $engine  = $engine ?? self::coachEngine();
        if ($engine === 'chat') {
            // Antworten aus dem Responses-Weg tragen `_output`; Chat Completions kennt das Feld nicht.
            $messages = array_map(fn ($m) => array_diff_key($m, ['_output' => true]), $messages);
        }

        $response = $engine === 'responses'
            ? $this->postTo('/responses', $this->responsesPayload($model, $messages, $tools, $maxTokens), $timeout)
            : $this->send([
            'model'                 => $model,
            'messages'              => $messages,
            'max_completion_tokens' => $maxTokens,
            'tools'                 => $tools,
            'tool_choice'           => 'auto',

            // Ohne diese Zeile antwortet gpt-5.6 mit HTTP 400:
            //
            //   "Function tools with reasoning_effort are not supported for
            //    gpt-5.6-sol in /v1/chat/completions. To use function tools,
            //    use /v1/responses or set reasoning_effort to 'none'."
            //
            // Seit 22.11.2026 läuft der Coach über /v1/responses (oben), wo
            // Werkzeuge und Reasoning zusammen gehen. Dieser Zweig ist nur
            // noch der Notausgang (`coach_engine = chat`).
            'reasoning_effort'      => 'none',
        ], $timeout, false);

        $durationMs = (int) round(microtime(true) * 1000) - $startMs;
        $body       = $response->json() ?? [];
        if ($engine === 'responses' && $response->successful()) {
            $body = self::normalizeResponses($body);
        }

        $userContent = '';
        foreach (array_reverse($messages) as $m) {
            if (($m['role'] ?? null) === 'user') { $userContent = (string) $m['content']; break; }
        }

        $this->lastErrorCode = $response->failed()
            ? (string) (data_get($body, 'error.code') ?: 'http_' . $response->status())
            : null;

        AiLog::create([
            'user_id'           => $this->userId,
            'call_type'         => $callType,
            'model'             => $model,
            ...$this->usage($body, $model),
            'duration_ms'       => $durationMs,
            'status'            => $response->failed() ? 'error' : 'success',
            'error_message'     => $response->failed()
                ? 'HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 300)
                : null,
            'prompt_preview'    => mb_substr($userContent, 0, 500),
            // Bei einem Fehler der ganze Aufruf (Systemprompt, Verlauf,
            // Frage): am 22.11.2026 lehnte OpenAI eine harmlose Frage als
            // „invalid_prompt" ab, und im Log stand nur die Frage — was den
            // Filter ausgelöst hatte, ließ sich nicht mehr nachlesen. Nach
            // 30 Tagen leert `ai:prune-logs` die Spalte wie jede andere.
            'full_prompt'       => $response->failed()
                ? json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                : $userContent,
            'full_response'     => $response->failed() ? mb_substr($response->body(), 0, 2000) : $this->toolResponseText($body),
        ]);

        // Lehnt die Responses API die Anfrage ab (Format, Modell, Feld), fällt
        // der Coach einmal auf Chat Completions zurück, statt zu schweigen.
        // Ein Inhaltsfilter oder fehlendes Geld ist kein Formatfehler.
        if ($engine === 'responses' && $response->failed()
            && in_array($response->status(), [400, 404, 422], true)
            && $this->lastErrorCode !== self::FLAGGED_PROMPT
            && ! $this->quotaError($response)) {
            Log::warning('Coach: Responses API abgelehnt, Rückfall auf Chat Completions', [
                'status' => $response->status(), 'code' => $this->lastErrorCode, 'user_id' => $this->userId,
            ]);
            $this->lastFellBack = true;

            return $this->chatWithTools($callType, $messages, $tools, $maxTokens, $timeout, $model, 'chat');
        }

        if ($response->failed()) {
            $this->tripIfQuotaExhausted($response);

            // Ein abgelehnter Prompt ist kein Defekt der App: der Coach-Chat
            // versucht es entschärft noch einmal. Nur ein Warnhinweis, sonst
            // weckt der Sofort-Push die Admins für einen Fehlalarm des Filters.
            $this->lastErrorCode === self::FLAGGED_PROMPT
                ? Log::warning("OpenAI {$callType} Prompt vom Inhaltsfilter abgelehnt", ['status' => $response->status(), 'user_id' => $this->userId])
                : Log::error("OpenAI {$callType} Error", ['status' => $response->status(), 'code' => $this->lastErrorCode]);

            return null;
        }

        return $body;
    }

    /**
     * Was das Modell im Werkzeug-Pfad geantwortet hat — Text UND Aufrufe.
     *
     * Bis 06.11.2026 stand hier nur der Text. Bei einer Antwort, die nur aus
     * Werkzeugaufrufen bestand, war die Zeile leer, und ob das Modell ein
     * Werkzeug aufgerufen hatte, liess sich im AI-Log nicht nachlesen.
     */
    private function toolResponseText(array $body): string
    {
        $message = data_get($body, 'choices.0.message', []);
        $parts   = [];

        if (filled($message['content'] ?? null)) {
            $parts[] = (string) $message['content'];
        }

        foreach ($message['tool_calls'] ?? [] as $call) {
            $parts[] = '[Werkzeug] ' . data_get($call, 'function.name', '?') . ' ' . data_get($call, 'function.arguments', '');
        }

        if ($finish = data_get($body, 'choices.0.finish_reason')) {
            $parts[] = "[finish_reason] {$finish}";
        }

        return implode("\n", $parts);
    }

    /**
     * Welcher Weg der Coach-Chat nimmt: `responses` (Reasoning + Werkzeuge)
     * oder `chat` (Chat Completions ohne Reasoning, Notausgang).
     */
    public static function coachEngine(): string
    {
        $engine = AppSetting::get('coach_engine') ?: config('services.openai.coach_engine', 'responses');

        return $engine === 'chat' ? 'chat' : 'responses';
    }

    /**
     * Die Chat-Nachrichten des Coaches als Eingabe der Responses API.
     *
     * Der Coach-Chat führt seinen Verlauf weiter im Format von Chat
     * Completions (system/user/assistant/tool). Eine Antwort aus diesem Weg
     * trägt ihre rohen Ausgabe-Elemente unter `_output` — darin steckt das
     * verschlüsselte Reasoning, das beim nächsten Schritt zurück muss, sonst
     * denkt das Modell nach jedem Werkzeug von vorn. `store: false`: OpenAI
     * hebt die Antwort nicht auf.
     */
    private function responsesPayload(string $model, array $messages, array $tools, int $maxTokens): array
    {
        $input        = [];
        $instructions = [];

        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';

            if ($role === 'assistant' && ! empty($m['_output'])) {
                foreach ($m['_output'] as $item) {
                    $input[] = $item;
                }
                continue;
            }

            if ($role === 'assistant' && ! empty($m['tool_calls'])) {
                if (filled($m['content'] ?? null)) {
                    $input[] = ['role' => 'assistant', 'content' => (string) $m['content']];
                }
                foreach ($m['tool_calls'] as $call) {
                    $input[] = [
                        'type'      => 'function_call',
                        'call_id'   => $call['id'],
                        'name'      => data_get($call, 'function.name'),
                        'arguments' => (string) data_get($call, 'function.arguments', '{}'),
                    ];
                }
                continue;
            }

            if ($role === 'tool') {
                $input[] = ['type' => 'function_call_output', 'call_id' => $m['tool_call_id'], 'output' => (string) $m['content']];
                continue;
            }

            // Der erste Systemprompt wird `instructions`; spätere
            // Systemzeilen (Nachhaken) bleiben an ihrer Stelle im Verlauf.
            if ($role === 'system' && $input === []) {
                $instructions[] = (string) $m['content'];
                continue;
            }

            $input[] = ['role' => $role === 'system' ? 'developer' : $role, 'content' => (string) ($m['content'] ?? '')];
        }

        return [
            'model'             => $model,
            'instructions'      => implode("\n\n", $instructions),
            'input'             => $input,
            'tools'             => array_map(fn (array $t) => [
                'type'        => 'function',
                'name'        => data_get($t, 'function.name'),
                'description' => data_get($t, 'function.description', ''),
                'parameters'  => data_get($t, 'function.parameters', ['type' => 'object', 'properties' => new \stdClass]),
            ], $tools),
            'tool_choice'       => 'auto',
            'reasoning'         => ['effort' => (string) config('services.openai.coach_reasoning', 'low')],
            // Reasoning zählt in die Ausgabe — mit 2.500 wie in Chat
            // Completions bliebe für die Antwort zu wenig übrig.
            'max_output_tokens' => max($maxTokens, 6000),
            'store'             => false,
            'include'           => ['reasoning.encrypted_content'],
        ];
    }

    /**
     * Eine Antwort der Responses API in der Form von Chat Completions:
     * `choices.0.message` mit Text und `tool_calls`, `usage` mit
     * prompt/completion. So bleibt die Schleife im Coach-Chat dieselbe.
     */
    public static function normalizeResponses(array $body): array
    {
        $text  = [];
        $calls = [];

        foreach ($body['output'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = [
                    'id'       => $item['call_id'] ?? ($item['id'] ?? 'call'),
                    'type'     => 'function',
                    'function' => ['name' => $item['name'] ?? '', 'arguments' => $item['arguments'] ?? '{}'],
                ];
            }
            if (($item['type'] ?? null) === 'message') {
                foreach ($item['content'] ?? [] as $part) {
                    if (in_array($part['type'] ?? null, ['output_text', 'text'], true)) {
                        $text[] = (string) ($part['text'] ?? '');
                    }
                }
            }
        }

        $message = ['role' => 'assistant', 'content' => $text ? implode("\n", $text) : null];
        if ($calls) {
            $message['tool_calls'] = $calls;
        }
        $message['_output'] = $body['output'] ?? [];

        $usage  = $body['usage'] ?? [];
        $finish = $calls ? 'tool_calls'
            : ((($body['status'] ?? null) === 'incomplete') ? 'length' : 'stop');

        return [
            'id'           => $body['id'] ?? null,
            'service_tier' => $body['service_tier'] ?? null,
            'choices'      => [['message' => $message, 'finish_reason' => $finish]],
            'usage'        => [
                'prompt_tokens'             => (int) ($usage['input_tokens'] ?? 0),
                'completion_tokens'         => (int) ($usage['output_tokens'] ?? 0),
                'total_tokens'              => (int) ($usage['total_tokens'] ?? 0),
                'prompt_tokens_details'     => ['cached_tokens' => (int) data_get($usage, 'input_tokens_details.cached_tokens', 0)],
                'completion_tokens_details' => ['reasoning_tokens' => (int) data_get($usage, 'output_tokens_details.reasoning_tokens', 0)],
            ],
        ];
    }

    /**
     * Eine Sprachnachricht abschreiben (`/v1/audio/transcriptions`).
     *
     * Dieselben Bremsen und dieselbe `ai_logs`-Zeile wie jeder andere
     * Aufruf. Die Datei geht an OpenAI und wird von Zone3 nicht gespeichert;
     * im Protokoll steht nur die Abschrift.
     *
     * @param  int|null  $seconds  Länge laut Telegram — für die Kosten, falls
     *                             die Antwort keine Token nennt
     */
    public function transcribe(string $audio, string $filename, ?int $seconds = null, string $callType = 'voice_transcription'): ?string
    {
        $model = $this->modelTranscribe;

        if ($blocked = $this->blockReason($callType)) {
            $this->logSkipped($callType, $model, $blocked);

            return null;
        }

        $startMs = (int) round(microtime(true) * 1000);

        try {
            $response = Http::withHeaders(['Authorization' => 'Bearer ' . $this->apiKey])
                ->timeout(60)
                ->attach('file', $audio, $filename)
                ->post($this->baseUrl . '/audio/transcriptions', [
                    'model'           => $model,
                    'language'        => 'de',
                    'response_format' => 'json',
                ]);

            $body = $response->json() ?? [];
            $text = trim((string) ($body['text'] ?? ''));

            // gpt-4o-*-transcribe rechnet in Token, whisper-1 in Sekunden.
            $usage  = $body['usage'] ?? [];
            $in     = (int) ($usage['input_tokens'] ?? 0);
            $out    = (int) ($usage['output_tokens'] ?? 0);
            $billed = ($usage['type'] ?? null) === 'duration' ? (int) ($usage['seconds'] ?? $seconds) : $seconds;

            AiLog::create([
                'user_id'           => $this->userId,
                'call_type'         => $callType,
                'model'             => $model,
                'prompt_tokens'     => $in,
                'completion_tokens' => $out,
                'total_tokens'      => (int) ($usage['total_tokens'] ?? $in + $out),
                'cost_eur'          => ($in + $out) > 0
                    ? AiLog::calculateCost($model, $in, $out)
                    : AiLog::transcriptionCost($model, (int) $billed),
                'duration_ms'       => (int) round(microtime(true) * 1000) - $startMs,
                'prompt_preview'    => '[Sprachnachricht' . ($seconds ? ", {$seconds} s" : '') . ']',
                'full_prompt'       => '[Sprachnachricht' . ($seconds ? ", {$seconds} s" : '') . ']',
                'response_preview'  => mb_substr($text, 0, 500),
                'full_response'     => $text,
                'status'            => $response->failed() || $text === '' ? 'error' : 'success',
                'error_message'     => $response->failed()
                    ? 'HTTP ' . $response->status() . ': ' . mb_substr($response->body(), 0, 500)
                    : ($text === '' ? 'Leere Abschrift' : null),
            ]);

            if ($response->failed()) {
                $this->tripIfQuotaExhausted($response);
                Log::error("OpenAI {$callType} Error", ['status' => $response->status()]);

                return null;
            }

            return $text !== '' ? $text : null;
        } catch (\Exception $e) {
            AiLog::create([
                'user_id'       => $this->userId,
                'call_type'     => $callType,
                'model'         => $model,
                'duration_ms'   => (int) round(microtime(true) * 1000) - $startMs,
                'status'        => 'error',
                'error_message' => $e->getMessage(),
            ]);

            Log::error("OpenAI {$callType} Exception", ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Der Text einer Nachricht, auch wenn sie aus Teilen besteht (Text + Bild).
     * Ein Bild steht im Protokoll als `[Bild]` — die Datei gehört nicht in
     * `ai_logs`.
     */
    private static function textOf(mixed $content): string
    {
        if (! is_array($content)) {
            return (string) $content;
        }

        return collect($content)->map(fn ($part) => match ($part['type'] ?? null) {
            'text'      => (string) ($part['text'] ?? ''),
            'image_url' => '[Bild]',
            default     => '',
        })->filter()->implode("\n");
    }

    // ── Transport, Kosten, Bremsen ──────────────────────────────────────

    /**
     * Den Request abschicken — ueber Flex, wenn er im Hintergrund laeuft.
     *
     * Flex kann zweierlei: laenger brauchen, oder mit 429 „Resource
     * Unavailable" ablehnen, wenn OpenAI gerade keine Kapazitaet hat. In
     * beiden Faellen folgt genau ein Versuch auf Standard. Ein 429 wegen
     * leerem Guthaben ist davon ausgenommen — der scheitert auf Standard
     * genauso und loest stattdessen die Notbremse aus.
     */
    private function send(array $payload, int $timeout, bool $background): Response
    {
        if ($background && config('services.openai.flex', true)) {
            try {
                $response = $this->post($payload + ['service_tier' => 'flex'], $timeout * self::FLEX_TIMEOUT_FACTOR);

                if (! ($response->status() === 429 && ! $this->quotaError($response))) {
                    return $response;
                }

                Log::info('OpenAI Flex nicht verfuegbar, Rueckfall auf Standard', [
                    'model' => $payload['model'] ?? null,
                    'body'  => mb_substr($response->body(), 0, 300),
                ]);
            } catch (ConnectionException $e) {
                Log::info('OpenAI Flex Zeitlimit, Rueckfall auf Standard', [
                    'model' => $payload['model'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->post($payload, $timeout);
    }

    private function post(array $payload, int $timeout): Response
    {
        return $this->postTo('/chat/completions', $payload, $timeout);
    }

    private function postTo(string $path, array $payload, int $timeout): Response
    {
        return Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
        ])->timeout($timeout)->post($this->baseUrl . $path, $payload);
    }

    /**
     * Token, Kosten und Tarif aus der Antwort — fuer die `ai_logs`-Zeile.
     *
     * Gecachte Eingabe-Token und Reasoning-Token stehen in eigenen Spalten:
     * erstere kosten ein Zehntel, letztere werden als Ausgabe bezahlt und
     * sind beim Plan der groesste Posten. Ohne sie laesst sich keine
     * Sparmassnahme nachmessen.
     */
    private function usage(array $body, string $model): array
    {
        $usage     = $body['usage'] ?? [];
        $prompt    = (int) ($usage['prompt_tokens']     ?? 0);
        $completion= (int) ($usage['completion_tokens'] ?? 0);
        $cached    = (int) data_get($usage, 'prompt_tokens_details.cached_tokens', 0);
        $reasoning = (int) data_get($usage, 'completion_tokens_details.reasoning_tokens', 0);
        $tier      = $body['service_tier'] ?? null;

        return [
            'prompt_tokens'     => $prompt,
            'completion_tokens' => $completion,
            'total_tokens'      => (int) ($usage['total_tokens'] ?? ($prompt + $completion)),
            'cached_tokens'     => $cached,
            'reasoning_tokens'  => $reasoning,
            'service_tier'      => is_string($tier) ? $tier : null,
            'cost_eur'          => AiLog::calculateCost($model, $prompt, $completion, $cached, $tier === 'flex'),
        ];
    }

    /** Ein 429, hinter dem kein Engpass steht, sondern kein Geld. */
    private function quotaError(Response $response): ?string
    {
        if ($response->status() !== 429) {
            return null;
        }

        $code = (string) (data_get($response->json(), 'error.code') ?? data_get($response->json(), 'error.type') ?? '');

        return str_contains($code, 'insufficient_quota') || str_contains($code, 'spend_limit')
            ? $code
            : null;
    }

    /**
     * Die Notbremse ziehen, wenn OpenAI kein Geld mehr sieht.
     *
     * Beim ersten Mal bekommen die Admins eine Push-Nachricht: ab hier steht
     * jede KI-Funktion still, und das soll man nicht erst am naechsten Morgen
     * im Waechter lesen.
     */
    private function tripIfQuotaExhausted(Response $response): void
    {
        $code = $this->quotaError($response);
        if ($code === null) {
            return;
        }

        $first = Cache::add(self::BLOCK_KEY, "OpenAI meldet {$code}", now()->addMinutes(self::BLOCK_MINUTES));

        Log::error('OpenAI: Guthaben oder Ausgabenlimit erschoepft, KI-Aufrufe pausiert', [
            'code'    => $code,
            'minutes' => self::BLOCK_MINUTES,
        ]);

        if (! $first) {
            return;
        }

        try {
            $push = app(WebPushService::class);
            foreach (User::where('is_admin', true)->get() as $admin) {
                $push->sendToUser(
                    $admin,
                    'Zone3: OpenAI gestoppt',
                    "OpenAI meldet {$code}. Alle KI-Aufrufe pausieren " . self::BLOCK_MINUTES . ' Minuten. Guthaben pruefen.',
                    '/admin/ai-logs',
                );
            }
        } catch (\Throwable $e) {
            Log::warning('OpenAI-Notbremse: Admins nicht benachrichtigt', ['error' => $e->getMessage()]);
        }
    }

    /** Ein Aufruf, der wegen einer Bremse nicht stattfand — sichtbar im AI-Log. */
    private function logSkipped(string $callType, string $model, string $reason): void
    {
        AiLog::create([
            'user_id'       => $this->userId,
            'call_type'     => $callType,
            'model'         => $model,
            'status'        => 'skipped',
            'error_message' => $reason,
        ]);

        Log::warning("OpenAI {$callType} uebersprungen", ['reason' => $reason, 'user_id' => $this->userId]);

        $this->notifyBudgetReached($reason);
    }

    /**
     * Ist das Tagesbudget des Athleten voll, erfährt er es — einmal am Tag,
     * über Telegram, sonst Push (Jan, 22.11.2026). Sonst blieben Review,
     * Vorschlag und Coach-Antwort still aus, und niemand wüsste, warum.
     */
    private function notifyBudgetReached(string $reason): void
    {
        if (! $this->userId || ! str_starts_with($reason, self::USER_BUDGET_REASON)) {
            return;
        }
        if (! Cache::add('openai:budget-notified:' . $this->userId . ':' . now()->toDateString(), true, now()->endOfDay())) {
            return;
        }

        try {
            $user = User::find($this->userId);
            if (! $user) return;

            $budget = number_format($this->userBudgetEur(), 2, ',', '.');
            app(\App\Services\Admin\AdminPushService::class)->notify(
                $user,
                'KI-Budget für heute aufgebraucht',
                "Dein Tagesbudget für den Coach ({$budget} €) ist erreicht. Antworten, Reviews und Vorschläge pausieren bis morgen früh. Dein Plan läuft weiter.",
                '/dashboard',
            );
        } catch (\Throwable $e) {
            Log::warning('KI-Budget: Athlet nicht benachrichtigt', ['user_id' => $this->userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Ein JSON-Objekt aus der Antwort ziehen.
     *
     * Reasoning-Modelle stellen der Antwort gern einen Satz voran, obwohl der
     * Prompt reines JSON verlangt. Diese beiden Helfer standen deshalb als
     * `preg_match('/\{.*\}/s', ...)` zwanzigmal im alten Dienst.
     *
     * **Die eine Lesestelle** (seit 04.12.2026): wer eine Modellantwort als
     * JSON liest, liest sie hier. Lässt sich eine Antwort nicht lesen, steht
     * das am Aufruf im KI-Log ({@see noteUnreadable()}) — vorher nur als
     * Warnung in einer Logdatei, die jeder Deploy leert.
     *
     * Bewusst keine „Structured Outputs" (`response_format`): in den
     * gespeicherten Antworten der letzten 30 Tage waren 72 von 72 sauberes
     * JSON (Plan 43, Review 25, Vorschläge 4). Ein neues Antwortformat ließe
     * sich ohne echten Aufruf nicht prüfen und träfe zuerst den Plan.
     */
    public function jsonObject(?string $text): ?array
    {
        return $this->decoded($text, '/\{.*\}/s');
    }

    /** Dasselbe fuer ein JSON-Array. */
    public function jsonArray(?string $text): ?array
    {
        return $this->decoded($text, '/\[.*\]/s');
    }

    private function decoded(?string $text, string $pattern): ?array
    {
        if (! $text) {
            return null;
        }

        $data = preg_match($pattern, $text, $m) ? json_decode($m[0], true) : null;

        if (is_array($data)) {
            return $data;
        }

        $this->noteUnreadable();

        return null;
    }

    /**
     * Die letzte Antwort dieses Clients ließ sich nicht lesen: der Aufruf
     * steht dann als Fehler im KI-Log statt als Erfolg. Kosten und Token
     * bleiben — bezahlt ist er trotzdem.
     */
    private function noteUnreadable(): void
    {
        if ($this->lastLogId === null) {
            return;
        }

        AiLog::whereKey($this->lastLogId)->where('status', 'success')->update([
            'status'        => 'error',
            'error_message' => self::UNREADABLE,
        ]);

        $this->lastLogId = null;
    }
}
