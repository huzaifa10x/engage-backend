<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * One number, one customer (Inbox and CRM handoff VI.1, VIII.2): stored numbers become international,
 * exact duplicates merge into the oldest contact with their chats, deals and history, and what isn't
 * certain is listed for review.
 */
final class PhoneCleanupTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private PhoneNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant(['country' => 'AE']);
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->number = $this->connectNumber($this->tenant);
        $this->actingAsMember($this->owner);
    }

    /** @param array<string, mixed> $attrs */
    private function contact(string $waId, array $attrs = [], string $ago = '-1 day'): Contact
    {
        return $this->tenantContext()->run($this->tenant, function () use ($waId, $attrs, $ago) {
            $c = Contact::query()->create(['wa_id' => $waId] + $attrs);
            $c->forceFill(['created_at' => now()->modify($ago)])->saveQuietly();

            return $c;
        });
    }

    private function chatWith(Contact $contact, string $text): Conversation
    {
        return $this->tenantContext()->run($this->tenant, function () use ($contact, $text) {
            $chat = Conversation::query()->firstOrCreate(['phone_number_id' => $this->number->id, 'contact_id' => $contact->id], ['last_message_at' => now()]);
            Message::query()->create(['conversation_id' => $chat->id, 'contact_id' => $contact->id, 'phone_number_id' => $this->number->id,
                'direction' => 'inbound', 'origin' => 'customer', 'type' => 'text', 'body' => $text, 'status' => 'received', 'wamid' => 'wamid.'.bin2hex(random_bytes(6))]);
            Enquiry::query()->firstOrCreate(['contact_id' => $contact->id, 'number' => 1], ['conversation_id' => $chat->id, 'started_at' => now(), 'started_by' => 'customer', 'start_reason' => 'first_message']);

            return $chat;
        });
    }

    public function test_numbers_are_converted_and_exact_duplicates_merged_into_the_oldest(): void
    {
        $old = $this->contact('971501234567', ['name' => 'Rashid', 'tags' => ['VIP']], '-30 days');
        $local = $this->contact('501234567', ['email' => 'rashid@example.com', 'tags' => ['Sale']], '-2 days');   // stored without the country code
        $other = $this->contact('0507654321', [], '-1 day');
        $bad = $this->contact('12345', [], '-1 day');
        $this->chatWith($old, 'Is the Patrol free?');
        $this->chatWith($local, 'Hello again');

        // Report only: nothing changes.
        $this->artisan('engage:contacts:phones')->assertSuccessful();
        $this->assertSame(4, $this->tenantContext()->run($this->tenant, fn () => Contact::query()->count()));

        $this->artisan('engage:contacts:phones', ['--apply' => true])->assertSuccessful();

        $this->tenantContext()->run($this->tenant, function () use ($old, $local, $other, $bad) {
            $this->assertSame(3, Contact::query()->count());
            $this->assertTrue(Contact::withTrashed()->find($local->id)?->trashed());
            $kept = Contact::query()->findOrFail($old->id);
            $this->assertSame('Rashid', $kept->name);
            $this->assertSame('rashid@example.com', $kept->email, 'empty details are filled from the duplicate');
            $this->assertEqualsCanonicalizing(['VIP', 'Sale'], $kept->tags);
            $this->assertSame('971507654321', Contact::query()->findOrFail($other->id)->wa_id);
            $this->assertSame('12345', Contact::query()->findOrFail($bad->id)->wa_id, 'kept as it was, never dropped');

            // One thread with both messages, both deals, numbered in order.
            $this->assertSame(1, Conversation::query()->where('contact_id', $old->id)->count());
            $this->assertSame(2, Message::query()->where('contact_id', $old->id)->count());
            $this->assertSame([1, 2], Enquiry::query()->where('contact_id', $old->id)->orderBy('number')->pluck('number')->all());
            $this->assertSame(1, DB::table('conversations')->count());
        });

        // The number that couldn't be converted waits for review.
        $reviews = $this->getJson('/api/v1/contacts/reviews')->assertOk()->json('data');
        $this->assertCount(1, $reviews);
        $this->assertSame('invalid_number', $reviews[0]['reason']);
        $this->assertSame($bad->id, $reviews[0]['contact']['id']);
        $this->postJson("/api/v1/contacts/reviews/{$reviews[0]['id']}/keep")->assertNoContent();
        $this->assertCount(0, $this->getJson('/api/v1/contacts/reviews')->json('data'));

        // Running it again changes nothing.
        $this->artisan('engage:contacts:phones', ['--apply' => true])->assertSuccessful();
        $this->assertCount(0, $this->getJson('/api/v1/contacts/reviews')->json('data'));
    }

    public function test_a_duplicate_with_only_a_number_can_be_merged(): void
    {
        $old = $this->contact('971501234567', [], '-30 days');
        $dup = $this->contact('501234567', ['bsuid' => 'AE.1234567890'], '-1 day');   // no email: its number and WhatsApp id are its only identity
        $this->artisan('engage:contacts:phones', ['--apply' => true])->assertSuccessful();

        $this->tenantContext()->run($this->tenant, function () use ($old, $dup) {
            $gone = Contact::withTrashed()->findOrFail($dup->id);
            $this->assertTrue($gone->trashed());
            $this->assertNull($gone->wa_id);
            $this->assertSame('AE.1234567890', Contact::query()->findOrFail($old->id)->bsuid, 'the WhatsApp id moves to the kept contact');
        });
    }

    public function test_uncertain_duplicates_are_listed_and_merged_on_request(): void
    {
        $a = $this->contact('971501110001', ['name' => 'Fatima', 'email' => 'fatima@example.com'], '-10 days');
        $b = $this->contact('971501110002', ['email' => 'Fatima@example.com'], '-1 day');
        $this->artisan('engage:contacts:phones', ['--apply' => true])->assertSuccessful();

        $review = $this->getJson('/api/v1/contacts/reviews')->assertOk()->json('data.0');
        $this->assertSame('possible_duplicate', $review['reason']);
        $this->postJson("/api/v1/contacts/reviews/{$review['id']}/merge")->assertOk()->assertJsonPath('data.kept_contact_id', $a->id);
        $this->tenantContext()->run($this->tenant, fn () => $this->assertTrue(Contact::withTrashed()->find($b->id)?->trashed()));
    }

    public function test_add_contact_sees_an_existing_number_in_any_format(): void
    {
        $this->contact('971501234567', ['name' => 'Rashid']);
        foreach (['050 123 4567', '00971501234567', '971501234567', '501234567', '+971 50 123 4567'] as $typed) {
            $this->getJson('/api/v1/contacts/phone-check?phone='.urlencode($typed))->assertOk()
                ->assertJsonPath('data.phone', '+971501234567')->assertJsonPath('data.existing.name', 'Rashid');
        }
        $this->getJson('/api/v1/contacts/phone-check?phone=0509999999')->assertJsonPath('data.existing', null);
    }
}
