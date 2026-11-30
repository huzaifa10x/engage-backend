<?php

declare(strict_types=1);

namespace Tests\Feature\Compliance;

use App\Domain\Messaging\Enums\ConsentState;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Services\ConsentService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithWhatsapp;
use Tests\TestCase;

/**
 * Consent belongs to a WhatsApp number, not to the person (Inbox and CRM handoff VI.2): STOP on one
 * number opts out of that number only, and a campaign checks the number it sends from.
 */
final class ConsentPerNumberTest extends TestCase
{
    use InteractsWithWhatsapp;

    private Tenant $tenant;

    private TenantMembership $owner;

    private PhoneNumber $rentals;

    private PhoneNumber $jewels;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMeta();
        $this->tenant = $this->createTenant();
        $this->subscribe($this->tenant, 'pro');
        $this->owner = $this->addMember($this->tenant);
        $this->rentals = $this->connectNumber($this->tenant, '102290129340398', '106540352242922', '+971 58 549 6310');
        $this->jewels = $this->connectNumber($this->tenant, '102290129340399', '106540352242923', '+971 58 549 6311');
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => '971501234567']], 'messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(5))]]])]);
        $this->actingAsMember($this->owner);
    }

    private function writes(string $text, string $number): void
    {
        $this->postWebhook($this->webhookBody('messages', $this->inboundValue(['text' => ['body' => $text], 'timestamp' => (string) now()->timestamp], bsuid: null, phoneNumberId: $number)))->assertOk();
    }

    private function contact(): Contact
    {
        return $this->tenantContext()->run($this->tenant, fn () => Contact::query()->where('wa_id', '971501234567')->firstOrFail());
    }

    public function test_stop_on_one_number_opts_out_of_that_number_only(): void
    {
        $this->writes('Hi, is the Patrol free?', '106540352242922');
        $this->writes('Do you have gold rings?', '106540352242923');
        $this->tenantContext()->run($this->tenant, function () {
            app(ConsentService::class)->optIn($this->contact(), 'agent', 'In person', numberId: (string) $this->rentals->id);
            app(ConsentService::class)->optIn($this->contact(), 'agent', 'In person', numberId: (string) $this->jewels->id);
        });

        $this->writes('STOP', '106540352242923');

        $contact = $this->contact();
        $this->tenantContext()->run($this->tenant, function () use ($contact) {
            $this->assertFalse($contact->isOptedOut((string) $this->rentals->id));
            $this->assertTrue($contact->isOptedOut((string) $this->jewels->id));
            $this->assertNull($contact->campaignBlocker('MARKETING', false, (string) $this->rentals->id));
            $this->assertSame('Opted out', $contact->campaignBlocker('MARKETING', false, (string) $this->jewels->id));
            $this->assertSame(ConsentState::OptedIn, $contact->consent_state, 'still opted in on one number');
        });

        // The contact record shows consent per number.
        $consents = collect($this->getJson("/api/v1/contacts/{$contact->id}")->assertOk()->json('data.consents'))->keyBy('phone_number_id');
        $this->assertSame('opted_in', $consents[$this->rentals->id]['state']);
        $this->assertSame('opted_out', $consents[$this->jewels->id]['state']);
        $this->assertSame('keyword', $consents[$this->jewels->id]['source']);
    }

    public function test_a_teammate_records_consent_for_the_chats_number(): void
    {
        $this->writes('Hello', '106540352242922');
        $contact = $this->contact();
        $this->postJson("/api/v1/contacts/{$contact->id}/consent", ['state' => 'opted_in', 'method' => 'in_person', 'phone_number_id' => $this->rentals->id])->assertOk();

        $consents = collect($this->getJson("/api/v1/contacts/{$contact->id}")->json('data.consents'))->keyBy('phone_number_id');
        $this->assertSame('opted_in', $consents[$this->rentals->id]['state']);
        $this->assertSame('unknown', $consents[$this->jewels->id]['state'], 'opted in to one business is not opted in to the other');
    }
}
