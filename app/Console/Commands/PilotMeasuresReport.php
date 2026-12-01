<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Analytics\PilotMeasures;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The pilot measures (handoff XII.5) for one workspace, week by week: run it for the baseline week
 * before switching the features on, then for each pilot week.
 */
final class PilotMeasuresReport extends Command
{
    protected $signature = 'engage:pilot:measures {tenant : Workspace id or slug} {--weeks=5 : How many weeks back, one row per week}';

    protected $description = 'The pilot measures for a workspace, one row per week.';

    public function handle(TenantContext $context, PilotMeasures $measures): int
    {
        $key = (string) $this->argument('tenant');
        $tenant = $context->bypass(fn () => Tenant::query()->where('slug', $key)->orWhere('id', preg_match('/^[0-9a-f-]{36}$/', $key) === 1 ? $key : null)->first());
        if ($tenant === null) {
            $this->error('No such workspace.');

            return self::FAILURE;
        }
        $rows = [];
        $end = now();
        for ($w = (int) $this->option('weeks'); $w >= 1; $w--) {
            $to = $end->copy()->subWeeks($w - 1);
            $from = $to->copy()->subWeek();
            $m = $context->run($tenant, fn () => $measures->for($from, $to));
            $pct = fn ($v) => $v === null ? '—' : $v.'%';
            $rows[] = [
                Carbon::parse($m['from'])->setTimezone('Asia/Dubai')->format('j M').' – '.Carbon::parse($m['to'])->setTimezone('Asia/Dubai')->format('j M'),
                $m['first_reply_median_minutes'] === null ? '—' : $m['first_reply_median_minutes'].' min',
                $pct($m['answered_in_window']), $pct($m['deals_on_sales_chats']), $pct($m['follow_ups_on_time']), $pct($m['after_hours_handled']),
                $m['still_used']['agents'].' of '.$m['still_used']['of'],
            ];
        }
        $this->info($tenant->name);
        $this->table(['Week', 'First reply (median)', 'Answered in window', 'Deals on sales chats', 'Follow-ups on time', 'After hours within 1h', 'Still using CRM'], $rows);

        return self::SUCCESS;
    }
}
