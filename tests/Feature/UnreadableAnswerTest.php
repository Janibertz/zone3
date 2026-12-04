<?php

namespace Tests\Feature;

use App\Models\AiLog;
use App\Services\AI\OpenAIClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Eine Modellantwort wird an einer Stelle als JSON gelesen, und was sich
 * nicht lesen lässt, steht am Aufruf im KI-Log (Paket 3 der Plattform-Analyse,
 * 04.12.2026). Vorher stand es nur als Warnung in einer Logdatei, die jeder
 * Deploy leert — ob es je vorkam, ließ sich nicht sagen.
 */
class UnreadableAnswerTest extends TestCase
{
    use RefreshDatabase;

    private function client(): OpenAIClient
    {
        config(['services.openai.api_key' => 'test-key']);

        return app(OpenAIClient::class);
    }

    private function answer(string ...$contents): void
    {
        $sequence = Http::sequence();

        foreach ($contents as $content) {
            $sequence->push([
                'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
                'usage'   => ['prompt_tokens' => 1000, 'completion_tokens' => 200, 'total_tokens' => 1200],
            ], 200);
        }

        Http::fake(['api.openai.com/*' => $sequence]);
    }

    private function ask(OpenAIClient $client, string $type = 'adjust_session'): ?string
    {
        return $client->chat($type, [['role' => 'user', 'content' => 'Frage']], 0.2, 1000);
    }

    public function test_json_behind_a_sentence_and_in_a_code_fence_is_read(): void
    {
        $this->answer("Hier ist die Antwort:\n```json\n{\"type\": \"easy_run\", \"zone\": 2}\n```");

        $client = $this->client();
        $data   = $client->jsonObject($this->ask($client));

        $this->assertSame(['type' => 'easy_run', 'zone' => 2], $data);
        $this->assertSame('success', AiLog::sole()->status);
    }

    public function test_an_answer_without_json_is_an_error_in_the_log(): void
    {
        $this->answer('Dazu kann ich leider nichts sagen.');

        $client = $this->client();

        $this->assertNull($client->jsonObject($this->ask($client)));

        $log = AiLog::sole();
        $this->assertSame('error', $log->status);
        $this->assertSame(OpenAIClient::UNREADABLE, $log->error_message);
        // Bezahlt ist der Aufruf trotzdem.
        $this->assertSame(1200, $log->total_tokens);
        $this->assertSame('Dazu kann ich leider nichts sagen.', $log->full_response);
    }

    public function test_a_broken_array_is_an_error_in_the_log(): void
    {
        $this->answer('[{"date": "2026-12-07", "type": "easy_run"}, {"date": ');

        $client = $this->client();

        $this->assertNull($client->jsonArray($this->ask($client, 'event_plan')));
        $this->assertSame('error', AiLog::sole()->status);
    }

    public function test_only_the_unreadable_call_is_marked(): void
    {
        $this->answer('{"ok": true}', 'kein JSON', '{"ok": true}');

        $client = $this->client();

        $this->assertNotNull($client->jsonObject($this->ask($client)));
        $this->assertNull($client->jsonObject($this->ask($client)));
        $this->assertNotNull($client->jsonObject($this->ask($client)));

        $this->assertSame(['success', 'error', 'success'], AiLog::orderBy('id')->pluck('status')->all());
    }

    /** Ohne Aufruf davor (Budget voll, Notbremse) gibt es nichts zu markieren. */
    public function test_no_answer_marks_nothing(): void
    {
        $this->answer('{"ok": true}');

        $client = $this->client();
        $this->ask($client);

        $this->assertNull($client->jsonObject(null));
        $this->assertSame('success', AiLog::sole()->status);
    }

    /**
     * Wer eine Modellantwort liest, liest sie über den Client. Die
     * Werkzeug-Argumente im Coach-Chat sind kein Antworttext und bleiben.
     */
    public function test_no_service_decodes_a_model_answer_on_its_own(): void
    {
        $own = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace(app_path() . '/', '', $file->getPathname());
            if (in_array($path, ['Services/AI/OpenAIClient.php', 'Services/AI/CoachChatService.php'], true)) {
                continue;
            }

            $code = file_get_contents($file->getPathname());
            if (str_contains($code, '->chat(') && str_contains($code, 'json_decode(')) {
                $own[] = $path;
            }
        }

        $this->assertSame([], $own, 'Diese Dateien rufen das Modell und lesen JSON selbst — über OpenAIClient::jsonObject()/jsonArray() lesen.');
    }
}
