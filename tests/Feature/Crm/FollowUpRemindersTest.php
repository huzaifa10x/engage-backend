<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Crm\Models\NextStep;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\MemberNotification;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Follow-up reminders (Inbox and CRM handoff V.2): one reminder when it falls due, again after a
 * reschedule, none once done; a closed window says "template needed" and opens the template picker.
 */
final class FollowUpRemindersTest extends TestCase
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
    }

    /** @return list<MemberNotification> */
    private function reminders(): array
    {
        return $this->tenantContext()->run($this->tenant, fn () => MemberNotification::query()->where('type', 'followup_due')->orderBy('created_at')->get()->all());
    }

    public function test_one_reminder_when_due_again_after_reschedule_and_template_when_the_window_closed(): void
    {
        $number = $this->connectNumber($this->tenant);
        [$step, $chat] = $this->tenantContext()->run($this->tenant, function () use ($number) {
            $contact = Contact::query()->create(['wa_id' => '971501112299', 'name' => 'Khalid']);
            $chat = Conversation::query()->create(['phone_number_id' => $number->id, 'contact_id' => $contact->id, 'last_message_at' => now()->subDays(2)]);
            $chat->forceFill(['window_expires_at' => now()->subDay()])->saveQuietly();
            $step = NextStep::query()->create(['contact_id' => $contact->id, 'type' => 'call', 'title' => 'Call about the Patrol', 'due_at' => now()->addMinutes(5), 'assigned_membership_id' => $this->owner->id]);

            return [$step, $chat];
        });

        $this->artisan('engage:followups:remind')->assertSuccessful();
        $this->assertCount(0, $this->reminders(), 'not due yet');

        $this->travel(6)->minutes();
        $this->artisan('engage:followups:remind')->assertSuccessful();
        $this->artisan('engage:followups:remind')->assertSuccessful();
        $r = $this->reminders();
        $this->assertCount(1, $r, 'one reminder');
        $this->assertSame('Follow-up due: Call about the Patrol · Khalid', $r[0]->title);
        $this->assertSame('Window closed, template needed.', $r[0]->body);
        $this->assertSame("/inbox?c={$chat->id}&compose=template", $r[0]->url);

        // Rescheduled: reminded again at the new time. Done: never again.
        $this->tenantContext()->run($this->tenant, fn () => $step->forceFill(['due_at' => now()->addMinutes(10)])->save());
        $this->travel(11)->minutes();
        $this->artisan('engage:followups:remind')->assertSuccessful();
        $this->assertCount(2, $this->reminders());
        $this->tenantContext()->run($this->tenant, fn () => $step->forceFill(['due_at' => now()->addMinutes(1), 'done_at' => now()])->save());
        $this->travel(2)->minutes();
        $this->artisan('engage:followups:remind')->assertSuccessful();
        $this->assertCount(2, $this->reminders());
    }
}
