<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings › Contact fields (Inbox and CRM handoff VI.3): each field has a group, help text, a
 * Required mark (never blocks saving; an empty value shows as Missing), a Show in Inbox switch, and a
 * place in the field order. Existing fields keep their alphabetical order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_fields', function (Blueprint $table) {
            $table->string('group', 60)->nullable();
            $table->string('help', 200)->nullable();
            $table->boolean('required')->default(false);
            $table->boolean('show_in_inbox')->default(false);
            $table->integer('position')->default(0);
        });

        DB::transaction(function () {
            DB::statement("SELECT set_config('app.rls_bypass', 'on', true)");
            DB::statement(<<<'SQL'
                UPDATE contact_fields f SET position = o.n
                FROM (SELECT id, row_number() OVER (PARTITION BY tenant_id ORDER BY lower(label), created_at) AS n FROM contact_fields) o
                WHERE o.id = f.id
            SQL);
            // A field already marked required keeps the mark.
            DB::statement("UPDATE contact_fields SET required = true WHERE (rules->>'required')::boolean IS TRUE");
            DB::statement("SELECT set_config('app.rls_bypass', 'off', true)");
        });
    }

    public function down(): void
    {
        Schema::table('contact_fields', fn (Blueprint $table) => $table->dropColumn(['group', 'help', 'required', 'show_in_inbox', 'position']));
    }
};
