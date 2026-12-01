<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Domain\Access\SystemRole;
use App\Domain\Messaging\Enums\MessageOrigin;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ReplyState;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Business hours (Inbox and CRM handoff II.5): while closed a new chat is held, gets one away message
 * per closed period (never counted as a reply), is labelled "Closes before you open" when its window
 * ends first (the alert person is told once), and at opening time goes out by the normal rule.
 */
final class BusinessHoursRulesTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private TenantMembership $aisha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->aisha = $this->addMember($this->tenant, SystemRole::Admin);
        $this->connectNumber($this->tenant);
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '971501234567']], 'messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(5))]]])]);
        $this->actingAsMember($this->owner);
        $days = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], ['open' => true, 'from' => '09:00', 'to' => '21:00']);
        $this->putJson('/api/v1/tenant/inbox-settings', [
            'business_hours' => ['enabled' => true, 'days' => $days],
            'holidays' => [['from' => '2026-12-02', 'to' => '2026-12-03', 'name' => 'UAE National Day', 'closed' => true]],
            'away' => ['enabled' => true],
            'alert_membership_id' => $this->owner->id,
        ])->assertOk()->assertJsonPath('data.last_changed.by', $this->owner->user->name);
        $this->putJson('/api/v1/me/availability', ['status' => 'away'])->assertOk();
    }

    private function at(string $dubai): void
    {
        $this->travelTo(Carbon::parse($dubai, 'Asia/Dubai'));
    }

    private function writes(string $text): Conversation
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(['text' => ['body' => $text], 'timestamp' => (string) now()->timestamp], bsuid: null)))->assertOk();

        return $this->tenantContext()->bypass(fn () => Conversation::query()->firstOrFail());
    }

    /** @return list<string> */
    private function awayMessages(): array
    {
        return $this->tenantContext()->bypass(fn () => Message::query()->where('origin', MessageOrigin::Automation->value)->pluck('body')->map(fn ($b) => (string) $b)->all());
    }

    public function test_a_chat_the_night_before_a_two_day_holiday(): void
    {
        $this->at('2026-12-01 22:30');
        $this->tenantContext()->run($this->tenant, fn () => TenantMembership::query()->whereKey($this->aisha->id)->update(['last_active_at' => now()]));   // Available and active: still held
        $chat = $this->writes('Is the Patrol free this weekend?');

        $this->assertNull($chat->assigned_membership_id, 'held until opening');
        $this->assertSame('2026-12-04T05:00:00+00:00', $chat->held_until?->toIso8601String());   // Friday 09:00 UAE
        $this->assertSame(ReplyState::NEEDS_REPLY, $chat->reply_state, 'the away message is not a reply');
        $away = $this->awayMessages();
        $this->assertCount(1, $away);
        $this->assertStringContainsString('will reply on Friday 4 Dec at 09:00', $away[0]);
        $this->assertStringContainsString('Sara', $away[0]);

        // Closes before you open: the label, and one alert for the alert person.
        $this->getJson("/api/v1/conversations/{$chat->id}")->assertJsonPath('data.closes_before_open', true);
        $alerts = fn () => $this->tenantContext()->run($this->tenant, fn () => MemberNotification::query()->where('membership_id', $this->owner->id)->where('type', 'window_alert')->count());
        $this->assertSame(1, $alerts());

        // The line above the Inbox.
        $this->getJson('/api/v1/inbox/hours-status')->assertOk()
            ->assertJsonPath('data.open', false)->assertJsonPath('data.special', null)
            ->assertJsonPath('data.opens_label', 'on Friday 4 Dec at 09:00')->assertJsonPath('data.away_on', true)
            ->assertJsonPath('data.waiting', 1)->assertJsonPath('data.closes_before_open', 1);

        // A second message in the same closed period: no second away message, no second alert.
        $this->at('2026-12-02 10:00');
        $this->writes('Hello?');
        $this->assertCount(1, $this->awayMessages());
        $this->assertSame(1, $alerts());
        $this->getJson('/api/v1/inbox/hours-status')->assertJsonPath('data.special', 'UAE National Day');

        // Opening time: held chats go out by the normal rule.
        $this->at('2026-12-04 09:00');
        $this->tenantContext()->run($this->tenant, fn () => TenantMembership::query()->whereKey($this->aisha->id)->update(['last_active_at' => now()]));
        $this->artisan('engage:inbox:release-held')->assertSuccessful();
        $chat = $this->tenantContext()->bypass(fn () => $chat->fresh());
        $this->assertSame($this->aisha->id, $chat?->assigned_membership_id);
        $this->assertNull($chat?->held_until);
        $this->getJson('/api/v1/inbox/hours-status')->assertJsonPath('data.open', true);
    }

    public function test_no_away_message_after_a_teammate_wrote_and_none_while_open(): void
    {
        $this->at('2026-12-01 20:00');
        $chat = $this->writes('Hi');
        $this->assertSame([], $this->awayMessages(), 'open: no away message');
        $this->at('2026-12-01 20:50');
        $this->actingAsMember($this->aisha);
        $this->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'body' => 'Hi Sara, one moment'])->assertStatus(202);

        $this->at('2026-12-01 21:10');
        $this->writes('Still there?');
        $this->assertSame([], $this->awayMessages(), 'a teammate wrote in the last 30 minutes');

        $this->at('2026-12-01 21:40');
        $this->writes('Hello?');
        $this->assertCount(1, $this->awayMessages(), 'more than 30 minutes later: the away message goes');
    }

    public function test_split_shifts_special_hours_and_check_a_time(): void
    {
        $days = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], ['open' => true, 'from' => '09:00', 'to' => '13:00', 'from2' => '16:00', 'to2' => '21:00']);
        $this->putJson('/api/v1/tenant/inbox-settings', ['business_hours' => ['enabled' => true, 'days' => $days],
            'holidays' => [['from' => '2026-12-10', 'to' => '2026-12-10', 'name' => 'Short day', 'closed' => false, 'open_from' => '10:00', 'open_to' => '12:00']]])->assertOk();

        $check = fn (string $at) => $this->getJson('/api/v1/tenant/inbox-settings/check?at='.urlencode(Carbon::parse($at, 'Asia/Dubai')->toIso8601String()))->assertOk()->json('data');
        $this->assertTrue($check('2026-12-08 10:00')['open']);
        $break = $check('2026-12-08 14:00');
        $this->assertFalse($break['open']);
        $this->assertSame('today at 16:00', $break['opens_label']);
        $this->assertStringContainsString('will reply today at 16:00', (string) $break['away_message']);
        $this->assertTrue($break['window_survives']);
        $this->assertFalse($check('2026-12-10 13:00')['open'], 'special hours replace the week');
        $this->assertTrue($check('2026-12-10 11:00')['open']);

        // A break must come after the first range; special hours need a time range when open.
        $bad = $days;
        $bad['mon'] = ['open' => true, 'from' => '09:00', 'to' => '13:00', 'from2' => '12:00', 'to2' => '21:00'];
        $this->putJson('/api/v1/tenant/inbox-settings', ['business_hours' => ['enabled' => true, 'days' => $bad]])->assertUnprocessable();
        $this->putJson('/api/v1/tenant/inbox-settings', ['holidays' => [['from' => '2026-12-10', 'closed' => false]]])->assertUnprocessable();
    }
}
