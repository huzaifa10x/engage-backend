<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phone notifications are kept per workspace like everything else with a tenant_id: a workspace sees
 * only its own devices. A row saved before a workspace was chosen (tenant_id empty) stays visible to
 * its person, who is matched by user and endpoint.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::enableRls('push_subscriptions', 'engage_rls_bypass() OR tenant_id IS NULL OR tenant_id = engage_current_tenant()');
    }

    public function down(): void
    {
        DB::unprepared('DROP POLICY IF EXISTS tenant_isolation ON push_subscriptions; ALTER TABLE push_subscriptions NO FORCE ROW LEVEL SECURITY; ALTER TABLE push_subscriptions DISABLE ROW LEVEL SECURITY;');
    }
};
