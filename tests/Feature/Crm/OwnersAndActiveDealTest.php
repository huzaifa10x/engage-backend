<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Access\SystemRole;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Inbox and CRM handoff III and VIII: the contact owner is set by the first assignment and never by
 * covering a chat; the chat's active deal is the pinned one if still open, otherwise the open deal
 * updated most recently; "Returning customer" comes from a Won deal.
 */
final class OwnersAndActiveDealTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->actingAsMember($this->owner);
        $this->postJson('/api/v1/crm/stages/suggested')->assertOk();
    }

    private function chat(): Conversation
    {
        $number = $this->connectNumber($this->tenant);

        return $this->tenantContext()->run($this->tenant, function () use ($number) {
            $contact = Contact::query()->create(['wa_id' => '971501119'.random_int(100, 999)]);

            return Conversation::query()->create(['phone_number_id' => $number->id, 'contact_id' => $contact->id, 'last_message_at' => now()]);
        });
    }

    public function test_the_first_assignment_sets_the_contact_owner_and_covering_never_changes_it(): void
    {
        $chat = $this->chat();
        $agent = $this->addMember($this->tenant, SystemRole::Admin);
        $other = $this->addMember($this->tenant, SystemRole::Admin);

        $this->patchJson("/api/v1/conversations/{$chat->id}", ['assigned_membership_id' => $agent->id])->assertOk();
        $owner = fn () => $this->tenantContext()->run($this->tenant, fn () => Contact::query()->find($chat->contact_id)?->owner_membership_id);
        $this->assertSame($agent->id, $owner());

        $this->patchJson("/api/v1/conversations/{$chat->id}", ['assigned_membership_id' => $other->id])->assertOk();
        $this->assertSame($agent->id, $owner(), 'covering a chat never changes the contact owner');
    }

    public function test_the_active_deal_is_the_pinned_open_one_otherwise_the_latest_open_one(): void
    {
        $chat = $this->chat();
        $stages = collect($this->getJson('/api/v1/crm/stages')->json('data'))->pluck('id', 'name');
        [$a, $b] = $this->tenantContext()->run($this->tenant, function () use ($chat, $stages) {
            $a = Enquiry::query()->create(['contact_id' => $chat->contact_id, 'number' => 1, 'started_at' => now()->subDays(3), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['New']]);
            $a->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();
            $b = Enquiry::query()->create(['contact_id' => $chat->contact_id, 'number' => 2, 'started_at' => now()->subDay(), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['Qualified']]);

            return [$a, $b];
        });

        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.deal.active_deal.id', $b->id)->assertJsonPath('data.deal.open_deals', 2);
        $this->putJson("/api/v1/conversations/{$chat->id}/deal", ['enquiry_id' => $a->id])->assertOk()->assertJsonPath('data.active_deal.id', $a->id)
            ->assertJsonPath('data.active_deal.pinned', true);

        // The pinned deal is Won: the panel falls back to the other open deal; "Returning customer" needs no open deal.
        $this->tenantContext()->run($this->tenant, fn () => $a->forceFill(['stage_id' => $stages['Won']])->save());
        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.deal.active_deal.id', $b->id)->assertJsonPath('data.deal.returning_customer', false);
        $this->tenantContext()->run($this->tenant, fn () => $b->forceFill(['stage_id' => $stages['Lost']])->save());
        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.deal.active_deal', null)->assertJsonPath('data.deal.returning_customer', true);

        // Only an open deal of this customer can be pinned.
        $this->putJson("/api/v1/conversations/{$chat->id}/deal", ['enquiry_id' => $a->id])->assertUnprocessable();
    }
}
