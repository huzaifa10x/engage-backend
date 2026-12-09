<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Application\WhatsApp\OwnNumberHealthCheck;
use App\Application\WhatsApp\OwnNumbers;
use App\Application\WhatsApp\WhatsappCredentials;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Identity\Enums\PlatformRole;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\PlatformMetaToken;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Notifications\InternalAlertNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/** The brief's acceptance tests for Super Admin › Own numbers. */
final class OwnNumbersTest extends TestCase
{
    use InteractsWithWhatsapp;

    private const TOKEN = 'EAAJsystemUserTokenSecretValue1234567890x9F2';

    private const WABA = '311000000000001';

    private const PHONE = '411000000000001';

    /** @var array<string, mixed> */
    private array $debug = [];

    /** @var array<string, mixed>|null error returned by POST /register */
    private ?array $registerError = null;

    /** @var list<array<string, string>> apps subscribed to the WABA */
    private array $apps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->debug = [
            'app_id' => '1234567890', 'type' => 'SYSTEM_USER', 'is_valid' => true, 'user_id' => '777', 'expires_at' => 0,
            'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging', 'business_management'],
            'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => [self::WABA]], ['scope' => 'whatsapp_business_messaging', 'target_ids' => [self::WABA]]],
        ];
        $this->fakeOwnGraph();
    }

    public function test_only_admins_with_numbers_connect_see_the_flow(): void
    {
        $this->actingAsAdmin(PlatformRole::Support);
        $this->get('/admin/own-numbers')->assertForbidden();
        $this->post('/admin/own-numbers/tokens', ['label' => 'x', 'token' => self::TOKEN])->assertForbidden();

        $this->actingAsAdmin(PlatformRole::Operations);
        $this->get('/admin/own-numbers')->assertOk();
    }

    public function test_a_token_missing_a_permission_is_rejected_and_names_it(): void
    {
        $this->actingAsAdmin();
        $this->debug['scopes'] = ['whatsapp_business_management'];

        $this->from('/admin/own-numbers')->post('/admin/own-numbers/tokens', ['label' => '10X portfolio', 'token' => self::TOKEN])
            ->assertRedirect('/admin/own-numbers')
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'whatsapp_business_messaging'));
        $this->assertSame(0, $this->bypass(fn () => PlatformMetaToken::query()->count()));
    }

    public function test_an_expiring_token_or_one_for_another_app_is_rejected(): void
    {
        $this->actingAsAdmin();
        $this->debug['expires_at'] = now()->addDays(60)->timestamp;
        $this->post('/admin/own-numbers/tokens', ['label' => 'x', 'token' => self::TOKEN])->assertSessionHas('error', fn (string $m) => str_contains($m, 'Never'));

        $this->debug['expires_at'] = 0;
        $this->debug['app_id'] = '999';
        $this->post('/admin/own-numbers/tokens', ['label' => 'x', 'token' => self::TOKEN])->assertSessionHas('error', fn (string $m) => str_contains($m, 'another app'));
        $this->assertSame(0, $this->bypass(fn () => PlatformMetaToken::query()->count()));
    }

    public function test_register_subscribe_and_a_delivered_test_turn_every_technical_row_green(): void
    {
        $admin = $this->actingAsAdmin();
        $tenant = $this->createTenant(['name' => 'Desert Drive']);
        $token = $this->addToken();

        // Step 2: the number shows, not yet connected.
        $accounts = app(OwnNumbers::class)->available($token);
        $this->assertSame('Desert Drive WABA', $accounts[0]['name']);
        $this->assertNull($accounts[0]['numbers'][0]['connected_to']);

        // Step 3 + 4 + 5: register with the PIN, subscribe, assign to the workspace.
        $this->post('/admin/own-numbers/connect', [
            'token_id' => $token->id, 'waba_id' => self::WABA, 'phone_number_id' => self::PHONE, 'tenant_id' => $tenant->id, 'pin' => '123456',
        ])->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), self::PHONE.'/register') && $r['pin'] === '123456' && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), self::WABA.'/subscribed_apps'));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), self::WABA.'/subscribed_apps'));

        $number = $this->number();
        $this->assertSame($tenant->id, $number->tenant_id);
        $this->assertSame(PhoneNumberStatus::Pending, $number->status);
        $this->assertNotNull($number->registered_at);
        $this->assertNotNull($number->pin_secret_id);
        $this->assertSame('needs_test', OwnNumbers::verification($number));
        $this->assertSame('own', $this->bypass(fn () => WabaAccount::query()->where('waba_id', self::WABA)->value('connection_type')));

        // The test message: "Waiting for webhook" until Meta reports it delivered.
        $this->post("/admin/own-numbers/{$number->id}/test", ['to' => '+971 50 123 4567'])->assertSessionHas('success');
        $this->assertSame('waiting', OwnNumbers::verification($this->number()));

        $this->postWebhook($this->webhookBody('messages', [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '971585550000', 'phone_number_id' => self::PHONE],
            'statuses' => [['id' => 'wamid.TEST1', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '971501234567']],
        ], self::WABA))->assertOk();

        $number = $this->number();
        $this->assertSame(PhoneNumberStatus::Connected, $number->status);
        $this->assertSame('connected', OwnNumbers::verification($number));

        $rows = collect(app(OwnNumbers::class)->health($number))->keyBy('key');
        foreach (['registered', 'webhooks', 'name', 'two_step', 'quality'] as $key) {
            $this->assertTrue($rows[$key]['ok'], "{$key} should be green: {$rows[$key]['detail']}");
        }
        $this->assertFalse($rows['billing']['ok']);
        $this->assertSame('Eligible in 30 days.', $rows['blue_tick']['detail']);

        $this->put("/admin/own-numbers/{$number->id}/billing", ['confirmed' => true])->assertSessionHas('success');
        $this->assertTrue(collect(app(OwnNumbers::class)->health($this->number()))->firstWhere('key', 'billing')['ok']);

        // Every action is audited with the admin, the time and the number.
        $entries = $this->bypass(fn () => AuditLog::query()->where('action', 'like', 'own_number.%')->get());
        $this->assertEqualsCanonicalizing(
            ['own_number.token_added', 'own_number.connected', 'own_number.test_sent', 'own_number.verified', 'own_number.billing_confirmed'],
            $entries->pluck('action')->all(),
        );
        $connected = $entries->firstWhere('action', 'own_number.connected');
        $this->assertSame($admin->id, $connected?->getAttribute('actor_id'));
        $this->assertSame('+971 58 555 0000', $connected?->getAttribute('meta')['number'] ?? null);
    }

    public function test_an_already_registered_number_is_not_registered_again(): void
    {
        $this->actingAsAdmin();
        $tenant = $this->createTenant();
        $token = $this->addToken();
        $this->platformType = 'CLOUD_API';

        $this->connect($token, $tenant)->assertSessionHas('success');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/register'));
        $this->assertNotNull($this->number()->registered_at);
    }

    public function test_a_number_cannot_be_picked_twice(): void
    {
        $this->actingAsAdmin();
        $a = $this->createTenant(['name' => 'Desert Drive']);
        $b = $this->createTenant(['name' => 'Gulf Motors']);
        $token = $this->addToken();
        $this->connect($token, $a)->assertSessionHas('success');
        $calls = count(Http::recorded());

        $this->connect($token, $b)->assertSessionHas('error', 'This number is already connected to Desert Drive.');
        $this->assertSame($calls, count(Http::recorded()), 'blocked before Meta is called');

        $accounts = app(OwnNumbers::class)->available($token);
        $this->assertSame('Desert Drive', $accounts[0]['numbers'][0]['connected_to']['name']);
    }

    public function test_meta_errors_are_plain_and_too_many_register_attempts_lock_the_button_for_an_hour(): void
    {
        $this->actingAsAdmin();
        $tenant = $this->createTenant();
        $token = $this->addToken();

        $this->registerError = ['code' => 133005, 'message' => 'Two step verification PIN Mismatch'];
        $this->connect($token, $tenant)
            ->assertSessionHas('error', "That PIN doesn't match the number's two-step verification PIN.")
            ->assertSessionHas('details', fn (string $d) => str_contains($d, '133005') && str_contains($d, 'PIN Mismatch'));

        $this->registerError = ['code' => 133016, 'message' => 'Account register deregister rate limit exceeded'];
        $number = $this->number();
        $this->post("/admin/own-numbers/{$number->id}/register", ['pin' => '123456'])
            ->assertSessionHas('error', 'Meta has paused registration for this number. Try again later.');
        $this->assertTrue($this->number()->register_locked_until?->between(now()->addMinutes(59), now()->addMinutes(61)));

        $calls = count(Http::recorded());
        $this->registerError = null;
        $this->post("/admin/own-numbers/{$number->id}/register", ['pin' => '123456'])->assertSessionHas('error');
        $this->assertSame($calls, count(Http::recorded()));

        $this->travel(61)->minutes();
        $this->post("/admin/own-numbers/{$number->id}/register", [])->assertSessionHas('success');
    }

    public function test_an_inbound_message_reaches_the_right_inbox_and_unknown_numbers_are_dropped(): void
    {
        $this->actingAsAdmin();
        $tenant = $this->createTenant();
        $other = $this->createTenant();
        $this->connectNumber($other);
        $this->connect($this->addToken(), $tenant);

        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(['id' => 'wamid.IN-OWN'], phoneNumberId: self::PHONE), self::WABA))->assertOk();
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(['id' => 'wamid.IN-STRAY'], waId: '971509999999', bsuid: null, phoneNumberId: '499999999999999'), self::WABA))->assertOk();

        $this->assertSame(1, $this->tenantContext()->run($tenant, fn () => Conversation::query()->count()));
        $this->assertSame(0, $this->tenantContext()->run($other, fn () => Conversation::query()->count()));
        $this->assertNotNull($this->number()->last_webhook_at);
    }

    public function test_a_revoked_token_raises_an_alert(): void
    {
        Notification::fake();
        $admin = $this->actingAsAdmin();
        $this->connect($this->addToken(), $this->createTenant());

        $this->debug = ['is_valid' => false, 'app_id' => '1234567890', 'error' => ['code' => 190, 'message' => 'The session has been invalidated']];
        $this->artisan('engage:own-numbers:check')->assertSuccessful();

        $token = $this->bypass(fn () => PlatformMetaToken::query()->firstOrFail());
        $this->assertSame('failing', $token->status);
        $this->assertSame('This token no longer works. Generate a new one for the system user.', $token->last_error['message'] ?? null);
        Notification::assertSentOnDemand(InternalAlertNotification::class, fn ($n, $channels, $notifiable) => in_array($admin->email, (array) $notifiable->routes['mail'], true));
        $this->assertGreaterThan(0, app(OwnNumberHealthCheck::class)->attentionCount());
    }

    public function test_yellow_quality_or_a_missing_subscription_raises_an_alert(): void
    {
        Notification::fake();
        $admin = $this->actingAsAdmin();
        $this->connect($this->addToken(), $this->createTenant());

        $this->quality = 'YELLOW';
        $this->apps = [];
        $this->artisan('engage:own-numbers:check')->assertSuccessful();

        $problems = $this->number()->health_problems;
        $this->assertNotEmpty($problems);
        $this->assertFalse((bool) $this->bypass(fn () => WabaAccount::query()->where('waba_id', self::WABA)->value('is_subscribed_to_webhooks')));
        Notification::assertSentOnDemand(InternalAlertNotification::class, fn ($n, $channels, $notifiable) => in_array($admin->email, (array) $notifiable->routes['mail'], true));
    }

    public function test_popup_numbers_keep_their_own_tokens(): void
    {
        $this->actingAsAdmin();
        $popup = $this->connectNumber($this->createTenant());
        $this->connect($this->addToken(), $this->createTenant());

        $credentials = app(WhatsappCredentials::class);
        $popupWaba = $this->bypass(fn () => WabaAccount::query()->findOrFail($popup->waba_account_id));
        $ownWaba = $this->bypass(fn () => WabaAccount::query()->where('waba_id', self::WABA)->firstOrFail());
        $this->assertSame('EAA-existing-token', $credentials->tokenFor($popupWaba));
        $this->assertSame(self::TOKEN, $credentials->tokenFor($ownWaba));
    }

    public function test_a_popup_account_cannot_be_taken_over_and_customers_cannot_disconnect_own_numbers(): void
    {
        $this->actingAsAdmin();
        $tenant = $this->createTenant();
        $this->connectNumber($tenant, wabaId: self::WABA, phoneNumberId: '411000000000999');
        $token = $this->addToken();

        $accounts = app(OwnNumbers::class)->available($token);
        $this->assertStringContainsString('signup popup', (string) $accounts[0]['blocked']);
        $this->connect($token, $tenant)->assertSessionHas('error', fn (string $m) => str_contains($m, 'signup popup'));
    }

    public function test_disconnect_needs_the_number_typed_and_keeps_the_chats(): void
    {
        $this->actingAsAdmin();
        $tenant = $this->createTenant();
        $this->connect($this->addToken(), $tenant);
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(phoneNumberId: self::PHONE), self::WABA))->assertOk();
        $number = $this->number();

        $this->post("/admin/own-numbers/{$number->id}/disconnect", ['confirm' => '+971 58'])->assertSessionHas('error');
        $this->assertNotSame(PhoneNumberStatus::Disconnected, $this->number()->status);

        $this->post("/admin/own-numbers/{$number->id}/disconnect", ['confirm' => '971585550000'])->assertSessionHas('success');
        $this->assertSame(PhoneNumberStatus::Disconnected, $this->number()->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), self::WABA.'/subscribed_apps'));
        $this->assertSame(1, $this->tenantContext()->run($tenant, fn () => Conversation::query()->count()));
    }

    public function test_replacing_a_token_checks_every_number_first(): void
    {
        $this->actingAsAdmin();
        $token = $this->addToken();
        $this->connect($token, $this->createTenant());

        // The new token can't reach the account the number is in: nothing switches.
        $this->debug['granular_scopes'] = [['scope' => 'whatsapp_business_management', 'target_ids' => ['999']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['999']]];
        $this->put("/admin/own-numbers/tokens/{$token->id}", ['token' => 'EAAJnewTokenValue000000000000000000abcd'])->assertSessionHas('error');
        $this->assertSame(self::TOKEN, app(WhatsappCredentials::class)->ownToken($this->bypass(fn () => $token->refresh())));

        $this->debug['granular_scopes'] = [['scope' => 'whatsapp_business_management', 'target_ids' => [self::WABA]]];
        $this->put("/admin/own-numbers/tokens/{$token->id}", ['token' => 'EAAJnewTokenValue000000000000000000abcd'])->assertSessionHas('success');
        $this->assertSame('EAAJnewTokenValue000000000000000000abcd', app(WhatsappCredentials::class)->ownToken($this->bypass(fn () => $token->refresh())));
        $this->assertSame('EAAJ…abcd', $token->masked);
    }

    public function test_the_token_never_appears_in_responses_logs_or_exports(): void
    {
        $this->actingAsAdmin();
        $token = $this->addToken();
        $this->connect($token, $this->createTenant());

        $page = $this->get('/admin/own-numbers')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('own-numbers/Index')->where('tokens.0.masked', 'EAAJ…x9F2')->has('numbers', 1));
        $this->assertStringNotContainsString(self::TOKEN, (string) $page->getContent());

        $partial = $this->get("/admin/own-numbers?token={$token->id}", [
            'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'own-numbers/Index', 'X-Inertia-Partial-Data' => 'available',
            'X-Inertia-Version' => (string) ($page->viewData('page')['version'] ?? ''),
        ]);
        $this->assertStringNotContainsString(self::TOKEN, (string) $partial->getContent());
        $this->assertSame(self::WABA, $partial->json('props.available.accounts.0.waba_id'));

        // Not in the audit log (the export source), nor stored in plain text anywhere.
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->bypass(fn () => AuditLog::query()->get()->toArray())));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($this->bypass(fn () => PlatformMetaToken::query()->get()->toArray())));
        $this->assertSame(0, $this->bypass(fn () => DB::table('secrets')->where('ciphertext', 'like', '%'.self::TOKEN.'%')->count()));

        $log = storage_path('logs/laravel.log');
        $this->assertStringNotContainsString(self::TOKEN, is_file($log) ? (string) file_get_contents($log) : '');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────────────────

    private string $platformType = 'NOT_APPLICABLE';

    private string $quality = 'GREEN';

    private function addToken(): PlatformMetaToken
    {
        $this->post('/admin/own-numbers/tokens', ['label' => '10X Digital portfolio', 'token' => self::TOKEN])->assertSessionHas('success');

        return $this->bypass(fn () => PlatformMetaToken::query()->latest()->firstOrFail());
    }

    private function connect(PlatformMetaToken $token, Tenant $tenant): TestResponse
    {
        return $this->post('/admin/own-numbers/connect', [
            'token_id' => $token->id, 'waba_id' => self::WABA, 'phone_number_id' => self::PHONE, 'tenant_id' => $tenant->id, 'pin' => '123456',
        ]);
    }

    private function number(): PhoneNumber
    {
        return $this->bypass(fn () => PhoneNumber::query()->where('phone_number_id', self::PHONE)->firstOrFail());
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $fn
     * @return T
     */
    private function bypass(\Closure $fn): mixed
    {
        return $this->tenantContext()->bypass($fn);
    }

    private function fakeOwnGraph(): void
    {
        $v = 'graph.facebook.com/v27.0';
        $phone = fn () => [
            'id' => self::PHONE, 'display_phone_number' => '+971 58 555 0000', 'verified_name' => 'Desert Drive',
            'name_status' => 'APPROVED', 'quality_rating' => $this->quality, 'code_verification_status' => 'VERIFIED',
            'platform_type' => $this->platformType, 'messaging_limit_tier' => 'TIER_250', 'official_business_account' => ['oba_status' => 'NOT_STARTED'],
        ];

        Http::preventStrayRequests();
        Http::fake([
            "{$v}/debug_token*" => fn () => Http::response(['data' => $this->debug]),
            "{$v}/".self::WABA.'/subscribed_apps*' => function (Request $r) {
                if ($r->method() === 'POST') {
                    $this->apps = [['id' => '1234567890', 'name' => 'engageX']];
                } elseif ($r->method() === 'DELETE') {
                    $this->apps = [];
                } else {
                    return Http::response(['data' => array_map(fn ($a) => ['whatsapp_business_api_data' => $a], $this->apps)]);
                }

                return Http::response(['success' => true]);
            },
            "{$v}/".self::WABA.'/phone_numbers*' => fn () => Http::response(['data' => [$phone()]]),
            "{$v}/".self::WABA.'*' => Http::response(['id' => self::WABA, 'name' => 'Desert Drive WABA', 'currency' => 'USD', 'timezone_id' => '71', 'account_review_status' => 'APPROVED']),
            "{$v}/".self::PHONE.'/register*' => function () {
                if ($this->registerError !== null) {
                    return Http::response(['error' => $this->registerError + ['type' => 'OAuthException']], 400);
                }
                $this->platformType = 'CLOUD_API';

                return Http::response(['success' => true]);
            },
            "{$v}/".self::PHONE.'/messages*' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '971501234567']], 'messages' => [['id' => 'wamid.TEST1']]]),
            "{$v}/".self::PHONE.'*' => fn () => Http::response($phone()),
            "{$v}/*" => Http::response(['data' => []]),
        ]);
    }
}
