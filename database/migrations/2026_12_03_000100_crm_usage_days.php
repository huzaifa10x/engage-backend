<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pilot measure "still used in week 4" (Inbox and CRM handoff XII.5): one row per agent per UAE day
 * on which they opened the CRM panel or the deal drawer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_usage_days', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('membership_id');
            $table->date('day');
            $table->string('kind', 12);   // panel | drawer
            $table->primary(['tenant_id', 'membership_id', 'day', 'kind']);
        });
        TenantSchema::check('crm_usage_days', 'crm_usage_days_kind_check', "kind IN ('panel','drawer')");
        TenantSchema::enableRls('crm_usage_days');
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_usage_days');
    }
};
