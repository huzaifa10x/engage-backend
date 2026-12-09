<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Messaging\Services\ContactIdentity;
use App\Domain\Messaging\Services\ContactResolver;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-reads the raw `messages` webhooks of the last 30 days (kept for this, brief II.2) and fills in
 * the BSUID / phone of contacts we already have, from every pair Meta sent together. Run it after a
 * matching bug: it never creates contacts and never overwrites an identifier.
 */
final class BackfillBsuids extends Command
{
    protected $signature = 'engage:contacts:backfill-bsuid {--days=30 : How far back to read the raw webhooks}';

    protected $description = 'Fill in BSUIDs and phones of existing contacts from the raw webhooks of the last 30 days.';

    public function handle(TenantContext $context, ContactResolver $contacts): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')));
        $pairs = $filled = 0;

        $context->bypass(fn () => DB::table('webhook_inbound_log')
            ->where('field', 'messages')->where('received_at', '>=', $since)
            ->whereNotNull('tenant_id')->whereNotNull('phone_number_id')
            ->orderBy('received_at')->select(['id', 'tenant_id', 'phone_number_id', 'payload'])
            ->chunk(500, function ($rows) use ($context, $contacts, &$pairs, &$filled): void {
                foreach ($rows as $row) {
                    $value = (array) (json_decode((string) $row->payload, true)['value'] ?? []);
                    $identities = self::identities($value);
                    if ($identities === []) {
                        continue;
                    }
                    $tenant = Tenant::query()->find($row->tenant_id);
                    if ($tenant === null) {
                        continue;
                    }
                    $context->run($tenant, function () use ($row, $identities, $contacts, &$pairs, &$filled): void {
                        $number = PhoneNumber::query()->where('phone_number_id', $row->phone_number_id)->first();
                        foreach ($identities as $identity) {
                            $pairs++;
                            $contact = $contacts->find($identity, $number?->portfolio_id);
                            if ($contact === null || ($contact->wa_id !== null && $contact->bsuid !== null)) {
                                continue;
                            }
                            $before = [$contact->wa_id, $contact->bsuid];
                            $contact = $contacts->resolve($identity, 'inbound', $number);
                            if ($contact !== null && [$contact->wa_id, $contact->bsuid] !== $before) {
                                $filled++;
                            }
                        }
                    });
                }
            }));

        $this->components->info("Phone and BSUID pairs read: {$pairs}. Contacts filled in: {$filled}.");

        return self::SUCCESS;
    }

    /**
     * Every phone + BSUID pair in one `messages` change: contacts[] blocks and the messages' from.
     *
     * @param  array<string, mixed>  $value
     * @return list<ContactIdentity>
     */
    private static function identities(array $value): array
    {
        $out = [];
        foreach ((array) ($value['contacts'] ?? []) as $block) {
            if (is_array($block)) {
                $out[] = ContactIdentity::fromContactBlock($block);
            }
        }
        foreach ((array) ($value['messages'] ?? []) as $message) {
            if (is_array($message) && ! isset($message['group_id'])) {
                $out[] = ContactIdentity::fromInbound($message, []);
            }
        }

        return array_values(array_filter($out, fn (ContactIdentity $i) => $i->waId !== null && $i->bsuid !== null));
    }
}
