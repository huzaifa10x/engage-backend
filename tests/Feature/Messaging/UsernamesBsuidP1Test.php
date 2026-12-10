<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Campaigns\ManageCampaigns;
use App\Domain\Access\SystemRole;
use App\Domain\Campaigns\Services\Personalizer;
use App\Domain\Crm\Models\ContactReview;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\WabaAccount;
use App\Domain\WhatsApp\Services\BusinessUsernames;
use App\Infrastructure\Meta\MetaApiException;
use App\Notifications\NumberQualityNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/** Usernames and BSUID brief, P1. */
final class UsernamesBsuidP1Test extends TestCase
{
    use InteractsWithWhatsapp;

    private const BSUID = 'AE.13491208655302741918';

    private const PORTFOLIO = '880011223344';

    private const A = '106540352242922';

    private const B = '106540352242933';

    private Tenant $tenant;

    private TenantMembership $owner;

    private PhoneNumber $numberA;

    private PhoneNumber $numberB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->legacyPromise($this->tenant);
        $this->owner = $this->addMember($this->tenant);
        $this->numberA = $this->connectNumber($this->tenant);
        $this->numberB = $this->connectNumber($this->tenant, '102290129340399', self::B, '+971 58 549 6311');
        $this->in(fn () => WabaAccount::query()->get()->each(fn (WabaAccount $w) => $w->forceFill(['meta_business_id' => self::PORTFOLIO])->save()));
        $this->numberA = $this->in(fn () => $this->numberA->refresh());
        $this->numberB = $this->in(fn () => $this->numberB->refresh());
    }

    private function in(callable $fn): mixed
    {
        return $this->tenantContext()->run($this->tenant, $fn);
    }

    /** @param array<string, mixed> $overrides */
    private function inbound(?string $waId, ?string $bsuid, string $number = self::A, ?string $username = 'ahmed.m', array $overrides = [], string $waba = '102290129340398'): void
    {
        $value = $this->inboundValue($overrides, waId: $waId, bsuid: $bsuid, name: 'Ahmed M', phoneNumberId: $number);
        if ($username !== null) {
            $value['contacts'][0]['profile']['username'] = $username;
        }
        $this->postWebhook($this->webhookBody('messages', $value, $waba))->assertOk();
    }

    public function test_the_phone_is_hidden_on_number_b_even_after_a_chat_on_number_a(): void
    {
        $this->inbound('971501234567', self::BSUID, self::A);
        $this->inbound(null, self::BSUID, self::B, waba: '102290129340399');
        $this->assertSame(1, $this->in(fn () => Contact::query()->count()));
        [$onA, $onB] = $this->in(fn () => [
            Conversation::query()->where('phone_number_id', $this->numberA->id)->sole(),
            Conversation::query()->where('phone_number_id', $this->numberB->id)->sole(),
        ]);

        $this->actingAsMember($this->owner);
        $this->getJson("/api/v1/conversations/{$onA->id}")->assertOk()->assertJsonPath('data.contact.phone_known', true)->assertJsonPath('data.contact.phone', '+971501234567');
        $this->getJson("/api/v1/conversations/{$onB->id}")->assertOk()->assertJsonPath('data.contact.phone_known', false)->assertJsonPath('data.contact.phone', null);
        // The contact record itself knows the phone.
        $this->getJson('/api/v1/contacts')->assertOk()->assertJsonPath('data.0.phone_known', true);
    }

    public function test_a_phone_only_import_and_a_username_contact_merge_when_a_webhook_brings_both(): void
    {
        $this->actingAsMember($this->owner);
        $imported = $this->postJson('/api/v1/contacts', ['phone' => '+971501234567', 'name' => 'Ahmed Al Mansoori'])->assertCreated()->json('data.id');
        $this->in(fn () => Contact::query()->whereKey($imported)->update(['owner_membership_id' => $this->owner->id, 'created_at' => now()->subDay()]));
        $this->inbound(null, self::BSUID);
        $this->assertSame(2, $this->in(fn () => Contact::query()->count()));

        $this->inbound('971501234567', self::BSUID);

        $this->in(function () use ($imported) {
            $kept = Contact::query()->sole();
            $this->assertSame($imported, $kept->id, 'the older contact is kept');
            $this->assertSame(self::BSUID, $kept->bsuid);
            $this->assertSame('971501234567', $kept->wa_id);
            $this->assertSame($this->owner->id, $kept->getAttribute('owner_membership_id'));
            $this->assertSame('Ahmed Al Mansoori', $kept->name);
            $this->assertSame(1, Conversation::query()->where('contact_id', $kept->id)->count(), 'the chat moved to the kept contact');
            $this->assertTrue(DB::table('audit_log')->where('action', 'contact.merged')->where('meta->how', 'automatic')->exists(), 'the merge is logged');
        });
    }

    public function test_a_bsuid_with_a_different_phone_is_flagged_for_a_manager_not_merged(): void
    {
        $this->inbound('971501234567', self::BSUID);
        $this->inbound('971509999999', self::BSUID);

        $this->in(function () {
            $this->assertSame('971501234567', Contact::query()->sole()->wa_id);
            $this->assertSame(1, ContactReview::query()->where('reason', 'phone_conflict')->whereNull('resolved_at')->count());
        });
        $this->actingAsMember($this->owner);
        $this->getJson('/api/v1/contacts/reviews')->assertOk()->assertJsonPath('data.0.reason', 'phone_conflict');
    }

    public function test_campaign_preview_splits_the_audience_and_authentication_needs_a_phone(): void
    {
        $this->inbound(null, self::BSUID);
        $this->inbound('971501112233', 'AE.11111111111111111111', username: null);

        $this->actingAsMember($this->owner);
        $this->in(function () {
            $auth = app(ManageCampaigns::class)->counts(null, 'AUTHENTICATION', false, $this->numberA->id);
            $this->assertSame(1, $auth['eligible']);
            $this->assertSame(1, $auth['excluded']['needs_phone']);
            $this->assertSame(['has_phone' => 1, 'username_only' => 0], $auth['split']);

            $utility = app(ManageCampaigns::class)->counts(null, 'UTILITY', false, $this->numberA->id);
            $this->assertSame(['has_phone' => 1, 'username_only' => 1], $utility['split']);

            $usernameOnly = Contact::query()->whereNull('wa_id')->sole();
            $this->assertSame('Needs a phone number', $usernameOnly->campaignBlocker('AUTHENTICATION', false, $this->numberA->id));
            $this->assertNull($usernameOnly->campaignBlocker('MARKETING', false, $this->numberA->id));
        });
    }

    public function test_segment_conditions_phone_known_or_hidden_and_has_a_username(): void
    {
        $this->inbound(null, self::BSUID);
        $this->inbound('971501112233', 'AE.11111111111111111111', username: null);
        $this->actingAsMember($this->owner);

        $q = fn (array $rule) => $this->getJson('/api/v1/contacts?filter='.urlencode((string) json_encode(['match' => 'all', 'rules' => [$rule]])))->assertOk()->json('data');
        $this->assertSame(['@ahmed.m'], array_map(fn ($c) => '@'.$c['username'], $q(['field' => 'phone_known', 'op' => 'is', 'value' => 'hidden'])));
        $this->assertCount(1, $q(['field' => 'phone_known', 'op' => 'is', 'value' => 'known']));
        $this->assertSame('ahmed.m', $q(['field' => 'has_username', 'op' => 'is', 'value' => 'yes'])[0]['username']);
        $this->assertCount(1, $q(['field' => 'has_username', 'op' => 'is', 'value' => 'no']));
        // Country from the BSUID prefix works in segments.
        $this->assertCount(1, $q(['field' => 'country', 'op' => 'is', 'value' => ['ae']]));

        // The segment preview splits who is reachable with a phone and by username only.
        $this->postJson('/api/v1/segments/preview', ['match' => 'all', 'rules' => []])->assertOk()
            ->assertJsonPath('data.split', ['has_phone' => 1, 'username_only' => 1]);
        $this->postJson('/api/v1/segments/preview', ['match' => 'all', 'rules' => [['field' => 'phone_known', 'op' => 'is', 'value' => 'hidden']]])->assertOk()
            ->assertJsonPath('data.matched', 1)->assertJsonPath('data.split.username_only', 1);
    }

    public function test_ask_for_phone_number_sends_the_button_and_the_reply_saves_the_phone(): void
    {
        $this->inbound(null, self::BSUID);
        $chat = $this->in(fn () => Conversation::query()->sole());
        Http::fake(['graph.facebook.com/v27.0/'.self::A.'/messages*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]])]);
        $this->actingAsMember($this->owner);

        $this->postJson("/api/v1/conversations/{$chat->id}/request-phone", ['body' => 'Can we have your number for delivery updates?'])->assertStatus(202);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $r['recipient'] === self::BSUID
            && $r['interactive']['type'] === 'request_contact_info' && $r['interactive']['action']['name'] === 'request_contact_info'
            && $r['interactive']['body']['text'] === 'Can we have your number for delivery updates?');

        // The answer: a contacts message with origin contact_request.
        $this->inbound(null, self::BSUID, overrides: ['type' => 'contacts', 'text' => null, 'contacts' => [[
            'origin' => 'contact_request', 'name' => ['formatted_name' => 'Ahmed M'], 'phones' => [['phone' => '+971 50 123 4567', 'wa_id' => '971501234567', 'type' => 'MOBILE']],
        ]]]);

        $this->in(function () {
            $c = Contact::query()->sole();
            $this->assertSame('971501234567', $c->wa_id);
            $this->assertSame('contact_request', $c->phone_source);
            $this->assertTrue(DB::table('timeline_events')->where('contact_id', $c->id)->where('type', 'contact.phone_shared')->exists());
        });
        // The chat shows the shared card as text, and marks it as the answer.
        $shared = $this->getJson("/api/v1/conversations/{$chat->id}/messages")->assertOk()->json('data.0');
        $this->assertSame('contacts', $shared['type']);
        $this->assertSame('Ahmed M · +971 50 123 4567', $shared['body']);
        $this->assertSame('contact_request', $shared['content']['origin']);
        // Now known: no second ask.
        $this->postJson("/api/v1/conversations/{$chat->id}/request-phone")->assertUnprocessable();
    }

    public function test_a_forwarded_contact_card_is_not_saved_as_their_phone(): void
    {
        $this->inbound(null, self::BSUID);
        $this->inbound(null, self::BSUID, overrides: ['type' => 'contacts', 'contacts' => [['origin' => 'other', 'phones' => [['wa_id' => '971507777777']]]]]);
        $this->in(fn () => $this->assertNull(Contact::query()->sole()->wa_id));
    }

    public function test_personalisation_falls_back_to_the_profile_name_then_the_username(): void
    {
        $this->in(function () {
            $p = app(Personalizer::class);
            $this->assertSame('Hi Sara', $p->resolve('Hi {{first_name|there}}', new Contact(['name' => 'Sara Ahmed', 'profile_name' => 'S', 'username' => 'sara'])));
            $this->assertSame('Hi Ahmed', $p->resolve('Hi {{first_name|there}}', new Contact(['profile_name' => 'Ahmed M', 'username' => 'ahmed.m'])));
            $this->assertSame('Hi ahmed.m', $p->resolve('Hi {{first_name|there}}', new Contact(['username' => '@ahmed.m'])));
            $this->assertSame('Hi there', $p->resolve('Hi {{first_name|there}}', new Contact(['bsuid' => self::BSUID])));
        });
    }

    public function test_business_username_card_checks_claims_and_limits(): void
    {
        $base = 'graph.facebook.com/v27.0/'.self::A.'/username';
        Http::fake([
            // Shape from Kapso's docs (Meta's page not reachable to confirm).
            $base.'_suggestions*' => Http::response(['data' => [['username_suggestions' => ['desertdrive', 'desertdrive.ae']]]]),
            $base.'*' => fn (Request $r) => $r->method() === 'POST'
                ? Http::response(['status' => 'reserved'])
                : Http::response(['data' => []]),
        ]);
        $this->actingAsMember($this->owner);
        $url = "/api/v1/phone-numbers/{$this->numberA->id}/username";

        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'none')->assertJsonPath('data.changes_left', 2)->assertJsonPath('data.can_edit', true);
        $this->getJson($url.'/suggestions')->assertOk()->assertJsonPath('data.0', 'desertdrive');

        // Invalid names are refused before Meta is called.
        Http::fake(); // nothing should go out
        foreach (['my..name', '.abc', 'abc.', '12345', 'ab', 'www.shop', 'shop.ae', 'Shop!'] as $bad) {
            $this->postJson($url.'/check', ['username' => $bad])->assertOk()->assertJsonPath('data.valid', false);
        }
        $this->postJson($url, ['username' => 'my..name'])->assertUnprocessable()->assertJsonPath('error.details.reason', 'invalid');
        $this->postJson($url.'/check', ['username' => 'my_id'])->assertJsonPath('data.valid', true);

        Http::fake([$base.'*' => fn (Request $r) => $r->method() === 'POST' ? Http::response(['status' => 'reserved']) : Http::response(['data' => []])]);
        $this->postJson($url, ['username' => 'desertdrive', 'reserved' => true])->assertOk()
            ->assertJsonPath('data.secured', true)->assertJsonPath('data.status', 'reserved')->assertJsonPath('data.changes_left_reserved', 9)
            ->assertJsonPath('data.last_change.username', 'desertdrive')->assertJsonPath('data.last_change.by', $this->owner->user->name);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['username'] === 'desertdrive' && $r['transfer_action'] === 'none');
        $this->in(fn () => $this->assertTrue(DB::table('settings_changes')->where('summary', 'like', '%@desertdrive%')->exists()));

        // Custom names: 2 changes in 14 days.
        $this->postJson($url, ['username' => 'desert.drive'])->assertOk();
        $this->postJson($url, ['username' => 'desert_drive'])->assertUnprocessable()->assertJsonPath('error.details.reason', 'limit');

        // Admins edit; other teammates who see the number can only view the card.
        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Admin));
        $this->getJson($url.'?cached=1')->assertOk()->assertJsonPath('data.can_edit', true);
        $viewer = $this->addMember($this->tenant, SystemRole::Marketing);
        $this->actingAsMember($this->owner)->putJson("/api/v1/team/members/{$viewer->id}/numbers", ['phone_number_ids' => [$this->numberA->id]])->assertOk();
        $this->actingAsMember($viewer);
        $this->getJson($url.'?cached=1')->assertOk()->assertJsonPath('data.can_edit', false);
        $this->postJson($url, ['username' => 'other.name'])->assertForbidden();
    }

    public function test_meta_username_errors_explain_what_to_do(): void
    {
        Http::fake(['graph.facebook.com/v27.0/'.self::A.'/username*' => Http::response(['error' => ['code' => 147005, 'message' => 'owned by another number', 'type' => 'OAuthException']], 400)]);
        $this->actingAsMember($this->owner);

        $this->postJson("/api/v1/phone-numbers/{$this->numberA->id}/username", ['username' => 'desertdrive'])
            ->assertUnprocessable()->assertJsonPath('error.details.meta_code', 147005)->assertJsonPath('error.details.action', 'force_transfer');
        // Every mapped code: the action the card offers.
        $expected = [147001 => 'suggestions', 147002 => 'messaging_limit', 147003 => 'link_account', 147004 => 'link_account', 147005 => 'force_transfer',
            147006 => 'locked', 147007 => 'release_reserved', 133010 => 'not_registered', 130429 => 'retry_later', 10 => 'connection', 33 => 'connection', 999 => null];
        foreach ($expected as $code => $action) {
            $this->assertSame($action, BusinessUsernames::explain(new MetaApiException('x', 400, $code))['action'], "code {$code}");
        }
    }

    public function test_a_revoked_username_updates_the_card_and_alerts_the_owner(): void
    {
        Notification::fake();
        $this->in(fn () => $this->numberA->forceFill(['business_username' => 'desertdrive', 'business_username_status' => 'approved'])->save());

        // Meta: a revocation is context "revoked"; status "deleted" means the name was removed.
        $this->postWebhook($this->webhookBody('business_username_updates', ['display_phone_number' => '971585496310', 'username' => 'desertdrive', 'status' => 'deleted', 'context' => 'revoked']))->assertOk();

        $this->in(function () {
            $n = $this->numberA->refresh();
            $this->assertSame('revoked', $n->getAttribute('business_username_status'));
            $this->assertSame('desertdrive', $n->getAttribute('business_username'));
        });
        Notification::assertSentOnDemand(NumberQualityNotification::class, fn (NumberQualityNotification $n) => str_contains($n->title, '@desertdrive'));
    }

    public function test_a_revoked_username_replaced_by_meta_shows_the_new_name_and_alerts(): void
    {
        Notification::fake();
        $this->in(fn () => $this->numberA->forceFill(['business_username' => 'desertdrive', 'business_username_status' => 'approved'])->save());

        $this->postWebhook($this->webhookBody('business_username_updates', ['display_phone_number' => '971585496310', 'username' => 'desertdrive_8812', 'status' => 'approved', 'context' => 'revoked']))->assertOk();

        $this->in(function () {
            $n = $this->numberA->refresh();
            $this->assertSame('approved', $n->getAttribute('business_username_status'));
            $this->assertSame('desertdrive_8812', $n->getAttribute('business_username'));
        });
        Notification::assertSentOnDemand(NumberQualityNotification::class, fn (NumberQualityNotification $n) => str_contains($n->body, '@desertdrive_8812'));
    }

    public function test_a_plain_status_update_moves_the_card_without_an_alert(): void
    {
        Notification::fake();
        $this->in(fn () => $this->numberA->forceFill(['business_username' => 'desertdrive', 'business_username_status' => 'reserved'])->save());

        $this->postWebhook($this->webhookBody('business_username_updates', ['display_phone_number' => '971585496310', 'username' => 'desertdrive', 'status' => 'approved']))->assertOk();
        $this->in(fn () => $this->assertSame('approved', $this->numberA->refresh()->getAttribute('business_username_status')));
        $this->postWebhook($this->webhookBody('business_username_updates', ['display_phone_number' => '971585496310', 'username' => 'desertdrive', 'status' => 'deleted']))->assertOk();
        $this->in(fn () => $this->assertNull($this->numberA->refresh()->getAttribute('business_username')));
        Notification::assertNothingSent();
    }
}
