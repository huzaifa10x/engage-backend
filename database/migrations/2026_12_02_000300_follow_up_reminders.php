<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Follow-up reminders (Inbox and CRM handoff V.2): when the reminder for the current due time went out. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('next_steps', function (Blueprint $table) {
            $table->timestampTz('reminded_at')->nullable();
            $table->index(['due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('next_steps', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
    }
};
