<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Crm\PhoneCleanup;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * One number, one customer (Inbox and CRM handoff VIII.2): converts stored numbers to international
 * format, merges exact duplicates into the oldest contact and lists what isn't certain for review.
 * Without --apply it only reports what it would do. Test it on a copy of the database first.
 */
final class CleanContactPhones extends Command
{
    protected $signature = 'engage:contacts:phones {--apply : Convert, merge and list for review (otherwise a report only)} {--tenant= : One workspace id}';

    protected $description = 'Convert contact numbers to international format and merge exact duplicates.';

    public function handle(TenantContext $context, PhoneCleanup $cleanup): int
    {
        $apply = (bool) $this->option('apply');
        $tenants = $context->bypass(fn () => Tenant::query()->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))->orderBy('created_at')->get());
        $rows = [];
        foreach ($tenants as $tenant) {
            $r = $context->run($tenant, fn () => $cleanup->run($tenant, $apply));
            $rows[] = [$tenant->name, $r['checked'], $r['converted'], $r['invalid'], $r['duplicate_groups'], $r['merged'], $r['to_review']];
        }
        $this->table(['Workspace', 'Numbers', 'Converted', 'Invalid', 'Duplicate groups', $apply ? 'Merged' : 'Would merge', 'Listed for review'], $rows);
        $this->line($apply ? 'Done.' : 'Report only. Run again with --apply to make these changes.');

        return self::SUCCESS;
    }
}
