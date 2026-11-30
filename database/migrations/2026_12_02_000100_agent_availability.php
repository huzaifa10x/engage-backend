<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Available / Away (Inbox and CRM handoff II.3). An agent gets new chats only when set to Available
 * AND active in engageX in the last 10 minutes (desktop or phone). After 30 minutes without activity
 * they are set to Away automatically, and told why. Everyone starts as Available.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_memberships', function (Blueprint $table) {
            $table->string('availability', 10)->default('available');   // available | away
            $table->string('away_reason', 12)->nullable();               // manual | idle | signed_out
            $table->timestampTz('availability_changed_at')->nullable();
            $table->timestampTz('last_active_at')->nullable();
        });
        DB::statement("ALTER TABLE tenant_memberships ADD CONSTRAINT tenant_memberships_availability_check CHECK (availability IN ('available','away'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tenant_memberships DROP CONSTRAINT IF EXISTS tenant_memberships_availability_check');
        Schema::table('tenant_memberships', fn (Blueprint $table) => $table->dropColumn(['availability', 'away_reason', 'availability_changed_at', 'last_active_at']));
    }
};
