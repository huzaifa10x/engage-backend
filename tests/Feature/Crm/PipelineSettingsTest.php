<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Access\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Settings › Pipeline stages (Inbox and CRM handoff IV): the workspace's own stages with exactly one Won
 * and one Lost at the end, lost reasons edited in the same draft, and "Last changed by".
 */
final class PipelineSettingsTest extends TestCase
{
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

    /** @return array<string, mixed> */
    private function pipeline(): array
    {
        return $this->getJson('/api/v1/crm/pipeline')->assertOk()->json('data');
    }

    /** @param array<string, mixed> $p  @param array<string, mixed> $changes */
    private function save(array $p, array $changes = []): TestResponse
    {
        return $this->putJson('/api/v1/crm/pipeline', $changes + [
            'stages' => array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name']], $p['stages']),
            'won' => ['name' => $p['won']['name']], 'lost' => ['name' => $p['lost']['name']],
            'lost_reasons' => array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']], $p['lost_reasons']),
            'other' => $p['other'],
        ]);
    }

    private function deal(string $phone, string $stage, ?string $reason = null): string
    {
        $id = (string) $this->postJson('/api/v1/contacts', ['phone' => $phone])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/contacts/{$id}/stage", array_filter(['stage_id' => $stage, 'version' => 0, 'reason' => $reason], fn ($v) => $v !== null))->assertOk();

        return $id;
    }

    /** @return array<string, mixed> */
    private function enquiry(string $contact): array
    {
        return collect($this->getJson("/api/v1/contacts/{$contact}/enquiries")->json('data'))->firstWhere('current', true);
    }

    public function test_a_workspace_starts_with_default_reasons_and_won_and_lost_last(): void
    {
        $p = $this->pipeline();
        $this->assertSame(['New', 'Qualified', 'Quoted', 'Booked'], array_column($p['stages'], 'name'));
        $this->assertSame('Won', $p['won']['name']);
        $this->assertSame('Lost', $p['lost']['name']);
        $this->assertSame(['Price too high', 'Chose another company', 'No reply from the customer', 'Not available on their dates', 'Not a real enquiry'],
            array_column($p['lost_reasons'], 'name'));
        $this->assertTrue($p['other']);
        $this->assertNull($p['last_changed']['stages']);

        // A stage added later still sits before Won and Lost.
        $this->postJson('/api/v1/crm/stages', ['name' => 'Paid deposit'])->assertCreated();
        $names = array_column($this->getJson('/api/v1/crm/stages')->json('data'), 'name');
        $this->assertSame(['New', 'Qualified', 'Quoted', 'Booked', 'Paid deposit', 'Won', 'Lost'], $names);
    }

    public function test_the_draft_saves_names_order_and_new_stages_and_logs_who_changed_it(): void
    {
        $p = $this->pipeline();
        [$new, $qualified, $quoted, $booked] = $p['stages'];
        $this->save($p, ['stages' => [
            ['id' => $new['id'], 'name' => 'Enquiry'], ['id' => $quoted['id'], 'name' => 'Quoted'], ['id' => $qualified['id'], 'name' => 'Qualified'],
            ['name' => 'Deposit'], ['id' => $booked['id'], 'name' => 'Booked'],
        ], 'won' => ['name' => 'Rented']])->assertOk()
            ->assertJsonPath('data.won.name', 'Rented')
            ->assertJsonPath('data.last_changed.stages.by', $this->owner->user->name);
        $this->assertSame(['Enquiry', 'Quoted', 'Qualified', 'Deposit', 'Booked', 'Rented', 'Lost'], array_column($this->getJson('/api/v1/crm/stages')->json('data'), 'name'));

        // Swapping two names in one save works (names stay unique).
        $p = $this->pipeline();
        $p['stages'][1]['name'] = 'Qualified';
        $p['stages'][2]['name'] = 'Quoted';
        $this->save($p)->assertOk();
        $this->assertSame(['Enquiry', 'Qualified', 'Quoted', 'Deposit', 'Booked'], array_column($this->pipeline()['stages'], 'name'));

        // Blank, repeated, or no open stage at all: refused, nothing changes.
        $p = $this->pipeline();
        $this->save($p, ['stages' => [['name' => 'A'], ['name' => 'a']]])->assertUnprocessable();
        $this->save($p, ['stages' => [['name' => ' ']]])->assertUnprocessable();
        $this->save($p, ['stages' => []])->assertUnprocessable();
        $this->save($p, ['won' => ['name' => 'Lost']])->assertUnprocessable();
        $this->assertCount(5, $this->pipeline()['stages']);
    }

    public function test_removing_a_stage_with_deals_needs_a_place_for_them(): void
    {
        $p = $this->pipeline();
        $quoted = $p['stages'][2];
        $contact = $this->deal('+971501230001', $quoted['id']);
        $keep = array_values(array_filter($p['stages'], fn ($s) => $s['id'] !== $quoted['id']));

        $this->save($p, ['stages' => $keep])->assertUnprocessable()
            ->assertJsonPath('error.details.fields.moves.0', 'Choose where the deals in “Quoted” go before saving.');
        $this->save($p, ['stages' => $keep, 'moves' => [$quoted['id'] => $p['stages'][1]['id']]])->assertOk();

        $deal = $this->enquiry($contact);
        $this->assertSame('Qualified', $deal['stage']['name']);
        $this->assertSame(['New', 'Qualified', 'Booked'], array_column($this->pipeline()['stages'], 'name'));
        $history = $this->getJson("/api/v1/contacts/{$contact}/stage-history")->json('data.0');
        $this->assertSame('Stage “Quoted” was removed', $history['reason']);
    }

    public function test_lost_needs_a_reason_from_the_list_or_typed_under_other(): void
    {
        $p = $this->pipeline();
        $lost = $p['lost']['id'];
        $a = $this->deal('+971501230002', $lost, 'price too high');
        $this->assertSame('Price too high', $this->enquiry($a)['lost_reason']);
        $b = $this->deal('+971501230003', $lost, 'Booked elsewhere last minute');
        $this->assertSame('Other: Booked elsewhere last minute', $this->enquiry($b)['lost_reason']);

        $p = $this->pipeline();
        $this->assertSame([['reason' => 'Booked elsewhere last minute', 'deals' => 1]], $p['typed_reasons']);
        $this->assertSame(1, collect($p['lost_reasons'])->firstWhere('name', 'Price too high')['deals']);

        // Other switched off: only the listed reasons.
        $this->save($p, ['other' => false])->assertOk()->assertJsonPath('data.other', false);
        $c = (string) $this->postJson('/api/v1/contacts', ['phone' => '+971501230004'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/contacts/{$c}/stage", ['stage_id' => $lost, 'version' => 0, 'reason' => 'Something else'])->assertUnprocessable()
            ->assertJsonPath('error.details.fields.reason.0', 'Choose one of the lost reasons.');
        $this->postJson("/api/v1/contacts/{$c}/stage", ['stage_id' => $lost, 'version' => 0, 'reason' => 'Other'])->assertUnprocessable();
    }

    public function test_reasons_rename_remove_and_promote_update_the_deals_that_use_them(): void
    {
        $p = $this->pipeline();
        $lost = $p['lost']['id'];
        $a = $this->deal('+971501230005', $lost, 'Price too high');
        $b = $this->deal('+971501230006', $lost, 'Not a real enquiry');
        $c = $this->deal('+971501230007', $lost, 'Went with a friend');
        $d = $this->deal('+971501230008', $lost, 'Chose another company');

        $reasons = collect($p['lost_reasons'])->keyBy('name');
        $list = [
            ['id' => $reasons['Price too high']['id'], 'name' => 'Too expensive'],          // renamed
            ['id' => $reasons['No reply from the customer']['id'], 'name' => 'No reply from the customer'],
            ['name' => 'Went with a friend'],                                                  // made a reason
            // "Not a real enquiry" removed and moved; "Chose another company" removed and kept
        ];
        $this->save($p, [
            'lost_reasons' => $list,
            'reason_moves' => [$reasons['Not a real enquiry']['id'] => 'No reply from the customer'],
            'promote' => ['Went with a friend'],
        ])->assertOk()->assertJsonPath('data.last_changed.lost_reasons.by', $this->owner->user->name);

        $this->assertSame('Too expensive', $this->enquiry($a)['lost_reason']);
        $this->assertSame('No reply from the customer', $this->enquiry($b)['lost_reason']);
        $this->assertSame('Went with a friend', $this->enquiry($c)['lost_reason']);
        $this->assertSame('Chose another company', $this->enquiry($d)['lost_reason']);
        $p = $this->pipeline();
        $this->assertSame(['Too expensive', 'No reply from the customer', 'Went with a friend'], array_column($p['lost_reasons'], 'name'));
        $this->assertSame([['reason' => 'Chose another company', 'deals' => 1]], $p['retired_reasons']);
        $this->assertSame([], $p['typed_reasons']);

        // Names are unique and never "Other"; at least one reason or Other must stay.
        $this->save($p, ['lost_reasons' => [['name' => 'Other']]])->assertUnprocessable();
        $this->save($p, ['lost_reasons' => [['name' => 'X'], ['name' => 'x']]])->assertUnprocessable();
        $this->save($p, ['lost_reasons' => [], 'other' => false])->assertUnprocessable();
    }

    public function test_only_owners_and_admins_save_and_everyone_who_sees_contacts_reads(): void
    {
        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Agent));
        $p = $this->pipeline();
        $this->save($p)->assertForbidden();
    }
}
