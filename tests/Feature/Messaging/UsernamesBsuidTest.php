<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Access\SystemRole;
use App\Domain\Messaging\Enums\MessageStatus;
use App\Domain\Messaging\Exceptions\MessagingException;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageStatusEvent;
use App\Domain\Messaging\Services\Addressing;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Models\WabaAccount;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Usernames and BSUID brief, P0 acceptance tests: the BSUID is the customer's main ID and the phone
 * an extra that may be missing.
 */
final class UsernamesBsuidTest extends TestCase
{
    use InteractsWithWhatsapp;

    private const SEND = 'graph.facebook.com/v27.0/106540352242922/messages*';

    private const BSUID = 'AE.13491208655302741918';

    private const PORTFOLIO = '880011223344';

    private Tenant $tenant;

    private TenantMembership $owner;

    private PhoneNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->legacyPromise($this->tenant);
        $this->owner = $this->addMember($this->tenant);
        $this->number = $this->connectNumber($this->tenant);
        // The number's business portfolio (its WhatsApp account's meta_business_id).
        $this->tenantContext()->run($this->tenant, fn () => WabaAccount::query()->firstOrFail()->forceFill(['meta_business_id' => self::PORTFOLIO])->save());
        $this->number = $this->in(fn () => $this->number->refresh());
    }

    private function in(callable $fn): mixed
    {
        return $this->tenantContext()->run($this->tenant, $fn);
    }

    /** A username-only customer writes: no wa_id, no from. */
    private function usernameOnlyMessage(string $bsuid = self::BSUID, string $username = 'ahmed.m'): void
    {
        $value = $this->inboundValue(waId: null, bsuid: $bsuid, name: 'Ahmed M');
        $value['contacts'][0]['profile']['username'] = $username;
        $this->postWebhook($this->webhookBody('messages', $value))->assertOk();
    }

    private function fakeSend(?string $userId = null): void
    {
        Http::fake([self::SEND => fn () => Http::response(['messaging_product' => 'whatsapp',
            'contacts' => [array_filter(['input' => 'x', 'user_id' => $userId])], 'messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(4))]]])]);
    }

    public function test_a_username_only_webhook_creates_a_contact_opens_a_chat_and_replies_through_recipient(): void
    {
        $this->usernameOnlyMessage();

        $contact = $this->in(fn () => Contact::query()->sole());
        $this->assertNull($contact->wa_id);
        $this->assertSame(self::BSUID, $contact->bsuid);
        $this->assertSame(self::PORTFOLIO, $contact->bsuid_portfolio_id);
        $this->assertSame('ahmed.m', $contact->username);
        $this->assertNotNull($contact->username_seen_at);
        $this->assertSame('AE', $contact->country, 'country from the BSUID prefix when there is no phone');
        $this->assertNull($contact->phone_source);
        $conversation = $this->in(fn () => Conversation::query()->sole());

        $this->fakeSend();
        $this->actingAsMember($this->owner);
        $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hi Ahmed'])->assertStatus(202);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $r['recipient'] === self::BSUID && ! isset($r['to']));

        // Display: the name, never the raw BSUID in lists; "phone hidden" for the screens.
        $row = $this->getJson('/api/v1/contacts')->assertOk()->json('data.0');
        $this->assertSame('Ahmed M', $row['display_name']);
        $this->assertFalse($row['phone_known']);
        $this->assertArrayNotHasKey('bsuid', $row);
        $this->assertArrayNotHasKey('technical_ids', $row);
        $this->assertStringNotContainsString(self::BSUID, (string) json_encode($this->getJson('/api/v1/conversations')->json()));
        // …only in the contact's collapsed Technical IDs.
        $this->getJson("/api/v1/contacts/{$contact->id}")->assertOk()->assertJsonPath('data.technical_ids.bsuid', self::BSUID);
    }

    public function test_the_name_order_ends_with_the_username_then_the_country(): void
    {
        $this->in(function () {
            $c = new Contact(['username' => 'ahmed.m', 'bsuid' => self::BSUID]);
            $this->assertSame('@ahmed.m', $c->displayName());
            $c->username = null;
            $this->assertSame('WhatsApp user · UAE', $c->displayName());
            $c->forceFill(['profile_name' => 'Ahmed M']);
            $this->assertSame('Ahmed M', $c->displayName());
        });
    }

    public function test_a_webhook_with_both_values_fills_in_the_bsuid_of_an_existing_phone_contact(): void
    {
        $this->actingAsMember($this->owner);
        $id = $this->postJson('/api/v1/contacts', ['phone' => '+971501234567', 'name' => 'Sara'])->assertCreated()->json('data.id');

        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(waId: '971501234567', bsuid: self::BSUID)))->assertOk();

        $this->in(function () use ($id) {
            $contact = Contact::query()->sole();
            $this->assertSame($id, $contact->id, 'no duplicate');
            $this->assertSame(self::BSUID, $contact->bsuid);
            $this->assertSame(self::PORTFOLIO, $contact->bsuid_portfolio_id);
            $this->assertSame('971501234567', $contact->wa_id);
        });

        // Later, the BSUID alone still finds them (match on BSUID first).
        $this->usernameOnlyMessage();
        $this->assertSame(1, $this->in(fn () => Contact::query()->count()));
    }

    public function test_user_changed_user_id_moves_the_old_bsuid_to_history_and_it_is_never_sent_to_again(): void
    {
        $this->usernameOnlyMessage();
        $contact = $this->in(fn () => Contact::query()->sole());
        $new = 'AE.99999999999999999999';

        $value = $this->inboundValue([
            'type' => 'system',
            'system' => ['body' => 'User changed', 'type' => 'user_changed_user_id', 'previous_user_id' => self::BSUID, 'user_id' => $new],
        ], waId: null, bsuid: $new);
        unset($value['messages'][0]['text']);
        $this->postWebhook($this->webhookBody('messages', $value))->assertOk();

        $this->in(function () use ($contact, $new) {
            $this->assertSame(1, Contact::query()->count(), 'the same contact, no new one for the new BSUID');
            $fresh = Contact::query()->findOrFail($contact->id);
            $this->assertSame($new, $fresh->bsuid);
            $this->assertSame([self::BSUID], array_column($fresh->bsuid_history ?? [], 'bsuid'));
            $this->assertSame('Customer changed their WhatsApp number',
                json_decode((string) DB::table('timeline_events')->where('contact_id', $contact->id)->where('type', 'contact.number_changed')->value('data'), true)['note']);

            // The old BSUID is rejected for sending.
            $this->assertTrue(Addressing::retired(self::BSUID));
            $this->expectException(MessagingException::class);
            Addressing::addressFor(new Contact(['bsuid' => self::BSUID]), $this->number);
        });
    }

    public function test_a_late_webhook_with_the_old_bsuid_still_lands_on_the_same_contact(): void
    {
        $this->usernameOnlyMessage();
        $new = 'AE.99999999999999999999';
        $this->postWebhook($this->webhookBody('user_id_update', ['messaging_product' => 'whatsapp',
            'user_id_update' => [['user_id' => ['previous' => self::BSUID, 'current' => $new]]]]))->assertOk();

        $this->in(fn () => $this->assertSame($new, Contact::query()->sole()->bsuid));
        $this->usernameOnlyMessage();
        $this->in(fn () => $this->assertSame(1, Contact::query()->count()));
        $this->in(fn () => $this->assertSame($new, Contact::query()->sole()->bsuid));
    }

    public function test_user_changed_number_updates_the_phone_and_the_bsuid(): void
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(waId: '971501234567', bsuid: self::BSUID)))->assertOk();
        $value = $this->inboundValue([
            'type' => 'system',
            'system' => ['body' => 'Number changed', 'type' => 'user_changed_number', 'wa_id' => '971509999999', 'previous_user_id' => self::BSUID, 'user_id' => 'AE.77777777777777777777'],
        ], waId: '971501234567', bsuid: self::BSUID);
        unset($value['messages'][0]['text']);
        $this->postWebhook($this->webhookBody('messages', $value))->assertOk();

        $this->in(function () {
            $c = Contact::query()->sole();
            $this->assertSame('971509999999', $c->wa_id);
            $this->assertSame('AE.77777777777777777777', $c->bsuid);
            $this->assertSame([self::BSUID], array_column($c->bsuid_history ?? [], 'bsuid'));
        });
    }

    public function test_a_failed_status_without_a_contacts_block_updates_the_message_by_wamid(): void
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(waId: '971501234567', bsuid: self::BSUID)))->assertOk();
        $conversation = $this->in(fn () => Conversation::query()->sole());
        $this->fakeSend();
        $this->actingAsMember($this->owner);
        $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hello'])->assertStatus(202);
        $wamid = (string) $this->in(fn () => Message::query()->where('direction', 'outbound')->sole()->wamid);

        // Failed statuses leave out the contacts block (and the BSUID when the message went to a phone).
        $this->postWebhook($this->webhookBody('messages', [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '971585496310', 'phone_number_id' => '106540352242922'],
            'statuses' => [['id' => $wamid, 'status' => 'failed', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '971500000000',
                'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]],
        ]))->assertOk();

        $this->in(fn () => $this->assertSame(MessageStatus::Failed, Message::query()->where('wamid', $wamid)->sole()->status));
    }

    public function test_group_statuses_track_each_member_by_bsuid(): void
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(waId: '971501234567', bsuid: self::BSUID)))->assertOk();
        $conversation = $this->in(fn () => Conversation::query()->sole());
        $this->fakeSend();
        $this->actingAsMember($this->owner);
        $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hello'])->assertStatus(202);
        $wamid = (string) $this->in(fn () => Message::query()->where('direction', 'outbound')->sole()->wamid);

        $this->postWebhook($this->webhookBody('messages', [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '971585496310', 'phone_number_id' => '106540352242922'],
            'statuses' => [['id' => $wamid, 'status' => 'read', 'timestamp' => (string) now()->timestamp, 'recipient_type' => 'group',
                'recipient_id' => 'GROUP1', 'recipient_participant_id' => 'AE.55555555555555555555']],
        ]))->assertOk();

        $this->in(fn () => $this->assertSame('AE.55555555555555555555', MessageStatusEvent::query()->where('status', 'read')->sole()->getAttribute('participant_user_id')));
    }

    public function test_the_send_response_user_id_is_saved_for_phone_sends(): void
    {
        $this->actingAsMember($this->owner);
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(waId: '971501234567', bsuid: null)))->assertOk();
        $conversation = $this->in(fn () => Conversation::query()->sole());
        $this->fakeSend(self::BSUID);
        $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hello'])->assertStatus(202);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && $r['to'] === '971501234567' && ! isset($r['recipient']));

        $this->in(fn () => $this->assertSame([self::BSUID, self::PORTFOLIO], [Contact::query()->sole()->bsuid, Contact::query()->sole()->bsuid_portfolio_id]));
    }

    public function test_sends_across_business_portfolios_are_blocked_before_meta_is_called(): void
    {
        $this->usernameOnlyMessage();
        $conversation = $this->in(fn () => Conversation::query()->sole());
        // The number moves to another portfolio (as engageX's own numbers are): the BSUID can't be reached from it.
        $this->in(fn () => WabaAccount::query()->firstOrFail()->forceFill(['meta_business_id' => '990000000001'])->save());
        $this->fakeSend();
        $this->actingAsMember($this->owner);

        $this->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hi'])
            ->assertStatus(422)->assertJsonPath('error.message', MessagingException::crossPortfolio()->getMessage());
        Http::assertNothingSent();

        // Start conversation warns before choosing the number.
        $this->getJson('/api/v1/contacts/search?q=ahmed&phone_number_id='.$this->number->id)->assertOk()->assertJsonPath('data.0.action', 'other_portfolio');
    }

    public function test_search_finds_the_username_with_or_without_the_at_and_never_by_bsuid(): void
    {
        $this->usernameOnlyMessage();
        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Agent));

        $this->assertSame('Ahmed M', $this->getJson('/api/v1/contacts?q=ahmed.m')->assertOk()->json('data.0.display_name'));
        $this->assertCount(1, $this->getJson('/api/v1/contacts?q=@ahmed.m')->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/contacts?q='.self::BSUID)->assertOk()->json('data'));

        // Inbox search (the Owner sees every chat; Agents only theirs and the unassigned queue rules).
        $this->actingAsMember($this->owner);
        $this->assertCount(1, $this->getJson('/api/v1/conversations?q=ahmed.m')->assertOk()->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/conversations?q=@ahmed.m')->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/conversations?q='.self::BSUID)->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/contacts?q='.self::BSUID)->assertOk()->json('data'));
    }

    public function test_deleting_a_contact_erases_the_bsuid_and_removes_the_contact_book_entry(): void
    {
        $this->usernameOnlyMessage();
        $contact = $this->in(fn () => Contact::query()->sole());
        Http::fake(['graph.facebook.com/v27.0/106540352242922/contact_book*' => Http::response(['messaging_product' => 'whatsapp', 'deleted' => true])]);
        $this->actingAsMember($this->owner);

        $this->postJson('/api/v1/data/contact-erasures', ['contact_id' => $contact->id, 'reason' => 'The customer asked us to delete their data', 'confirm' => 'ERASE'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('contact_book.success', true)->assertJsonPath('contact_book.removed', 1);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/106540352242922/contact_book') && str_contains($r->url(), 'bsuid='.urlencode(self::BSUID)) && str_contains($r->url(), 'messaging_product=whatsapp'));
        $this->in(fn () => $this->assertSame(0, Contact::query()->withTrashed()->where('bsuid', self::BSUID)->orWhere('username', 'ahmed.m')->count()));
    }

    public function test_exports_include_the_username_and_the_bsuid_only_for_admins(): void
    {
        $this->usernameOnlyMessage();

        $this->actingAsMember($this->owner);
        $csv = $this->get('/api/v1/contacts/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('whatsapp_user_id', $csv);
        $this->assertStringContainsString("'@ahmed.m", $csv);
        $this->assertStringContainsString(self::BSUID, $csv);

        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Marketing));
        $csv = $this->get('/api/v1/contacts/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'@ahmed.m", $csv);
        $this->assertStringNotContainsString(self::BSUID, $csv);
    }
}
