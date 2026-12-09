<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\WhatsApp\OwnNumberHealthCheck;
use Illuminate\Console\Command;

/** Daily: the portfolio tokens, webhook subscriptions and numbers connected in Super Admin › Own numbers. */
final class CheckOwnNumbers extends Command
{
    protected $signature = 'engage:own-numbers:check {--quiet-alerts : Check without emailing the platform team}';

    protected $description = 'Check own numbers (portfolio tokens, webhook subscriptions, quality, blue tick) and alert platform admins.';

    public function handle(OwnNumberHealthCheck $check): int
    {
        $problems = $check->run(! $this->option('quiet-alerts'));
        $problems === [] ? $this->info('All own numbers are healthy.') : $this->warn(implode(PHP_EOL, $problems));

        return self::SUCCESS;
    }
}
