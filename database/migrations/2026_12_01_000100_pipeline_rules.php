<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Inbox and CRM handoff, IV and VIII: the workspace's own stages with exactly one Won and one Lost,
 * always last; a list of lost reasons per workspace (plus a switch for "Other"); a log of settings
 * changes ("Last changed by …"); and whether a deal's stage-entered time was estimated.
 *
 * Existing data (VIII.2), names kept as each workspace has them:
 *  - extra Won or Lost stages are merged into the first one (their deals move across) and archived;
 *    a workspace with stages but no Won or Lost gets one;
 *  - open stages keep their order, then Won, then Lost;
 *  - Lost deals without a reason get "No reason recorded"; a reason typed before the list existed is
 *    kept as "Other: …", so it shows under typed reasons and can be made a proper one;
 *  - a missing stage-entered time comes from the stage history, otherwise the deal's last update
 *    (marked estimated).
 */
return new class extends Migration
{
    /** Default reasons for every workspace (IV.3). The prototype's car-rental reason is made general. */
    private const REASONS = ['Price too high', 'Chose another company', 'No reply from the customer', 'Not available on their dates', 'Not a real enquiry'];

    public function up(): void
    {
        Schema::create('lost_reasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name', 80);
            $table->integer('position')->default(0);
            $table->timestampsTz();
            $table->index(['tenant_id', 'position']);
        });
        DB::statement('CREATE UNIQUE INDEX lost_reasons_tenant_name_unique ON lost_reasons (tenant_id, lower(name))');
        TenantSchema::enableRls('lost_reasons');

        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('lost_reason_other')->default(true);
        });

        Schema::create('settings_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('page', 20);                          // stages | lost_reasons | fields | hours
            $table->uuid('membership_id')->nullable();
            $table->string('user_name', 120)->nullable();       // as it was at the time
            $table->string('summary', 300);
            $table->timestampTz('changed_at');
            $table->index(['tenant_id', 'page', 'changed_at']);
        });
        TenantSchema::check('settings_changes', 'settings_changes_page_check', "page IN ('stages','lost_reasons','fields','hours')");
        TenantSchema::enableRls('settings_changes');

        Schema::table('enquiries', function (Blueprint $table) {
            $table->boolean('stage_entered_estimated')->default(false);
        });

        DB::transaction(function () {
            DB::statement("SELECT set_config('app.rls_bypass', 'on', true)");
            $this->oneWonOneLost();
            $this->reasons();
            $this->stageEntered();
            DB::statement("SELECT set_config('app.rls_bypass', 'off', true)");
        });

        DB::statement("CREATE UNIQUE INDEX crm_stages_one_closed_group ON crm_stages (tenant_id, \"group\") WHERE \"group\" IN ('won','lost') AND archived_at IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS crm_stages_one_closed_group');
        Schema::table('enquiries', fn (Blueprint $table) => $table->dropColumn('stage_entered_estimated'));
        Schema::dropIfExists('settings_changes');
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('lost_reason_other'));
        Schema::dropIfExists('lost_reasons');
    }

    private function oneWonOneLost(): void
    {
        $now = now();
        $tenants = DB::table('crm_stages')->whereNull('archived_at')->distinct()->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            foreach (['won' => ['Won', 'good'], 'lost' => ['Lost', 'grey']] as $group => [$name, $color]) {
                $stages = DB::table('crm_stages')->where('tenant_id', $tenantId)->whereNull('archived_at')->where('group', $group)
                    ->orderBy('position')->orderBy('created_at')->get(['id']);
                if ($stages->isEmpty()) {
                    $taken = DB::table('crm_stages')->where('tenant_id', $tenantId)->whereNull('archived_at')->whereRaw('lower(name) = lower(?)', [$name])->exists();
                    DB::table('crm_stages')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $taken ? "{$name} deal" : $name, 'color' => $color,
                        'group' => $group, 'position' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);

                    continue;
                }
                $keep = $stages->first()->id;
                $extra = $stages->skip(1)->pluck('id')->all();
                if ($extra !== []) {
                    DB::table('enquiries')->where('tenant_id', $tenantId)->whereIn('stage_id', $extra)->update(['stage_id' => $keep]);
                    DB::table('contacts')->where('tenant_id', $tenantId)->whereIn('stage_id', $extra)->update(['stage_id' => $keep]);
                    DB::table('crm_stages')->whereIn('id', $extra)->update(['archived_at' => $now, 'updated_at' => $now]);
                }
            }

            // Open stages in their order, then Won, then Lost.
            $ordered = DB::table('crm_stages')->where('tenant_id', $tenantId)->whereNull('archived_at')
                ->orderByRaw("CASE \"group\" WHEN 'open' THEN 0 WHEN 'won' THEN 1 ELSE 2 END")->orderBy('position')->orderBy('created_at')->pluck('id');
            foreach ($ordered as $i => $id) {
                DB::table('crm_stages')->where('id', $id)->update(['position' => $i + 1]);
            }
        }
    }

    private function reasons(): void
    {
        $now = now();
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach (self::REASONS as $i => $name) {
                DB::table('lost_reasons')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $name, 'position' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $lost = DB::table('crm_stages')->where('group', 'lost')->pluck('id');
        DB::table('enquiries')->whereIn('stage_id', $lost)->where(fn ($q) => $q->whereNull('lost_reason')->orWhereRaw("trim(lost_reason) = ''"))
            ->update(['lost_reason' => 'No reason recorded']);
        // A reason typed before the list existed, and not on it, is kept as typed under Other.
        DB::statement(<<<'SQL'
            UPDATE enquiries e SET lost_reason = left('Other: ' || trim(e.lost_reason), 200)
            WHERE e.lost_reason IS NOT NULL AND e.lost_reason <> 'No reason recorded' AND e.lost_reason NOT LIKE 'Other: %'
              AND NOT EXISTS (SELECT 1 FROM lost_reasons r WHERE r.tenant_id = e.tenant_id AND lower(r.name) = lower(trim(e.lost_reason)))
        SQL);
        DB::table('enquiries')->whereNotIn('stage_id', $lost)->whereNotNull('lost_reason')->update(['lost_reason' => null]);
    }

    private function stageEntered(): void
    {
        DB::statement(<<<'SQL'
            UPDATE enquiries e SET stage_changed_at = ev.changed_at
            FROM (SELECT DISTINCT ON (enquiry_id, to_stage_id) enquiry_id, to_stage_id, changed_at
                  FROM contact_stage_events WHERE enquiry_id IS NOT NULL ORDER BY enquiry_id, to_stage_id, changed_at DESC) ev
            WHERE e.stage_changed_at IS NULL AND e.stage_id IS NOT NULL AND ev.enquiry_id = e.id AND ev.to_stage_id = e.stage_id
        SQL);
        DB::statement('UPDATE enquiries SET stage_changed_at = updated_at, stage_entered_estimated = true WHERE stage_changed_at IS NULL AND stage_id IS NOT NULL');
    }
};
