<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meta's rate card from 1 Oct 2026 lists nine markets with their own rate that the seed did not
 * have (they were priced as their region, Kazakhstan as Other). The other 38 markets are unchanged.
 */
return new class extends Migration
{
    private const ROWS = [
        // market, marketing, utility, authentication, authentication-international
        ['Bangladesh', 0.0732, 0.0037, 0.0037, 0.0960],
        ['Hungary', 0.0860, 0.0350, 0.0350, null],
        ['Iraq', 0.0341, 0.0079, 0.0079, 0.1280],
        ['Kazakhstan', 0.0604, 0.0180, 0.0180, 0.1600],
        ['Morocco', 0.0414, 0.0230, 0.0230, 0.0811],
        ['Nepal', 0.0732, 0.0034, 0.0034, 0.1120],
        ['Romania', 0.0860, 0.0290, 0.0290, null],
        ['Sri Lanka', 0.0732, 0.0020, 0.0020, 0.1440],
        ['Ukraine', 0.0860, 0.0298, 0.0298, 0.0746],
    ];

    public function up(): void
    {
        DB::table('meta_rates')->insertOrIgnore(array_map(fn (array $r) => [
            'effective_from' => '2026-10-01', 'market' => $r[0], 'currency' => 'USD',
            'marketing' => $r[1], 'utility' => $r[2], 'authentication' => $r[3], 'authentication_international' => $r[4],
            'source' => 'Meta rate card, USD, from 1 Oct 2026 (added markets)',
        ], self::ROWS));
    }

    public function down(): void
    {
        DB::table('meta_rates')->where('effective_from', '2026-10-01')->whereIn('market', array_column(self::ROWS, 0))->delete();
    }
};
