<?php

declare(strict_types=1);

/*
 * WhatsApp usernames and BSUID: every Meta path and field name the app relies on, in one place.
 * Each `keys` list is read in order and the first present value wins, so an alternative spelling
 * can be added without touching code. Status values are lowercased before mapping.
 *
 * Confidence (checked 2026-12-10 against Meta's BSUID / usernames pages via search excerpts; the
 * full pages were not reachable from the build box):
 *   [meta]        seen in Meta's official docs
 *   [third-party] only in vendor docs (Kapso, Dualhook, 360dialog, YCloud …) — confirm on staging
 *   [guess]       not documented anywhere we found — confirm on staging
 */
return [
    'username' => [
        // [third-party] GET/POST/DELETE /{phone-number-id}/username; POST body {username, transfer_action}.
        'path' => '{id}/username',
        // [meta] GET /{phone-number-id}/username_suggestions.
        'suggestions_path' => '{id}/username_suggestions',
        // [meta] transfer_action: none | force_transfer.
        'transfer_field' => 'transfer_action',
        // [third-party] Kapso: flat {username, status}; data[0] tolerated.
        'username_keys' => ['username'],
        'status_keys' => ['status'],
        // [third-party] Kapso: {"data":[{"username_suggestions":[...]}]}; older/other shapes tolerated.
        'suggestion_list_keys' => ['data.0.username_suggestions', 'username_suggestions', 'suggestions', 'data'],
        // [meta] approved | reserved | deleted (Meta). Our card states: approved | reserved | revoked | none.
        'status_map' => ['approved' => 'approved', 'reserved' => 'reserved', 'deleted' => null, 'revoked' => 'revoked'],
        // [third-party] DELETE response.
        'delete_ok_keys' => ['success', 'deleted'],
    ],

    'username_webhook' => [
        // [meta] field business_username_updates: {display_phone_number, username, status, context}.
        'field' => 'business_username_updates',
        'phone_keys' => ['display_phone_number'],
        'username_keys' => ['username'],
        'status_keys' => ['status'],
        'context_keys' => ['context'],
        // [meta] revocation is a context value, not a status; legacy status "revoked" also accepted.
        'revoked_contexts' => ['revoked'],
    ],

    'contact_book' => [
        // [meta] DELETE /{phone-number-id}/contact_book?messaging_product=whatsapp&bsuid=…
        'path' => '{id}/contact_book',
        'query' => ['messaging_product' => 'whatsapp'],
        'bsuid_param' => 'bsuid',
        // [meta] `deleted`: true when an entry was removed (false also for unknown BSUIDs); 360dialog adds `success`.
        'ok_keys' => ['deleted', 'success'],
    ],

    'contact_request' => [
        // [meta] interactive type request_contact_info (renamed from contact_request).
        'interactive_type' => 'request_contact_info',
        // [third-party] action is set by WhatsApp and ignored; sent for older API versions.
        'action' => ['name' => 'request_contact_info'],
        // [meta] origin values; [third-party] the origin sits on each contact card (messages[].contacts[].origin).
        'origin_value' => 'contact_request',
        'origin_keys' => ['card.origin', 'message.origin', 'message.contacts_origin'],
        // [meta] phones[].wa_id; [third-party] phones[].phone as a fallback.
        'phone_keys' => ['wa_id', 'phone'],
    ],

    'statuses' => [
        // [meta] recipient_user_id is the recipient's BSUID; recipient_participant_id is a group member.
        // recipient_participant_user_id is kept as a fallback (our earlier guess).
        'participant_keys' => ['recipient_participant_id', 'recipient_participant_user_id'],
        'recipient_bsuid_keys' => ['recipient_user_id'],
    ],
];
