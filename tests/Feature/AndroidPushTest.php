<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\FcmClient;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Android-App: Push über Firebase Cloud Messaging (kind = fcm) und App Links
 * (assetlinks.json, Zwischenseite /tagesform).
 */
class AndroidPushTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'dQw4w9WgXcQ:APA91bH-Example_Token-ABCdef0123456789xyzXYZ';

    private string $account;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);

        $this->account = json_encode([
            'type'         => 'service_account',
            'project_id'   => 'zone3-test',
            'client_email' => 'push@zone3-test.iam.gserviceaccount.com',
            'private_key'  => $pem,
            'token_uri'    => 'https://oauth2.googleapis.com/token',
        ]);

        config(['services.fcm.service_account' => $this->account]);
        Cache::flush();
    }

    public function test_the_android_app_stores_its_firebase_token(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('push.native'), ['token' => self::TOKEN, 'platform' => 'android'])
            ->assertOk();

        $sub = PushSubscription::sole();
        $this->assertSame(PushSubscription::KIND_FCM, $sub->kind);
        // Firebase-Tokens unterscheiden Groß und Klein.
        $this->assertSame(self::TOKEN, $sub->endpoint);
        $this->assertTrue($user->fresh()->push_notifications_enabled);
    }

    public function test_an_ios_build_without_platform_still_stores_apns(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('push.native'), ['token' => 'ABCDEF0123'])
            ->assertOk();

        $this->assertSame(PushSubscription::KIND_APNS, PushSubscription::sole()->kind);
    }

    public function test_an_android_token_with_foreign_characters_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('push.native'), ['token' => 'https://evil.example/push?x=1', 'platform' => 'android'])
            ->assertUnprocessable();
    }

    public function test_a_push_reaches_the_android_app_through_firebase(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]),
            'fcm.googleapis.com/*'        => Http::response(['name' => 'projects/zone3-test/messages/1']),
        ]);

        $user = User::factory()->create();
        PushSubscription::create(['user_id' => $user->id, 'kind' => 'fcm', 'endpoint' => self::TOKEN]);

        app(WebPushService::class)->sendToUser($user, 'Deine Woche steht', 'Sieben Einheiten', '/plan');

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'oauth2.googleapis.com')) {
                return false;
            }
            [$header, $claims] = explode('.', $request['assertion']);
            $claims = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);

            return $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
                && json_decode(base64_decode(strtr($header, '-_', '+/')), true)['alg'] === 'RS256'
                && $claims['iss'] === 'push@zone3-test.iam.gserviceaccount.com'
                && $claims['scope'] === 'https://www.googleapis.com/auth/firebase.messaging';
        });

        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://fcm.googleapis.com/v1/projects/zone3-test/messages:send'
            && $request->header('Authorization')[0] === 'Bearer ya29.test'
            && $request['message']['token'] === self::TOKEN
            && $request['message']['notification']['title'] === 'Deine Woche steht'
            && $request['message']['data']['url'] === '/plan'
            && $request['message']['android']['notification']['channel_id'] === FcmClient::CHANNEL);

        $this->assertSame(1, PushSubscription::count());
    }

    public function test_a_token_firebase_no_longer_knows_is_removed(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*'        => Http::response(['error' => [
                'code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
            ]], 404),
        ]);

        $user = User::factory()->create();
        PushSubscription::create(['user_id' => $user->id, 'kind' => 'fcm', 'endpoint' => self::TOKEN]);

        app(WebPushService::class)->sendToUser($user, 'Titel', 'Text');

        $this->assertSame(0, PushSubscription::count());
    }

    public function test_any_other_rejection_keeps_the_token(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*'        => Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503),
        ]);

        $user = User::factory()->create();
        PushSubscription::create(['user_id' => $user->id, 'kind' => 'fcm', 'endpoint' => self::TOKEN]);

        app(WebPushService::class)->sendToUser($user, 'Titel', 'Text');

        $this->assertSame(1, PushSubscription::count());
    }

    public function test_without_a_service_account_nothing_goes_out(): void
    {
        config(['services.fcm.service_account' => null]);
        Http::fake();

        $user = User::factory()->create();
        PushSubscription::create(['user_id' => $user->id, 'kind' => 'fcm', 'endpoint' => self::TOKEN]);

        app(WebPushService::class)->sendToUser($user, 'Titel', 'Text');

        Http::assertNothingSent();
        $this->assertSame(1, PushSubscription::count());
    }

    public function test_the_service_account_survives_coolify_formatting(): void
    {
        $client = app(FcmClient::class);

        // Base64-kodiert
        config(['services.fcm.service_account' => base64_encode($this->account)]);
        $this->assertSame('zone3-test', $client->account()['project_id']);

        // \n im Schlüssel zu echten Umbrüchen geworden, in Anführungszeichen
        config(['services.fcm.service_account' => '"' . str_replace('\n', "\n", $this->account) . '"']);
        $this->assertSame('zone3-test', $client->account()['project_id']);
        $this->assertNotFalse(openssl_pkey_get_private($client->account()['private_key']));

        config(['services.fcm.service_account' => '{"kein": "dienstkonto"}']);
        $this->assertNull($client->account());
    }

    public function test_assetlinks_names_the_signing_key(): void
    {
        $print = implode(':', array_fill(0, 32, 'AB'));
        config(['services.android.cert_sha256' => strtolower($print) . ', kein-fingerabdruck']);

        $this->getJson('/.well-known/assetlinks.json')
            ->assertOk()
            ->assertExactJson([[
                'relation' => ['delegate_permission/common.handle_all_urls'],
                'target'   => [
                    'namespace'                => 'android_app',
                    'package_name'             => 'run.zone3.app',
                    'sha256_cert_fingerprints' => [$print],
                ],
            ]]);
    }

    public function test_assetlinks_is_empty_without_a_fingerprint(): void
    {
        config(['services.android.cert_sha256' => '']);

        $this->getJson('/.well-known/assetlinks.json')->assertOk()->assertExactJson([]);
    }

    public function test_the_tagesform_link_offers_the_android_app(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36')
            ->get('/tagesform')
            ->assertOk()
            ->assertSee('intent://tagesform#Intent;scheme=zone3;package=run.zone3.app', false);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0')
            ->get('/tagesform')
            ->assertRedirect('/dashboard?tagesform=1');
    }
}
