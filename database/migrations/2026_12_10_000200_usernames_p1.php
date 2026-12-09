<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Usernames and BSUID (P1).
 *
 *  • contact_phone_sightings: when each business number last had the customer's phone from
 *    WhatsApp. For customers with a username, Meta shares the phone with a number only within
 *    30 days of a chat on that same number: a chat on number A doesn't bring it back on number B.
 *  • contact_reviews.reason phone_conflict: one BSUID with two different phones is never merged
 *    automatically, a manager decides.
 *  • The workspace's own @username, per number (Settings › Numbers): its state at Meta and every
 *    change (Meta allows 2 per 14 days, 10 for a reserved name).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_phone_sightings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('contact_id');
            $table->uuid('phone_number_id');
            $table->timestampTz('last_seen_at');
            $table->unique(['contact_id', 'phone_number_id']);
        });
        TenantSchema::tenantForeign('contact_phone_sightings', 'contact_id', 'contacts', 'CASCADE');
        TenantSchema::tenantForeign('contact_phone_sightings', 'phone_number_id', 'phone_numbers', 'CASCADE');
        TenantSchema::enableRls('contact_phone_sightings');
        // Chats of the last 30 days had the phone (it was always shared before usernames).
        DB::statement(<<<'SQL'
            INSERT INTO contact_phone_sightings (id, tenant_id, contact_id, phone_number_id, last_seen_at)
            SELECT gen_random_uuid(), cv.tenant_id, cv.contact_id, cv.phone_number_id, max(cv.last_inbound_at)
            FROM conversations cv JOIN contacts c ON c.id = cv.contact_id
            WHERE c.wa_id IS NOT NULL AND cv.last_inbound_at IS NOT NULL
            GROUP BY cv.tenant_id, cv.contact_id, cv.phone_number_id
            ON CONFLICT DO NOTHING
        SQL);

        DB::statement('ALTER TABLE contact_reviews DROP CONSTRAINT IF EXISTS contact_reviews_reason_check');
        TenantSchema::check('contact_reviews', 'contact_reviews_reason_check', "reason IN ('invalid_number','possible_duplicate','phone_conflict')");

        Schema::table('phone_numbers', function (Blueprint $table) {
            $table->string('business_username', 40)->nullable();
            $table->string('business_username_status', 12)->nullable();     // reserved | approved | revoked (null: none)
            $table->timestampTz('business_username_checked_at')->nullable();
        });
        Schema::create('business_username_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('phone_number_id');
            $table->string('username', 40);
            $table->boolean('reserved')->default(false);   // a name Meta suggested (10 changes per 14 days)
            $table->string('status', 12)->nullable();
            $table->uuid('membership_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['phone_number_id', 'created_at']);
        });
        TenantSchema::tenantForeign('business_username_changes', 'phone_number_id', 'phone_numbers', 'CASCADE');
        TenantSchema::enableRls('business_username_changes');
        // Username changes are written to the settings log (page "numbers").
        DB::statement('ALTER TABLE settings_changes DROP CONSTRAINT IF EXISTS settings_changes_page_check');
        TenantSchema::check('settings_changes', 'settings_changes_page_check', "page IN ('stages','lost_reasons','fields','hours','numbers')");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM settings_changes WHERE page = 'numbers'");
        DB::statement('ALTER TABLE settings_changes DROP CONSTRAINT IF EXISTS settings_changes_page_check');
        TenantSchema::check('settings_changes', 'settings_changes_page_check', "page IN ('stages','lost_reasons','fields','hours')");
        Schema::dropIfExists('business_username_changes');
        Schema::table('phone_numbers', fn (Blueprint $table) => $table->dropColumn(['business_username', 'business_username_status', 'business_username_checked_at']));
        DB::statement("DELETE FROM contact_reviews WHERE reason = 'phone_conflict'");
        DB::statement('ALTER TABLE contact_reviews DROP CONSTRAINT IF EXISTS contact_reviews_reason_check');
        TenantSchema::check('contact_reviews', 'contact_reviews_reason_check', "reason IN ('invalid_number','possible_duplicate')");
        Schema::dropIfExists('contact_phone_sightings');
    }
};
