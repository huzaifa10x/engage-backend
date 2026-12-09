<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings › Numbers (Connect own number), step 5: each own number is assigned to its own
 * workspace, so the numbers of one WhatsApp account in engageX's portfolio can serve different
 * workspaces. Each workspace gets its own waba_accounts row for that account (connection_type
 * own); signup (popup) accounts stay one workspace per WhatsApp account.
 *
 * admin_alerts: the Super Admin's in-app alerts (the bell), next to the email the daily check sends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waba_accounts', function (Blueprint $table) {
            $table->dropUnique(['waba_id']);
            $table->unique(['waba_id', 'tenant_id']);
        });
        DB::statement("CREATE UNIQUE INDEX waba_accounts_signup_waba_id_unique ON waba_accounts (waba_id) WHERE connection_type = 'signup'");

        Schema::create('admin_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('platform_admin_id')->constrained('platform_admins')->cascadeOnDelete();
            $table->string('kind', 48);
            $table->string('title', 200);
            $table->text('body');
            $table->string('path', 200)->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['platform_admin_id', 'read_at']);
        });
        TenantSchema::enableRls('admin_alerts', using: 'engage_rls_bypass()', check: 'engage_rls_bypass()');
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_alerts');
        DB::statement('DROP INDEX IF EXISTS waba_accounts_signup_waba_id_unique');
        Schema::table('waba_accounts', function (Blueprint $table) {
            $table->dropUnique(['waba_id', 'tenant_id']);
            $table->unique(['waba_id']);
        });
    }
};
