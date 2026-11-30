<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Crm;

use App\Application\Crm\MergeContacts;
use App\Domain\Crm\Models\ContactReview;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\Phone\PhoneNumbers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One number, one customer (Inbox and CRM handoff VI.1): the as-you-type check on Add contact, and the
 * list of contacts the phone clean-up couldn't decide on (Owners and Admins).
 */
final class ContactReviewController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /** "Already saved as [name]" while a number is typed (050…, 00971…, 971… and 5x… all match). */
    public function phoneCheck(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:40']]);
        $parsed = PhoneNumbers::parse($data['phone'], $this->context->tenant()->getAttribute('country'));
        $existing = $parsed['digits'] !== null ? Contact::query()->where('wa_id', $parsed['digits'])->first() : null;

        return response()->json(['data' => [
            'phone' => $parsed['digits'] !== null ? '+'.$parsed['digits'] : null,
            'error' => $parsed['error'],
            'existing' => $existing === null ? null : ['id' => $existing->id, 'name' => $existing->name ?? $existing->profile_name ?? '+'.$existing->wa_id],
        ]]);
    }

    public function index(): JsonResponse
    {
        $reviews = ContactReview::query()->whereNull('resolved_at')->orderBy('created_at')->limit(500)->get();
        $contacts = Contact::query()->whereIn('id', $reviews->pluck('contact_id')->merge($reviews->pluck('other_contact_id'))->filter()->unique())->get()->keyBy('id');
        $card = fn (?string $id) => $id !== null && isset($contacts[$id]) ? [
            'id' => $id, 'name' => $contacts[$id]->name ?? $contacts[$id]->profile_name, 'phone' => $contacts[$id]->wa_id !== null ? '+'.$contacts[$id]->wa_id : null,
            'email' => $contacts[$id]->email, 'created_at' => $contacts[$id]->created_at?->toIso8601String(),
        ] : null;

        return response()->json(['data' => $reviews->map(fn (ContactReview $r) => [
            'id' => $r->id, 'reason' => $r->reason, 'detail' => $r->detail,
            'contact' => $card($r->contact_id), 'other' => $card($r->other_contact_id),
        ])->filter(fn (array $r) => $r['contact'] !== null)->values()]);
    }

    /** They are the same person: merged into the older contact. */
    public function merge(ContactReview $review, MergeContacts $merge): JsonResponse
    {
        abort_if($review->resolved_at !== null || $review->other_contact_id === null, 422, 'Nothing to merge here.');
        $a = Contact::query()->findOrFail($review->contact_id);
        $b = Contact::query()->findOrFail($review->other_contact_id);
        [$keep, $drop] = $a->created_at <= $b->created_at ? [$a, $b] : [$b, $a];
        $merge->merge($keep, $drop);
        $this->resolve($review, 'merged');

        return response()->json(['data' => ['kept_contact_id' => $keep->id]]);
    }

    /** Not the same person, or the number is fine as it is. */
    public function keep(ContactReview $review): JsonResponse
    {
        $this->resolve($review, 'kept');

        return response()->json(null, 204);
    }

    private function resolve(ContactReview $review, string $how): void
    {
        $review->forceFill(['resolved_at' => now(), 'resolution' => $how, 'resolved_by_membership_id' => $this->context->membership()?->id])->save();
    }
}
