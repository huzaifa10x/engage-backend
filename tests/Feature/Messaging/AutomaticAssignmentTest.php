<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Access\SystemRole;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Inbox and CRM handoff II.3 and II.4: every new chat is assigned automatically to an available agent
 * (status Available and active in the last 10 minutes), the contact owner first, then whoever has the
 * fewest chats waiting; nobody available = Unassigned until someone becomes available; the first
 * reply claims; one notification for the assignee; Away after 30 minutes idle and on sign-out.
 */
final class AutomaticAssignmentTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private TenantMembership $aisha;

    private TenantMembership $muhammad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->aisha = $this->addMember($this->tenant, SystemRole::Admin);
        $this->muhammad = $this->addMember($this->tenant, SystemRole::Admin);
        $this->connectNumber($this->tenant);
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '971501234567']], 'messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(5))]]])]);
        // The owner is away: only the two agents take chats in these tests.
        $this->actingAsMember($this->owner);
        $this->putJson('/api/v1/me/availability', ['status' => 'away'])->assertOk();
    }

    private function active(TenantMembership $member): void
    {
        $this->actingAsMember($member);
        $this->postJson('/api/v1/me/activity')->assertOk();
    }

    private function writes(string $waId, string $text = 'Hi, is the Patrol free?'): Conversation
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(['text' => ['body' => $text], 'timestamp' => (string) now()->timestamp], waId: $waId, bsuid: null)))->assertOk();

        return $this->tenantContext()->bypass(fn () => Conversation::query()->whereIn('contact_id', Contact::query()->where('wa_id', $waId)->select('id'))->firstOrFail());
    }

    /** @return list<string> */
    private function reasons(Conversation $chat): array
    {
        return $this->tenantContext()->bypass(fn () => DB::table('timeline_events')->where('subject_id', $chat->id)->where('type', 'conversation.assigned')
            ->orderBy('occurred_at')->get()->map(fn ($e) => (string) (json_decode((string) $e->data, true)['reason'] ?? ''))->all());
    }

    private function notifications(TenantMembership $m): int
    {
        return $this->tenantContext()->run($this->tenant, fn () => MemberNotification::query()->where('membership_id', $m->id)->where('type', 'assigned')->count());
    }

    public function test_a_new_chat_goes_to_the_available_agent_with_fewer_chats_waiting(): void
    {
        $this->active($this->aisha);
        $this->active($this->muhammad);
        $first = $this->writes('971501110001');
        $second = $this->writes('971501110002');

        $this->assertNotSame($first->assigned_membership_id, $second->assigned_membership_id, 'the second chat goes to the agent with fewer waiting');
        $this->assertContains($first->assigned_membership_id, [$this->aisha->id, $this->muhammad->id]);
        $this->assertSame(['available_agent'], $this->reasons($first));
        $this->assertSame(1, $this->notifications($this->aisha));
        $this->assertSame(1, $this->notifications($this->muhammad));
        $this->assertSame(0, $this->notifications($this->owner));
    }

    public function test_an_agent_idle_for_15_minutes_gets_no_new_chats_and_waiting_chats_go_out_when_one_is_available(): void
    {
        $this->active($this->aisha);
        $this->travel(15)->minutes();
        $chat = $this->writes('971501110003');
        $this->assertNull($chat->assigned_membership_id, 'Available but not active: waits in Unassigned');

        $this->active($this->muhammad);   // becomes available: the waiting chat goes to him
        $chat = $this->tenantContext()->bypass(fn () => $chat->fresh());
        $this->assertSame($this->muhammad->id, $chat->assigned_membership_id);
        $this->assertSame(['became_available'], $this->reasons($chat));
    }

    public function test_a_returning_customer_goes_to_their_contact_owner_and_covering_never_changes_it(): void
    {
        $this->active($this->aisha);
        $this->active($this->muhammad);
        $this->tenantContext()->run($this->tenant, fn () => Contact::query()->create(['wa_id' => '971501110004', 'owner_membership_id' => $this->muhammad->id]));
        // Muhammad already has more chats waiting, but he is the contact owner.
        $this->writes('971501110005');
        $this->writes('971501110006');
        $chat = $this->writes('971501110004');
        $this->assertSame($this->muhammad->id, $chat->assigned_membership_id);
        $this->assertSame(['contact_owner'], $this->reasons($chat));

        // Away: the owner's customer goes to someone else, and the contact owner stays Muhammad.
        $this->actingAsMember($this->muhammad);
        $this->putJson('/api/v1/me/availability', ['status' => 'away'])->assertOk()->assertJsonPath('data.available', false);
        $other = $this->writes('971501110007');
        $this->tenantContext()->run($this->tenant, fn () => Contact::query()->where('wa_id', '971501110007')->update(['owner_membership_id' => $this->muhammad->id]));
        $this->assertSame($this->aisha->id, $other->assigned_membership_id);
    }

    public function test_the_first_reply_claims_an_unassigned_chat_without_a_notification(): void
    {
        $chat = $this->writes('971501110008');   // nobody active: Unassigned
        $this->assertNull($chat->assigned_membership_id);

        $this->actingAsMember($this->aisha);
        $this->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'body' => 'Yes, it is!'])->assertStatus(202);
        $chat = $this->tenantContext()->bypass(fn () => $chat->fresh());
        $this->assertSame($this->aisha->id, $chat->assigned_membership_id);
        $this->assertSame(['first_reply'], $this->reasons($chat));
        $this->assertSame(0, $this->notifications($this->aisha));

        // Taking someone else's chat is logged as a reassign.
        $this->actingAsMember($this->muhammad);
        $this->patchJson("/api/v1/conversations/{$chat->id}", ['assigned_membership_id' => $this->muhammad->id, 'expected_assigned_membership_id' => $this->aisha->id])->assertOk();
        $this->assertSame(['first_reply', 'taken'], $this->reasons($chat));
    }

    public function test_away_after_30_minutes_without_activity_and_on_sign_out(): void
    {
        $this->active($this->aisha);
        $this->travel(31)->minutes();
        $this->artisan('engage:presence:sweep')->assertSuccessful();
        $this->actingAsMember($this->aisha);
        $this->getJson('/api/v1/me/availability')->assertJsonPath('data.status', 'away')->assertJsonPath('data.away_reason', 'idle');
        $this->assertSame(1, $this->tenantContext()->run($this->tenant, fn () => MemberNotification::query()->where('membership_id', $this->aisha->id)->where('type', 'presence')->count()));

        $this->putJson('/api/v1/me/availability', ['status' => 'available'])->assertJsonPath('data.available', true);
        $this->getJson('/api/v1/team/availability')->assertOk();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->tenantContext()->run($this->tenant, fn () => $this->assertSame('signed_out', TenantMembership::query()->find($this->aisha->id)?->away_reason));
    }
}
