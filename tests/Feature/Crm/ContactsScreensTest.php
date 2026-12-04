<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Timeline\Enquiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * The prototype's Contacts & CRM screens: the list describes a contact by its active deal, its last
 * purchase and its next follow-up (no lifecycle), and one filter engine serves the Contacts filter,
 * Segments and campaign audiences.
 */
final class ContactsScreensTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    /** @var array<string, string> */
    private array $stages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->actingAsMember($this->owner);
        $this->postJson('/api/v1/crm/stages/suggested')->assertOk();
        $this->stages = collect($this->getJson('/api/v1/crm/stages')->json('data'))->pluck('id', 'name')->all();
    }

    private function contact(string $wa, ?string $stage = null, ?string $title = null, int $stageDays = 0, ?string $reason = null): Contact
    {
        return $this->tenantContext()->run($this->tenant, function () use ($wa, $stage, $title, $stageDays, $reason) {
            $c = Contact::query()->create(['wa_id' => $wa, 'name' => "C {$wa}"]);
            if ($stage !== null) {
                Enquiry::query()->create(['contact_id' => $c->id, 'number' => 1, 'started_at' => now()->subDays(40), 'started_by' => 'customer', 'start_reason' => 'first_message',
                    'stage_id' => $this->stages[$stage], 'title' => $title, 'stage_changed_at' => now()->subDays($stageDays), 'lost_reason' => $reason]);
            }

            return $c;
        });
    }

    public function test_the_list_shows_the_active_deal_last_purchase_and_next_follow_up(): void
    {
        $quoted = $this->contact('971500000001', 'Quoted', 'Ford Mustang · weekend');
        $won = $this->contact('971500000002', 'Won', 'Kia', 60);
        $this->tenantContext()->run($this->tenant, fn () => DB::table('next_steps')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'contact_id' => $quoted->id, 'type' => 'call', 'title' => 'Check if she has decided',
            'due_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]));

        $rows = collect($this->getJson('/api/v1/contacts?sort=activity')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Ford Mustang · weekend', $rows[$quoted->id]['deal']['title']);
        $this->assertSame('Quoted', $rows[$quoted->id]['deal']['stage']['name']);
        $this->assertSame('Check if she has decided', $rows[$quoted->id]['next_follow_up']['title']);
        $this->assertNull($rows[$won->id]['deal'], 'a Won deal is never the active deal');
        $this->assertNotNull($rows[$won->id]['last_won_at']);

        $this->getJson('/api/v1/contacts/funnel')->assertJsonPath('data.open_deals', 1)->assertJsonPath('data.open_follow_ups', 1);
    }

    public function test_deal_conditions_filter_the_contacts(): void
    {
        $cold = $this->contact('971500000011', 'Quoted', 'Old quote', 5);
        $fresh = $this->contact('971500000012', 'Quoted', 'New quote', 0);
        $buyer = $this->contact('971500000013', 'Won', 'Bought', 60);
        $price = $this->contact('971500000014', 'Lost', 'Too dear', 3, 'Price too high');
        $none = $this->contact('971500000015');

        $ids = fn (array $rules) => collect($this->getJson('/api/v1/contacts?sort=activity&filter='.urlencode((string) json_encode(['match' => 'all', 'rules' => $rules])))
            ->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $sorted = fn (array $a) => collect($a)->sort()->values()->all();

        $this->assertSame([$cold->id], $ids([['field' => 'deal_stage', 'op' => 'is', 'value' => [$this->stages['Quoted']], 'days' => 2]]));
        $this->assertSame($sorted([$cold->id, $fresh->id]), $ids([['field' => 'deal_stage', 'op' => 'is', 'value' => [$this->stages['Quoted']]]]));
        $this->assertSame([$buyer->id], $ids([['field' => 'bought', 'op' => 'is', 'value' => 'yes'], ['field' => 'last_won', 'op' => 'older_than_days', 'value' => 45]]));
        $this->assertSame([], $ids([['field' => 'last_won', 'op' => 'within_days', 'value' => 45]]));
        $this->assertSame([$price->id], $ids([['field' => 'lost_reason', 'op' => 'is', 'value' => ['Price too high']]]));
        $this->assertSame([$none->id], $ids([['field' => 'owner', 'op' => 'is', 'value' => ['none']], ['field' => 'bought', 'op' => 'is', 'value' => 'no'],
            ['field' => 'deal_stage', 'op' => 'is_not', 'value' => array_values($this->stages)]]));
        $this->assertCount(5, $ids([['field' => 'consent_state', 'op' => 'is', 'value' => ['unknown', 'opted_in']]]));

        $this->getJson('/api/v1/contacts?filter='.urlencode((string) json_encode(['rules' => [['field' => 'bought', 'op' => 'is', 'value' => 'maybe']]])))->assertUnprocessable();
    }

    public function test_window_and_number_conditions_and_segment_details(): void
    {
        $number = $this->connectNumber($this->tenant);
        $open = $this->contact('971500000021');
        $this->contact('971500000022');
        $this->tenantContext()->run($this->tenant, fn () => Conversation::query()->create(['phone_number_id' => $number->id, 'contact_id' => $open->id, 'last_message_at' => now(), 'window_expires_at' => now()->addHours(5)]));

        $rules = [['field' => 'window', 'op' => 'is', 'value' => 'open'], ['field' => 'phone_number', 'op' => 'is', 'value' => [$number->id]]];
        $this->postJson('/api/v1/segments/preview', ['match' => 'all', 'rules' => $rules])->assertOk()->assertJsonPath('data.matched', 1);

        $segment = $this->postJson('/api/v1/segments', ['name' => 'Window open', 'match' => 'all', 'rules' => $rules])->assertCreated();
        $segment->assertJsonPath('data.created_by', $this->owner->user->name)->assertJsonPath('data.last_used_at', null)->assertJsonPath('data.counts.matched', 1);
    }

    public function test_the_board_reports_lost_deals_by_reason(): void
    {
        $this->contact('971500000031', 'Lost', 'A', 3, 'Price too high');
        $this->contact('971500000032', 'Lost', 'B', 2, 'Price too high');
        $this->contact('971500000033', 'Lost', 'C', 40, 'Price too high');

        $this->getJson('/api/v1/enquiries/board')->assertOk()
            ->assertJsonPath('data.stats.lost_30d.count', 2)
            ->assertJsonPath('data.stats.lost_30d.reasons.0', ['reason' => 'Price too high', 'count' => 2]);
    }

    public function test_a_segment_follow_up_list_adds_one_per_contact_and_skips_busy_ones(): void
    {
        $a = $this->contact('971500000031', 'Quoted', 'A deal');
        $b = $this->contact('971500000032', 'Quoted', 'B deal');
        $this->contact('971500000033', 'Won', 'Done', 10);
        $this->tenantContext()->run($this->tenant, fn () => DB::table('next_steps')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'contact_id' => $b->id, 'type' => 'call', 'title' => 'Already',
            'due_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $id = $this->postJson('/api/v1/segments', ['name' => 'Quoted', 'match' => 'all', 'rules' => [['field' => 'deal_stage', 'op' => 'is', 'value' => [$this->stages['Quoted']]]]])
            ->assertCreated()->json('data.id');

        $this->postJson("/api/v1/segments/{$id}/follow-ups", ['title' => 'Chase the quote', 'due_at' => now()->addDays(2)->toIso8601String(), 'skip_existing' => true])
            ->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 1);

        $step = $this->tenantContext()->run($this->tenant, fn () => DB::table('next_steps')->where('title', 'Chase the quote')->first());
        $this->assertSame($a->id, $step->contact_id);
        $this->assertSame($this->owner->id, $step->assigned_membership_id, 'no contact owner: the creator');
        $this->assertNotNull($step->enquiry_id, 'linked to the active deal');
    }
}
