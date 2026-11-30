<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Consent per WhatsApp number (Inbox and CRM handoff VI.2 and VIII.2). Each contact's existing consent
 * is copied to the number(s) it chats with; a contact with no chat yet (an import, a form) gets it on
 * every number of the workspace, which is one business. The ledger records the number from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->uuid('contact_id');
            $table->uuid('phone_number_id');
            $table->string('state', 10);
            $table->string('source', 24)->nullable();
            $table->string('detail', 190)->nullable();
            $table->uuid('membership_id')->nullable();
            $table->timestampTz('changed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['contact_id', 'phone_number_id']);
            $table->index(['tenant_id', 'phone_number_id', 'state']);
        });
        TenantSchema::check('contact_consents', 'contact_consents_state_check', "state IN ('opted_in','opted_out','unknown')");
        TenantSchema::tenantForeign('contact_consents', 'contact_id', 'contacts', 'CASCADE');
        TenantSchema::tenantForeign('contact_consents', 'phone_number_id', 'phone_numbers', 'CASCADE');
        TenantSchema::enableRls('contact_consents');

        Schema::table('consent_events', function (Blueprint $table) {
            $table->uuid('phone_number_id')->nullable();
        });

        DB::transaction(function () {
            DB::statement("SELECT set_config('app.rls_bypass', 'on', true)");
            $source = "(SELECT e.source FROM consent_events e WHERE e.contact_id = c.id AND e.action IN ('opted_in','opted_out') ORDER BY e.created_at DESC LIMIT 1)";
            $at = "CASE c.consent_state WHEN 'opted_in' THEN coalesce(c.opted_in_at, c.updated_at) ELSE coalesce(c.opted_out_at, c.updated_at) END";
            // The numbers the contact chats with.
            DB::statement(<<<SQL
                INSERT INTO contact_consents (id, tenant_id, contact_id, phone_number_id, state, source, changed_at, created_at, updated_at)
                SELECT gen_random_uuid(), c.tenant_id, c.id, v.phone_number_id, c.consent_state, {$source}, {$at}, now(), now()
                FROM contacts c JOIN (SELECT DISTINCT contact_id, phone_number_id FROM conversations) v ON v.contact_id = c.id
                WHERE c.consent_state IN ('opted_in','opted_out')
                ON CONFLICT (contact_id, phone_number_id) DO NOTHING
            SQL);
            // No chat yet: every number of the workspace.
            DB::statement(<<<SQL
                INSERT INTO contact_consents (id, tenant_id, contact_id, phone_number_id, state, source, changed_at, created_at, updated_at)
                SELECT gen_random_uuid(), c.tenant_id, c.id, p.id, c.consent_state, {$source}, {$at}, now(), now()
                FROM contacts c JOIN phone_numbers p ON p.tenant_id = c.tenant_id
                WHERE c.consent_state IN ('opted_in','opted_out') AND NOT EXISTS (SELECT 1 FROM conversations v WHERE v.contact_id = c.id)
                ON CONFLICT (contact_id, phone_number_id) DO NOTHING
            SQL);
            DB::statement("SELECT set_config('app.rls_bypass', 'off', true)");
        });
    }

    public function down(): void
    {
        Schema::table('consent_events', fn (Blueprint $table) => $table->dropColumn('phone_number_id'));
        Schema::dropIfExists('contact_consents');
    }
};
