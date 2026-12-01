<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Services\ReplyState;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Desktop and phone show the same chat the same way (Inbox and CRM handoff II, phone brief A): tab
 * counts for Needs reply, Mine, Unassigned, All and Snoozed; "Closing" = under 6h and the Action
 * Centre's "Window under 2h"; each row's stage is its active deal's, else "Returning customer".
 */
final class InboxAlignmentTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private PhoneNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->number = $this->connectNumber($this->tenant);
        $this->actingAsMember($this->owner);
        $this->postJson('/api/v1/crm/stages/suggested')->assertOk();
    }

    /** @param array<string, mixed> $attrs */
    private function chat(string $waId, array $attrs = []): Conversation
    {
        return $this->tenantContext()->run($this->tenant, function () use ($waId, $attrs) {
            $contact = Contact::query()->create(['wa_id' => $waId]);

            $chat = Conversation::query()->create(['phone_number_id' => $this->number->id, 'contact_id' => $contact->id, 'last_message_at' => now()]);
            $chat->forceFill($attrs)->saveQuietly();

            return $chat;
        });
    }

    public function test_tab_counts_closing_filters_and_row_stage(): void
    {
        $needs = ['reply_state' => ReplyState::NEEDS_REPLY, 'needs_reply_since' => now()->subMinutes(5)];
        $a = $this->chat('971501000001', $needs + ['window_expires_at' => now()->addHour(), 'assigned_membership_id' => $this->owner->id]);
        $b = $this->chat('971501000002', $needs + ['window_expires_at' => now()->addHours(4)]);
        $this->chat('971501000003', ['window_expires_at' => now()->addHours(20), 'snoozed_until' => now()->addDay()]);
        $returning = $this->chat('971501000004', ['window_expires_at' => now()->addHours(20)]);

        $this->getJson('/api/v1/conversations/counts')->assertOk()
            ->assertJsonPath('data.needs_reply', 2)->assertJsonPath('data.mine', 1)->assertJsonPath('data.unassigned', 2)
            ->assertJsonPath('data.all', 3)->assertJsonPath('data.snoozed', 1);

        $ids = fn (string $window) => collect($this->getJson("/api/v1/conversations?window={$window}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids('closing'), 'Closing = under 6h');
        $this->assertSame([$a->id], $ids('closing_2h'), 'Window under 2h');

        $stages = collect($this->getJson('/api/v1/crm/stages')->json('data'))->pluck('id', 'name');
        $this->tenantContext()->run($this->tenant, function () use ($a, $returning, $stages) {
            Enquiry::query()->create(['contact_id' => $a->contact_id, 'number' => 1, 'started_at' => now(), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['Qualified']]);
            Enquiry::query()->create(['contact_id' => $returning->contact_id, 'number' => 1, 'started_at' => now()->subMonth(), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['Won']]);
        });
        $rows = collect($this->getJson('/api/v1/conversations?include_snoozed=1')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Qualified', $rows[$a->id]['row_stage']['name']);
        $this->assertSame('Returning customer', $rows[$returning->id]['row_stage']['name']);
        $this->assertNull($rows[$b->id]['row_stage']);
    }
}
