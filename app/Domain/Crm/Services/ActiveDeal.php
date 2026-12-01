<?php

declare(strict_types=1);

namespace App\Domain\Crm\Services;

use App\Domain\Crm\Models\CrmStage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Timeline\Enquiry;
use Illuminate\Support\Collection;

/**
 * The deal a chat is about (Inbox and CRM handoff III): the deal pinned to the chat if it is still
 * open, otherwise the open deal updated most recently. Never a Won or Lost deal. "Returning customer"
 * is calculated from the deals too (a Won deal), so the labels can never disagree with them.
 */
final class ActiveDeal
{
    /** @return Collection<int, Enquiry> the contact's open deals, most recently updated first */
    public static function open(string $contactId): Collection
    {
        $closed = CrmStage::query()->whereIn('group', [CrmStage::WON, CrmStage::LOST])->pluck('id');

        return Enquiry::query()->where('contact_id', $contactId)
            ->where(fn ($q) => $q->whereNull('stage_id')->orWhereNotIn('stage_id', $closed))
            ->orderByDesc('updated_at')->get();
    }

    public static function for(Conversation $conversation): ?Enquiry
    {
        $open = self::open((string) $conversation->contact_id);
        $pinned = $conversation->getAttribute('pinned_enquiry_id');

        return ($pinned !== null ? $open->firstWhere('id', $pinned) : null) ?? $open->first();
    }

    public static function returningCustomer(string $contactId): bool
    {
        $won = CrmStage::query()->where('group', CrmStage::WON)->pluck('id');

        return Enquiry::query()->where('contact_id', $contactId)->whereIn('stage_id', $won)->exists();
    }

    /** @return array<string, mixed> what the chat header, the row and the panel show */
    public static function summary(Conversation $conversation): array
    {
        $deal = self::for($conversation);
        $stage = $deal?->stage_id !== null ? CrmStage::query()->find($deal->stage_id) : null;

        return [
            'active_deal' => $deal === null ? null : [
                'id' => $deal->id, 'title' => $deal->getAttribute('title'), 'value' => $deal->getAttribute('value'),
                'stage' => $stage?->summary(), 'owner_membership_id' => $deal->owner_membership_id,
                'pinned' => $deal->id === $conversation->getAttribute('pinned_enquiry_id'),
            ],
            'open_deals' => self::open((string) $conversation->contact_id)->count(),
            // Shown next to the name whenever the contact has a Won deal (handoff III.3).
            'returning_customer' => self::returningCustomer((string) $conversation->contact_id),
        ];
    }
}
