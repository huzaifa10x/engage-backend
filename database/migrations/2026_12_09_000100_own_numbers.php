<?php

declare(strict_types=1);

use Database\Support\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connect own number (Super Admin): numbers in the engageX app's own business portfolio, which
 * Meta's signup popup refuses (error 3441128), are connected with a permanent system-user token.
 *
 *  • platform_meta_tokens: one token per portfolio. The token itself is in `secrets` (encrypted);
 *    this row keeps the pointer, a masked form and what the last check found. Platform only.
 *  • waba_accounts.connection_type: signup (the customer's own token) or own (a portfolio token).
 *  • phone_numbers: the registration lock, the test message, billing tick and blue-tick status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_meta_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('label', 120);
            $table->uuid('secret_id');
            $table->string('masked', 32);              // EAAJ…x9F2, the only form ever shown
            $table->string('meta_app_id', 32)->nullable();
            $table->string('system_user_id', 32)->nullable();
            $table->jsonb('scopes')->nullable();
            $table->jsonb('waba_ids')->nullable();     // the WhatsApp accounts the token can reach
            $table->string('status', 16)->default('ok');   // ok | failing
            $table->jsonb('last_error')->nullable();   // {message, code, at}
            $table->timestampTz('last_checked_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->timestampsTz();
        });
        TenantSchema::check('platform_meta_tokens', 'platform_meta_tokens_status_check', "status IN ('ok','failing')");
        TenantSchema::enableRls('platform_meta_tokens', using: 'engage_rls_bypass()', check: 'engage_rls_bypass()');

        Schema::table('waba_accounts', function (Blueprint $table) {
            $table->string('connection_type', 8)->default('signup');
            $table->foreignUuid('platform_token_id')->nullable()->constrained('platform_meta_tokens')->restrictOnDelete();
            $table->timestampTz('subscription_checked_at')->nullable();
        });
        TenantSchema::check('waba_accounts', 'waba_accounts_connection_type_check', "connection_type IN ('signup','own')");

        Schema::table('phone_numbers', function (Blueprint $table) {
            $table->string('oba_status', 24)->nullable();          // blue tick: NOT_STARTED | PENDING | APPROVED | REJECTED
            $table->timestampTz('register_locked_until')->nullable();
            $table->string('test_wamid', 128)->nullable()->index();
            $table->timestampTz('test_sent_at')->nullable();
            $table->timestampTz('test_delivered_at')->nullable();
            $table->timestampTz('last_webhook_at')->nullable();
            $table->uuid('billing_confirmed_by')->nullable();      // platform admin
            $table->timestampTz('billing_confirmed_at')->nullable();
            $table->jsonb('health_problems')->nullable();          // what the daily check found
            $table->timestampTz('health_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('phone_numbers', function (Blueprint $table) {
            $table->dropColumn(['oba_status', 'register_locked_until', 'test_wamid', 'test_sent_at', 'test_delivered_at', 'last_webhook_at',
                'billing_confirmed_by', 'billing_confirmed_at', 'health_problems', 'health_checked_at']);
        });
        Schema::table('waba_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('platform_token_id');
            $table->dropColumn(['connection_type', 'subscription_checked_at']);
        });
        Schema::dropIfExists('platform_meta_tokens');
    }
};
