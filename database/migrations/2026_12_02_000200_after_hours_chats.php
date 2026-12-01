<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business hours (Inbox and CRM handoff II.5, VIII.1): a chat that arrives while closed stores the
 * next opening time (it is held until then and handed out at opening), the opening time its away
 * message was sent before (once per closed period), and whether the "window closes before you open"
 * alert went out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestampTz('held_until')->nullable();
            $table->timestampTz('away_sent_for')->nullable();
            $table->timestampTz('window_alert_sent_at')->nullable();
            $table->index(['held_until']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn(['held_until', 'away_sent_for', 'window_alert_sent_at']));
    }
};
