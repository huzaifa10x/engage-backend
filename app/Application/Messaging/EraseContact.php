<?php

declare(strict_types=1);

namespace App\Application\Messaging;

use App\Application\WhatsApp\WhatsappCredentials;
use App\Domain\Audit\AuditLogger;
use App\Domain\Messaging\Enums\ConsentState;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Models\Media;
use App\Domain\WhatsApp\Enums\PhoneNumberStatus;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Infrastructure\Meta\GraphClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deleting one contact (batch 6, item 14) removes their data: chats and messages (with the files
 * they sent), the timeline, enquiries and stage history, form answers, flow runs, feedback and
 * scheduled follow-ups. Payment records stay for the business's books, with the person's details
 * removed. Ad clicks and conversion and store events stay as counts, no longer linked to anyone.
 *
 * A contact who opted out keeps a bare record (the number and the consent history, nothing else),
 * so they are never messaged again if the number comes back in an import. Everyone else is removed
 * completely. The Audit log keeps that it happened and how much was removed, not who it was.
 */
final class EraseContact
{
    /** Rows that belong to the contact alone. */
    private const OWN_TABLES = ['form_submissions', 'feedback_requests', 'scheduled_actions', 'commerce_link_tokens', 'wa_link_chats'];

    /** Rows kept as counts, unlinked from the person. */
    private const UNLINK_TABLES = ['ad_clicks', 'conversion_events', 'campaign_recipients'];

    public function __construct(private readonly AuditLogger $audit, private readonly GraphClient $graph, private readonly WhatsappCredentials $credentials) {}

    /**
     * @return array{success: bool, removed: int, failed: int} the contact-book result: success when
     *                                                         every entry Meta held was removed (or there was none)
     */
    public function erase(Contact $contact): array
    {
        $id = $contact->id;
        // Every BSUID the person had in this workspace, with its portfolio, before they are cleared.
        $bsuids = $this->bsuids($contact);
        $files = Media::query()->whereIn('id', DB::table('messages')->where('contact_id', $id)->where('direction', 'inbound')->whereNotNull('media_id')->select('media_id'))->get();

        $removed = DB::transaction(function () use ($contact, $id): array {
            $counts = [
                'messages' => DB::table('messages')->where('contact_id', $id)->count(),
                'enquiries' => DB::table('enquiries')->where('contact_id', $id)->count(),
            ];
            // Conversations take their messages, notes and flow runs with them.
            DB::table('conversations')->where('contact_id', $id)->delete();
            DB::table('messages')->where('contact_id', $id)->delete();
            DB::table('timeline_events')->where('contact_id', $id)->delete();
            DB::table('contact_stage_events')->where('contact_id', $id)->delete();
            DB::table('enquiries')->where('contact_id', $id)->delete();
            foreach (self::OWN_TABLES as $table) {
                DB::table($table)->where('contact_id', $id)->delete();
            }
            DB::table('chatbot_sessions')->where('contact_id', $id)->delete();
            foreach (self::UNLINK_TABLES as $table) {
                $counts[$table] = DB::table($table)->where('contact_id', $id)->count();
            }
            DB::table('campaign_recipients')->where('contact_id', $id)->delete();
            DB::table('ad_clicks')->where('contact_id', $id)->update(['contact_id' => null]);
            DB::table('conversion_events')->where('contact_id', $id)->update(['contact_id' => null]);
            DB::table('integration_events')->where('contact_id', $id)->update(['contact_id' => null, 'phone' => null]);
            // Payments: kept for the books, without who paid.
            $counts['payments_kept'] = DB::table('commerce_orders')->where('contact_id', $id)
                ->update(['contact_id' => null, 'conversation_id' => null, 'enquiry_id' => null, 'billing_phone' => null, 'billing_name' => null]);

            // A BSUID-only opt-out cannot keep a bare record once its BSUID is erased: it is removed completely.
            if ($contact->consent_state === ConsentState::OptedOut && $contact->wa_id !== null) {
                // The opt-out must outlive the contact: only the number and the consent history stay.
                $contact->forceFill([
                    'name' => null, 'profile_name' => null, 'username' => null, 'username_seen_at' => null, 'email' => null, 'custom_fields' => null, 'tags' => [],
                    'bsuid' => null, 'bsuid_portfolio_id' => null, 'bsuid_history' => null, 'parent_bsuid' => null,
                    'stage_id' => null, 'current_enquiry_id' => null, 'source_detail' => null, 'acquisition_original' => null, 'acquisition_latest' => null,
                ])->save();
                $contact->delete();
                $counts['kept_opt_out'] = true;
            } else {
                $contact->forceDelete();
            }

            return $counts;
        });

        foreach ($files as $file) {
            if ($file->path !== null) {
                Storage::disk((string) $file->disk)->delete((string) $file->path);
            }
            $file->delete();
        }

        $book = $this->forgetContactBook($bsuids);
        $this->audit->record('contact.erased', null, meta: ['contact_id' => $id] + $removed + ['contact_book' => $book]);

        return $book;
    }

    /** @return list<array{bsuid: string, portfolio_id: ?string}> */
    private function bsuids(Contact $contact): array
    {
        $all = $contact->bsuid !== null ? [['bsuid' => $contact->bsuid, 'portfolio_id' => $contact->bsuid_portfolio_id]] : [];
        foreach ($contact->bsuid_history ?? [] as $old) {
            $all[] = ['bsuid' => $old['bsuid'], 'portfolio_id' => $old['portfolio_id'] ?? null];
        }

        return $all;
    }

    /**
     * DELETE /{phone-id}/contact_book?bsuid= through a connected number of the BSUID's portfolio.
     * A failure is recorded, never blocks the erasure (the workspace's data is already gone).
     *
     * @param  list<array{bsuid: string, portfolio_id: ?string}>  $bsuids
     * @return array{success: bool, removed: int, failed: int}
     */
    private function forgetContactBook(array $bsuids): array
    {
        $removed = $failed = 0;
        foreach ($bsuids as $entry) {
            $number = PhoneNumber::query()->with('wabaAccount')->where('status', PhoneNumberStatus::Connected->value)
                ->when($entry['portfolio_id'] !== null, fn ($q) => $q->where('portfolio_id', $entry['portfolio_id']))
                ->orderBy('created_at')->first();
            if ($number === null || $number->wabaAccount === null) {
                $failed++;

                continue;
            }
            try {
                $ok = $this->graph->deleteContactBookEntry($number->phone_number_id, $entry['bsuid'], $this->credentials->tokenFor($number->wabaAccount));
                $ok ? $removed++ : $failed++;
            } catch (Throwable $e) {
                Log::warning('Could not remove a contact-book entry at Meta.', ['phone_number_id' => $number->phone_number_id, 'error' => $e->getMessage()]);
                $failed++;
            }
        }

        return ['success' => $failed === 0, 'removed' => $removed, 'failed' => $failed];
    }
}
