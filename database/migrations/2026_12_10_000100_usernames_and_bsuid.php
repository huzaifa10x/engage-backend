<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Usernames and BSUID (P0). The BSUID is the customer's main ID; the phone (wa_id) is an extra
 * that may be missing. A BSUID belongs to one business portfolio, so:
 *
 *  • phone_numbers.portfolio_id: the number's business portfolio (its WhatsApp account's
 *    meta_business_id), so matching and the portfolio guard never cross portfolios.
 *  • contacts.bsuid_portfolio_id: the portfolio the BSUID belongs to. The BSUID is unique per
 *    (workspace, portfolio, bsuid): contacts belong to a workspace, and one portfolio (engageX's
 *    own numbers) can serve several workspaces.
 *  • contacts.phone_source: webhook | contact_request | import | manual.
 *  • contacts.username_seen_at, bsuid_history (previous BSUIDs, never sent to again).
 *  • message_status_events.participant_user_id: a group member's BSUID
 *    (recipient_participant_user_id); the phone-based participant ID is missing for username users.
 *
 * contacts.wa_id stays the phone column (the brief's wa_phone): nullable, unique per workspace
 * when present. parent_bsuid already exists and is stored only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_numbers', function (Blueprint $table) {
            $table->string('portfolio_id', 32)->nullable();
            $table->index('portfolio_id');
        });
        DB::statement('UPDATE phone_numbers p SET portfolio_id = w.meta_business_id FROM waba_accounts w WHERE w.id = p.waba_account_id AND w.meta_business_id IS NOT NULL');

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('bsuid_portfolio_id', 32)->nullable();
            $table->string('phone_source', 16)->nullable();
            $table->timestampTz('username_seen_at')->nullable();
            $table->jsonb('bsuid_history')->nullable();
        });
        TenantSchema::check('contacts', 'contacts_phone_source_check', "phone_source IS NULL OR phone_source IN ('webhook','contact_request','import','manual')");

        // Existing phones: where they came from, as far as the contact's source tells.
        DB::statement("UPDATE contacts SET phone_source = CASE WHEN source = 'import' THEN 'import' WHEN source IN ('manual','api') THEN 'manual' ELSE 'webhook' END WHERE wa_id IS NOT NULL");
        // Existing BSUIDs: the portfolio of the number the contact chatted on first.
        DB::statement(<<<'SQL'
            UPDATE contacts c SET bsuid_portfolio_id = sub.portfolio_id
            FROM (
                SELECT DISTINCT ON (cv.contact_id) cv.contact_id, p.portfolio_id
                FROM conversations cv JOIN phone_numbers p ON p.id = cv.phone_number_id
                WHERE p.portfolio_id IS NOT NULL
                ORDER BY cv.contact_id, cv.created_at
            ) sub
            WHERE sub.contact_id = c.id AND c.bsuid IS NOT NULL
        SQL);

        DB::statement('DROP INDEX IF EXISTS contacts_tenant_bsuid_unique');
        DB::statement("CREATE UNIQUE INDEX contacts_tenant_portfolio_bsuid_unique ON contacts (tenant_id, coalesce(bsuid_portfolio_id, ''), bsuid) WHERE bsuid IS NOT NULL");
        DB::statement('CREATE INDEX contacts_bsuid_idx ON contacts (bsuid) WHERE bsuid IS NOT NULL');
        // Search: name, profile name, phone and @username.
        DB::statement('DROP INDEX IF EXISTS contacts_search_idx');
        DB::statement("CREATE INDEX contacts_search_idx ON contacts USING gin ((coalesce(name,'') || ' ' || coalesce(profile_name,'') || ' ' || coalesce(wa_id,'') || ' ' || coalesce(username,'')) gin_trgm_ops)");

        Schema::table('message_status_events', function (Blueprint $table) {
            $table->string('participant_user_id', 160)->nullable();
            $table->index(['message_id', 'participant_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('message_status_events', function (Blueprint $table) {
            $table->dropIndex(['message_id', 'participant_user_id']);
            $table->dropColumn('participant_user_id');
        });
        DB::statement('DROP INDEX IF EXISTS contacts_search_idx');
        DB::statement("CREATE INDEX contacts_search_idx ON contacts USING gin ((coalesce(name,'') || ' ' || coalesce(profile_name,'') || ' ' || coalesce(wa_id,'')) gin_trgm_ops)");
        DB::statement('DROP INDEX IF EXISTS contacts_bsuid_idx');
        DB::statement('DROP INDEX IF EXISTS contacts_tenant_portfolio_bsuid_unique');
        DB::statement('CREATE UNIQUE INDEX contacts_tenant_bsuid_unique ON contacts (tenant_id, bsuid) WHERE bsuid IS NOT NULL');
        DB::statement('ALTER TABLE contacts DROP CONSTRAINT IF EXISTS contacts_phone_source_check');
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['bsuid_portfolio_id', 'phone_source', 'username_seen_at', 'bsuid_history']));
        Schema::table('phone_numbers', function (Blueprint $table) {
            $table->dropIndex(['portfolio_id']);
            $table->dropColumn('portfolio_id');
        });
    }
};
