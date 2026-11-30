<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inbox and CRM handoff VIII: three owners and the chat's pinned deal.
 *  - Assigned to: the chat's assignee (conversations.assigned_membership_id, unchanged).
 *  - Contact owner: contacts.owner_membership_id. Where a contact has none, it takes the assignee of
 *    its most recently active chat (VIII.2); from now on the first assignment sets it.
 *  - Deal owner: enquiries.owner_membership_id (unchanged).
 *  - The deal an agent pinned on a chat (the panel's active deal).
 *  - When the contact last got a marketing campaign message, filled from campaign send logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->uuid('pinned_enquiry_id')->nullable();
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->timestampTz('last_marketing_at')->nullable();
        });

        DB::transaction(function () {
            DB::statement("SELECT set_config('app.rls_bypass', 'on', true)");
            DB::statement(<<<'SQL'
                UPDATE contacts c SET owner_membership_id = x.assigned_membership_id
                FROM (SELECT DISTINCT ON (contact_id) contact_id, assigned_membership_id
                      FROM conversations WHERE assigned_membership_id IS NOT NULL
                      ORDER BY contact_id, last_message_at DESC NULLS LAST) x
                WHERE c.id = x.contact_id AND c.owner_membership_id IS NULL
            SQL);
            DB::statement(<<<'SQL'
                UPDATE contacts c SET last_marketing_at = x.at
                FROM (SELECT r.contact_id, max(r.updated_at) AS at FROM campaign_recipients r
                      JOIN campaigns k ON k.id = r.campaign_id
                      WHERE r.status = 'queued' AND upper(coalesce(k.template_category, '')) = 'MARKETING'
                      GROUP BY r.contact_id) x
                WHERE c.id = x.contact_id
            SQL);
            DB::statement("SELECT set_config('app.rls_bypass', 'off', true)");
        });
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('last_marketing_at'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('pinned_enquiry_id'));
    }
};
