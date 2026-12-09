<?php

declare(strict_types=1);

namespace App\Application\Crm;

use App\Domain\Audit\AuditLogger;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Services\ContactConsents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Merges a duplicate contact into the one that is kept, usually the oldest (Inbox and CRM handoff
 * VIII.2): chats, deals, follow-ups, notes, tags, history and everything else that belongs to the
 * contact move across. Two chats on the same WhatsApp number become one thread. For consent, the
 * most recent record per number wins. The kept contact's own details win; empty ones are filled from
 * the duplicate. The duplicate is then removed (soft-deleted, its number released).
 *
 * Runs inside the workspace's context; the caller holds the transaction.
 */
final class MergeContacts
{
    /** Tables whose rows belong to a contact and simply move across. */
    private const CONTACT_TABLES = [
        'ad_clicks', 'chatbot_sessions', 'commerce_link_tokens', 'commerce_orders', 'consent_events', 'contact_field_changes',
        'contact_stage_events', 'conversation_resolutions', 'conversion_events', 'feedback_requests', 'form_submissions',
        'integration_events', 'messages', 'next_steps', 'scheduled_actions', 'wa_link_chats', 'wait_alerts',
    ];

    /** Tables whose rows belong to a chat: they follow when two chats become one. */
    private const CONVERSATION_TABLES = [
        'ad_clicks', 'chatbot_sessions', 'commerce_link_tokens', 'commerce_orders', 'conversation_notes', 'conversation_resolutions',
        'conversion_events', 'enquiries', 'feedback_requests', 'form_submissions', 'growth_evidence', 'inbox_response_times',
        'messages', 'scheduled_actions', 'wa_link_chats', 'wait_alerts',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  bool  $automatic  a webhook proved they are one person (the phone-only contact and the
     *                           username contact): the older, kept contact's consent wins.
     */
    public function merge(Contact $keep, Contact $drop, bool $automatic = false): void
    {
        if ($keep->id === $drop->id || $keep->tenant_id !== $drop->tenant_id) {
            return;
        }
        DB::transaction(function () use ($keep, $drop, $automatic) {
            $this->conversations($keep, $drop);
            $this->deals($keep, $drop);
            DB::table('campaign_recipients')->where('contact_id', $drop->id)
                ->whereIn('campaign_id', DB::table('campaign_recipients')->where('contact_id', $keep->id)->select('campaign_id'))->delete();
            DB::table('campaign_recipients')->where('contact_id', $drop->id)->update(['contact_id' => $keep->id]);
            foreach (self::CONTACT_TABLES as $table) {
                if (Schema::hasColumn($table, 'contact_id')) {
                    DB::table($table)->where('contact_id', $drop->id)->update(['contact_id' => $keep->id]);
                }
            }
            DB::table('growth_evidence')->where('crm_contact_id', $drop->id)->update(['crm_contact_id' => $keep->id]);
            $this->consents($keep, $drop, $automatic);
            $this->timeline($keep, $drop);
            $this->details($keep, $drop);

            $this->audit->record('contact.merged', $keep, before: ['merged_contact_id' => $drop->id, 'wa_id' => $drop->wa_id, 'name' => $drop->name ?? $drop->profile_name],
                meta: $automatic ? ['how' => 'automatic', 'reason' => 'WhatsApp sent the phone and the WhatsApp user ID together'] : []);
            // The duplicate goes. Its number and WhatsApp id are released (unique per workspace); a contact
            // always keeps an identity, so it is marked as merged into the kept one, which can't be messaged.
            $identity = $drop->only(['wa_id', 'phone_source', 'bsuid', 'bsuid_portfolio_id', 'bsuid_history', 'parent_bsuid', 'username', 'username_seen_at']);
            $drop->forceFill(['wa_id' => null, 'bsuid' => 'merged:'.$keep->id.':'.$drop->id, 'parent_bsuid' => null, 'current_enquiry_id' => null])->saveQuietly();
            $drop->delete();
            // The kept contact takes the identifiers it lacks: the phone, the BSUID (with its portfolio and history).
            $fill = [];
            if ($keep->wa_id === null && $identity['wa_id'] !== null) {
                $fill += ['wa_id' => $identity['wa_id'], 'phone_source' => $identity['phone_source']];
            }
            if ($keep->bsuid === null && $identity['bsuid'] !== null && ! str_starts_with((string) $identity['bsuid'], 'merged:')) {
                $fill += ['bsuid' => $identity['bsuid'], 'bsuid_portfolio_id' => $identity['bsuid_portfolio_id'], 'parent_bsuid' => $identity['parent_bsuid']];
            }
            if ($identity['bsuid_history'] !== null) {
                $fill['bsuid_history'] = [...($keep->bsuid_history ?? []), ...$identity['bsuid_history']];
            }
            if ($identity['username'] !== null && ($keep->username_seen_at === null || ($identity['username_seen_at'] !== null && $identity['username_seen_at']->gt($keep->username_seen_at)))) {
                $fill += ['username' => $identity['username'], 'username_seen_at' => $identity['username_seen_at']];
            }
            if ($fill !== []) {
                $keep->forceFill($fill)->save();
            }
        });
    }

    private function conversations(Contact $keep, Contact $drop): void
    {
        $kept = DB::table('conversations')->where('contact_id', $keep->id)->get()->keyBy('phone_number_id');
        foreach (DB::table('conversations')->where('contact_id', $drop->id)->get() as $chat) {
            $into = $kept[$chat->phone_number_id] ?? null;
            if ($into === null) {
                DB::table('conversations')->where('id', $chat->id)->update(['contact_id' => $keep->id]);

                continue;
            }
            // Two chats on the same number: one thread. A bot running in the duplicate's chat stops.
            DB::table('chatbot_sessions')->where('conversation_id', $chat->id)->whereIn('status', ['active', 'waiting'])->update(['status' => 'stopped']);
            DB::table('conversion_events')->where('conversation_id', $chat->id)
                ->whereIn('rule_id', DB::table('conversion_events')->where('conversation_id', $into->id)->whereNotNull('rule_id')->select('rule_id'))->delete();
            foreach (self::CONVERSATION_TABLES as $table) {
                DB::table($table)->where('conversation_id', $chat->id)->update(['conversation_id' => $into->id]);
            }
            $latest = strcmp((string) $chat->last_message_at, (string) $into->last_message_at) > 0 ? $chat : $into;
            $max = fn (string $col) => max((string) $chat->{$col}, (string) $into->{$col}) ?: null;
            DB::table('conversations')->where('id', $into->id)->update([
                'unread_count' => (int) $chat->unread_count + (int) $into->unread_count,
                'last_message_at' => $latest->last_message_at,
                'last_message_preview' => $latest->last_message_preview,
                'last_message_direction' => $latest->last_message_direction,
                'last_inbound_at' => $max('last_inbound_at'),
                'window_expires_at' => $max('window_expires_at'),
                'assigned_membership_id' => $into->assigned_membership_id ?? $chat->assigned_membership_id,
                'updated_at' => now(),
            ]);
            DB::table('conversations')->where('id', $chat->id)->delete();
        }
    }

    /** Deals keep their numbers per contact: the duplicate's come after the kept contact's. */
    private function deals(Contact $keep, Contact $drop): void
    {
        $offset = (int) DB::table('enquiries')->where('contact_id', $keep->id)->max('number');
        DB::table('enquiries')->where('contact_id', $drop->id)->update(['contact_id' => $keep->id, 'number' => DB::raw('number + '.$offset)]);
    }

    private function consents(Contact $keep, Contact $drop, bool $keepWins = false): void
    {
        foreach (DB::table('contact_consents')->where('contact_id', $drop->id)->get() as $row) {
            $mine = DB::table('contact_consents')->where('contact_id', $keep->id)->where('phone_number_id', $row->phone_number_id)->first();
            if ($mine !== null && $keepWins) {
                DB::table('contact_consents')->where('id', $row->id)->delete();
            } elseif ($mine === null) {
                DB::table('contact_consents')->where('id', $row->id)->update(['contact_id' => $keep->id]);
            } elseif (strcmp((string) $row->changed_at, (string) $mine->changed_at) > 0) {
                DB::table('contact_consents')->where('id', $mine->id)->delete();
                DB::table('contact_consents')->where('id', $row->id)->update(['contact_id' => $keep->id]);
            } else {
                DB::table('contact_consents')->where('id', $row->id)->delete();
            }
        }
        if (DB::table('contact_consents')->where('contact_id', $keep->id)->exists()) {
            $keep->forgetConsentByNumber();
            ContactConsents::summarize($keep);
        } elseif ($drop->consent_state->value !== 'unknown' && $keep->consent_state->value === 'unknown') {
            $keep->forceFill(['consent_state' => $drop->consent_state, 'opted_in_at' => $drop->opted_in_at, 'opted_out_at' => $drop->opted_out_at])->save();
        }
    }

    /** History is append-only (never edited): the duplicate's events are written again for the kept contact. */
    private function timeline(Contact $keep, Contact $drop): void
    {
        $rows = DB::table('timeline_events')->where('contact_id', $drop->id)->get();
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('timeline_events')->where('contact_id', $drop->id)->delete();
        foreach ($rows->chunk(500) as $chunk) {
            DB::table('timeline_events')->insert($chunk->map(fn ($r) => ['contact_id' => $keep->id] + (array) $r)->values()->all());
        }
    }

    private function details(Contact $keep, Contact $drop): void
    {
        $fill = [];
        foreach (['name', 'profile_name', 'email', 'company', 'job_title', 'city', 'country', 'language', 'owner_membership_id', 'username', 'source_detail'] as $col) {
            if (($keep->getAttribute($col) === null || $keep->getAttribute($col) === '') && $drop->getAttribute($col) !== null) {
                $fill[$col] = $drop->getAttribute($col);
            }
        }
        $fill['custom_fields'] = ((array) $keep->custom_fields) + ((array) $drop->custom_fields);
        $fill['tags'] = array_values(array_unique([...(array) $keep->tags, ...(array) $drop->tags]));
        if ($drop->last_inbound_at !== null && ($keep->last_inbound_at === null || $drop->last_inbound_at->gt($keep->last_inbound_at))) {
            $fill['last_inbound_at'] = $drop->last_inbound_at;
        }
        if ($drop->marketing_opted_out) {
            $fill['marketing_opted_out'] = true;   // a "stop marketing" choice is never lost in a merge
        }
        foreach (['current_enquiry_id', 'stage_id', 'stage_changed_at', 'last_marketing_at', 'acquisition_original', 'first_tracked_enquiry_at'] as $col) {
            if ($keep->getAttribute($col) === null && $drop->getAttribute($col) !== null) {
                $fill[$col] = $drop->getAttribute($col);
            }
        }
        $keep->forceFill($fill)->save();
    }
}
