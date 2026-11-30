<?php

declare(strict_types=1);

namespace App\Application\Crm;

use App\Domain\Crm\Models\ContactReview;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Tenancy\Models\Tenant;
use App\Support\Phone\PhoneNumbers;
use Illuminate\Support\Facades\DB;

/**
 * One number, one customer (Inbox and CRM handoff VI.1 and VIII.2), run once per workspace before the
 * new rules go live (and safe to run again):
 *  1. every stored number is converted to international format (050…, 5x… in the workspace's
 *     country); one that can't be converted is kept as it is and listed for review, never dropped;
 *  2. contacts that end up with the same number are exact duplicates: merged into the oldest;
 *  3. what isn't certain (two contacts with the same email and different numbers) is listed for an
 *     Owner or Admin to decide.
 */
final class PhoneCleanup
{
    public function __construct(private readonly MergeContacts $merge) {}

    /**
     * @return array{checked: int, converted: int, invalid: int, duplicate_groups: int, merged: int, to_review: int}
     */
    public function run(Tenant $tenant, bool $apply): array
    {
        $country = $tenant->getAttribute('country');
        $report = ['checked' => 0, 'converted' => 0, 'invalid' => 0, 'duplicate_groups' => 0, 'merged' => 0, 'to_review' => 0];
        $byNumber = [];
        $targets = [];

        foreach (Contact::query()->whereNotNull('wa_id')->orderBy('created_at')->orderBy('id')->cursor() as $contact) {
            $report['checked']++;
            $digits = (string) $contact->wa_id;
            $target = PhoneNumbers::valid($digits) ? $digits : PhoneNumbers::normalize($digits, is_string($country) ? $country : null);
            if ($target === null) {
                $report['invalid']++;
                if ($apply && $this->review($contact->id, null, 'invalid_number', "+{$digits} isn't a valid number")) {
                    $report['to_review']++;
                }

                continue;
            }
            if ($target !== $digits) {
                $report['converted']++;
            }
            $targets[$contact->id] = $target;
            $byNumber[$target][] = $contact->id;
        }

        foreach ($byNumber as $target => $ids) {
            if (count($ids) > 1) {
                $report['duplicate_groups']++;
                $report['merged'] += count($ids) - 1;
            }
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($ids, $target) {
                /** @var Contact $keep */
                $keep = Contact::query()->findOrFail($ids[0]);    // the oldest
                foreach (array_slice($ids, 1) as $id) {
                    if (($drop = Contact::query()->find($id)) !== null) {
                        $this->merge->merge($keep, $drop);
                        $keep->refresh();
                    }
                }
                if ($keep->wa_id !== $target) {
                    // A removed contact may still hold the number: it no longer needs it.
                    Contact::onlyTrashed()->where('wa_id', $target)->update(['wa_id' => null]);
                    $keep->forceFill(['wa_id' => $target])->save();
                }
            });
        }

        // Not certain: same email, different numbers.
        $pairs = DB::table('contacts as a')->join('contacts as b', function ($j) {
            $j->on(DB::raw('lower(a.email)'), '=', DB::raw('lower(b.email)'))->on('a.tenant_id', '=', 'b.tenant_id')->whereColumn('a.id', '<', 'b.id');
        })->whereNull('a.deleted_at')->whereNull('b.deleted_at')->whereNotNull('a.email')->where('a.email', '<>', '')
            ->get(['a.id as a', 'b.id as b', 'a.email as email']);
        foreach ($pairs as $pair) {
            if ($apply && $this->review((string) $pair->a, (string) $pair->b, 'possible_duplicate', "Same email ({$pair->email}), different numbers")) {
                $report['to_review']++;
            }
        }

        return $report;
    }

    /** Adds a review unless the same one is waiting or was already decided (a "Keep" stays kept). */
    private function review(string $contactId, ?string $otherId, string $reason, string $detail): bool
    {
        $exists = ContactReview::query()->where('contact_id', $contactId)->where('reason', $reason)
            ->where(fn ($q) => $otherId === null ? $q->whereNull('other_contact_id') : $q->where('other_contact_id', $otherId))->exists();
        if ($exists) {
            return false;
        }
        ContactReview::query()->create(['contact_id' => $contactId, 'other_contact_id' => $otherId, 'reason' => $reason, 'detail' => mb_substr($detail, 0, 190)]);

        return true;
    }
}
