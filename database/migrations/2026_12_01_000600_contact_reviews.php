<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One number, one customer (Inbox and CRM handoff VI.1 and VIII.2). The phone clean-up merges exact
 * duplicates by itself; what it can't be sure of waits here for an Owner or Admin: a stored number
 * that can't be converted to international format, or two contacts that look like the same person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('contact_id');
            $table->uuid('other_contact_id')->nullable();
            $table->string('reason', 20);                 // invalid_number | possible_duplicate
            $table->string('detail', 190)->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolution', 10)->nullable();  // merged | kept | fixed
            $table->uuid('resolved_by_membership_id')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'resolved_at']);
        });
        TenantSchema::check('contact_reviews', 'contact_reviews_reason_check', "reason IN ('invalid_number','possible_duplicate')");
        TenantSchema::tenantForeign('contact_reviews', 'contact_id', 'contacts', 'CASCADE');
        TenantSchema::enableRls('contact_reviews');
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_reviews');
    }
};
