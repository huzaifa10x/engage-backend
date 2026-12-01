<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Application\Campaigns\ManageCampaigns;
use App\Domain\Access\SystemRole;
use App\Domain\Crm\Models\NextStep;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * The Inbox and CRM handoff's test cases (IX.1) not covered elsewhere: notes never claim a chat,
 * replying to someone else's chat keeps their ownership, a new deal keeps the pin, a pinned deal
 * moving to Won hands the panel to the other open deal and leaves its follow-up open, fixing a price
 * keeps the purchase date, marketing from one number leaves out another number's customers, and
 * the pilot measures (XII.5).
 */
final class HandoffAcceptanceTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private TenantMembership $muhammad;

    private PhoneNumber $number;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->muhammad = $this->addMember($this->tenant, SystemRole::Admin);
        $this->number = $this->connectNumber($this->tenant);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '971501234567']], 'messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(5))]]])]);
        $this->actingAsMember($this->owner);
        $this->postJson('/api/v1/crm/stages/suggested')->assertOk();
    }

    private function chat(string $waId, ?string $owner = null, ?PhoneNumber $number = null): Conversation
    {
        return $this->tenantContext()->run($this->tenant, function () use ($waId, $owner, $number) {
            $contact = Contact::query()->firstOrCreate(['wa_id' => $waId]);
            $chat = Conversation::query()->create(['phone_number_id' => ($number ?? $this->number)->id, 'contact_id' => $contact->id, 'last_message_at' => now()]);
            $chat->forceFill(['window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()->subHours(4), 'assigned_membership_id' => $owner])->saveQuietly();

            return $chat;
        });
    }

    private function fresh(Conversation $c): Conversation
    {
        return $this->tenantContext()->bypass(fn () => $c->fresh()) ?? $c;
    }

    public function test_a_note_never_claims_and_replying_to_someone_elses_chat_keeps_their_ownership(): void
    {
        $priya = $this->chat('971501110101');
        $this->postJson("/api/v1/conversations/{$priya->id}/notes", ['body' => 'Asked about the Patrol'])->assertCreated();
        $this->assertNull($this->fresh($priya)->assigned_membership_id, 'a note alone doesn’t claim');
        $this->postJson("/api/v1/conversations/{$priya->id}/messages", ['type' => 'text', 'body' => 'Hi Priya!'])->assertStatus(202);
        $this->assertSame($this->owner->id, $this->fresh($priya)->assigned_membership_id, 'the first reply claims');

        $his = $this->chat('971501110102', $this->muhammad->id);
        $this->postJson("/api/v1/conversations/{$his->id}/messages", ['type' => 'text', 'body' => 'Covering for Muhammad'])->assertStatus(202);
        $this->assertSame($this->muhammad->id, $this->fresh($his)->assigned_membership_id, 'replying keeps his ownership');
    }

    public function test_khalid_two_open_deals_the_pin_and_winning_the_pinned_deal(): void
    {
        $chat = $this->chat('971501110103');
        $stages = collect($this->getJson('/api/v1/crm/stages')->json('data'))->pluck('id', 'name');
        [$a, $b] = $this->tenantContext()->run($this->tenant, function () use ($chat, $stages) {
            $a = Enquiry::query()->create(['contact_id' => $chat->contact_id, 'number' => 1, 'started_at' => now()->subDays(5), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['Quoted']]);
            $b = Enquiry::query()->create(['contact_id' => $chat->contact_id, 'number' => 2, 'started_at' => now()->subDay(), 'started_by' => 'customer', 'start_reason' => 'first_message', 'stage_id' => $stages['New']]);
            NextStep::query()->create(['contact_id' => $chat->contact_id, 'enquiry_id' => $b->id, 'type' => 'call', 'title' => 'Call back', 'due_at' => now()->addDay(), 'assigned_membership_id' => $this->owner->id]);

            return [$a, $b];
        });
        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.deal.open_deals', 2);
        $this->putJson("/api/v1/conversations/{$chat->id}/deal", ['enquiry_id' => $a->id])->assertOk();

        // A new deal keeps the existing pin.
        $this->postJson("/api/v1/contacts/{$chat->contact_id}/enquiries", ['note' => 'Weekend rental'])->assertCreated();
        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.deal.active_deal.id', $a->id)->assertJsonPath('data.deal.open_deals', 3);

        // The pinned deal is won: the panel moves to an open deal, and the other deal's follow-up stays open.
        $this->tenantContext()->run($this->tenant, fn () => $a->forceFill(['stage_id' => $stages['Won']])->save());
        $active = $this->getJson("/api/v1/conversations/{$chat->id}")->json('data.deal.active_deal.id');
        $this->assertNotSame($a->id, $active);
        $this->assertNotNull($active);
        $this->assertSame(1, $this->tenantContext()->run($this->tenant, fn () => NextStep::query()->where('enquiry_id', $b->id)->whereNull('done_at')->count()));
    }

    public function test_fixing_the_price_keeps_the_purchase_date(): void
    {
        $chat = $this->chat('971501110104');
        $won = collect($this->getJson('/api/v1/crm/stages')->json('data'))->firstWhere('name', 'Won')['id'];
        $deal = $this->tenantContext()->run($this->tenant, fn () => Enquiry::query()->create([
            'contact_id' => $chat->contact_id, 'number' => 1, 'started_at' => now()->subMonths(2), 'started_by' => 'customer', 'start_reason' => 'first_message',
            'stage_id' => $won, 'stage_changed_at' => now()->subMonth(), 'value' => 1200,
        ]));
        $before = $deal->stage_changed_at?->toIso8601String();
        $this->travel(1)->day();
        $this->patchJson("/api/v1/enquiries/{$deal->id}", ['version' => 0, 'value' => 1350])->assertOk();
        $this->assertSame($before, $this->tenantContext()->run($this->tenant, fn () => Enquiry::query()->find($deal->id)?->stage_changed_at?->toIso8601String()));
    }

    public function test_marketing_from_one_number_leaves_out_another_numbers_customers(): void
    {
        $jewels = $this->connectNumber($this->tenant, '102290129340399', '106540352242923', '+971 58 549 6311');
        $rentals = $this->chat('971501110105');               // a Desert Drive customer
        $this->chat('971501110106', number: $jewels);         // a Reem Jewels customer
        $this->tenantContext()->run($this->tenant, fn () => DB::statement("UPDATE contacts SET tags = ARRAY['Sale']::text[]"));

        $counts = $this->tenantContext()->run($this->tenant, fn () => app(ManageCampaigns::class)->counts(['tag' => 'Sale'], 'MARKETING', false, (string) $jewels->id));
        $this->assertSame(1, $counts['eligible']);
        $this->assertSame(1, $counts['excluded']['other_number']);
        $blocker = $this->tenantContext()->run($this->tenant, fn () => Contact::query()->find($rentals->contact_id)?->campaignBlocker('MARKETING', false, (string) $jewels->id));
        $this->assertSame('Customer of another number', $blocker);
    }

    public function test_pilot_measures_and_crm_usage(): void
    {
        $chat = $this->chat('971501110107');
        $this->tenantContext()->run($this->tenant, function () use ($chat) {
            DB::table('inbox_response_times')->insert([
                ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'conversation_id' => $chat->id, 'kind' => 'first_response', 'started_at' => now()->subHours(3), 'ended_at' => now()->subHours(3)->addMinutes(4), 'business_seconds' => 240, 'after_hours' => false, 'ad_lead' => false],
                ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'conversation_id' => $chat->id, 'kind' => 'first_response', 'started_at' => now()->subHours(2), 'ended_at' => now()->subHours(1), 'business_seconds' => 600, 'after_hours' => true, 'ad_lead' => false],
            ]);
            NextStep::query()->create(['contact_id' => $chat->contact_id, 'type' => 'call', 'title' => 'Call', 'due_at' => now()->subHour(), 'assigned_membership_id' => $this->owner->id, 'done_at' => now()->subHours(2)]);
            NextStep::query()->create(['contact_id' => $chat->contact_id, 'type' => 'call', 'title' => 'Late', 'due_at' => now()->subHours(2), 'assigned_membership_id' => $this->owner->id]);
        });
        $this->postJson('/api/v1/me/crm-usage', ['kind' => 'panel'])->assertNoContent();
        $this->postJson('/api/v1/me/crm-usage', ['kind' => 'panel'])->assertNoContent();   // once a day

        $m = $this->getJson('/api/v1/analytics/pilot-measures')->assertOk()->json('data');
        $this->assertEquals(7, $m['first_reply_median_minutes']);
        $this->assertEquals(100, $m['answered_in_window']);
        $this->assertEquals(50, $m['follow_ups_on_time']);
        $this->assertEquals(100, $m['after_hours_handled']);
        $this->assertSame(1, $this->tenantContext()->run($this->tenant, fn () => DB::table('crm_usage_days')->count()));
        $this->artisan('engage:pilot:measures', ['tenant' => $this->tenant->id, '--weeks' => 2])->assertSuccessful();

        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Agent));
        $this->getJson('/api/v1/analytics/pilot-measures')->assertForbidden();
    }
}
