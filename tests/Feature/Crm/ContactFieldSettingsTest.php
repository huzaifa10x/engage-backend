<?php

declare(strict_types=1);

namespace Tests\Feature\Crm;

use App\Domain\Access\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Tests\TestCase;

/**
 * Settings › Contact fields (Inbox and CRM handoff VI.3): group, help text, Required (shown as Missing,
 * never blocks saving), Show in Inbox, field order, how many contacts have a value, type fixed after
 * saving, removed dropdown options cleared from contacts, Owners and Admins only, "Last changed by".
 */
final class ContactFieldSettingsTest extends TestCase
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
    }

    public function test_fields_have_group_help_required_inbox_and_an_order(): void
    {
        $car = $this->postJson('/api/v1/contact-fields', [
            'label' => 'Preferred car', 'type' => 'select', 'options' => ['Patrol', 'Yaris', 'Corolla'],
            'group' => 'Rental details', 'help' => 'The car they asked about', 'required' => true, 'show_in_inbox' => true,
        ])->assertCreated()
            ->assertJsonPath('data.group', 'Rental details')->assertJsonPath('data.required', true)->assertJsonPath('data.show_in_inbox', true)
            ->json('data.id');
        $company = $this->postJson('/api/v1/contact-fields', ['label' => 'Company'])->assertCreated()
            ->assertJsonPath('data.required', false)->assertJsonPath('data.show_in_inbox', false)->json('data.id');
        $deposit = $this->postJson('/api/v1/contact-fields', ['label' => 'Deposit paid', 'type' => 'boolean'])->assertCreated()->json('data.id');

        // New fields go to the end; the order can change.
        $this->assertSame([$car, $company, $deposit], array_column($this->getJson('/api/v1/contact-fields')->json('data'), 'id'));
        $this->putJson('/api/v1/contact-fields/order', ['ids' => [$deposit, $car, $company]])->assertOk();
        $this->assertSame([$deposit, $car, $company], array_column($this->getJson('/api/v1/contact-fields')->json('data'), 'id'));
        $this->putJson('/api/v1/contact-fields/order', ['ids' => [$deposit, $car]])->assertUnprocessable();

        // Required never blocks saving a contact.
        $this->postJson('/api/v1/contacts', ['phone' => '+971501112233'])->assertCreated();
        $this->postJson('/api/v1/contacts', ['phone' => '+971501112244', 'attributes' => ['preferred_car' => 'Yaris']])->assertCreated();
        $fields = collect($this->getJson('/api/v1/contact-fields')->json('data'))->keyBy('id');
        $this->assertSame(1, $fields[$car]['contacts']);
        $this->assertSame(0, $fields[$company]['contacts']);
        $this->getJson('/api/v1/contact-fields')->assertJsonPath('meta.last_changed.by', $this->owner->user->name)->assertJsonPath('meta.contacts', 2);
    }

    public function test_the_type_never_changes_and_removed_options_are_cleared(): void
    {
        $car = $this->postJson('/api/v1/contact-fields', ['label' => 'Car', 'type' => 'select', 'options' => ['Patrol', 'Yaris']])->assertCreated()->json('data.id');
        $contact = $this->postJson('/api/v1/contacts', ['phone' => '+971501112255', 'attributes' => ['car' => 'Yaris']])->assertCreated()->json('data.id');

        $this->patchJson("/api/v1/contact-fields/{$car}", ['type' => 'text'])->assertUnprocessable();
        $this->patchJson("/api/v1/contact-fields/{$car}", ['label' => 'Car model', 'options' => ['Patrol', 'Corolla']])->assertOk()
            ->assertJsonPath('data.label', 'Car model')->assertJsonPath('data.key', 'car');
        $this->assertArrayNotHasKey('car', (array) $this->getJson("/api/v1/contacts/{$contact}")->json('data.attributes'));
    }

    public function test_only_owners_and_admins_manage_fields(): void
    {
        $this->actingAsMember($this->addMember($this->tenant, SystemRole::Agent));
        $this->getJson('/api/v1/contact-fields')->assertOk();
        $this->postJson('/api/v1/contact-fields', ['label' => 'Company'])->assertForbidden();
    }
}
