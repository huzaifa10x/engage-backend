<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Services;

use App\Domain\Messaging\Models\Contact;

/**
 * Fills per-contact tokens inside a template variable value:
 *   {{name}} {{first_name}} {{username}} {{phone}} {{email}} {{attr.<field key>}}
 * with an optional fallback after a pipe: {{first_name|there}}.
 *
 * Names fall back in this order (Usernames and BSUID brief, III.3): the saved first name → the
 * WhatsApp profile name → the username without the @ → the template's default text. Meta allows
 * usernames instead of profile names for personalisation.
 */
final class Personalizer
{
    private const TOKEN = '/\{\{\s*([a-z_]+(?:\.[a-z0-9_]+)?)\s*(?:\|([^}]*))?\}\}/i';

    public function resolve(string $value, Contact $contact): string
    {
        return trim((string) preg_replace_callback(self::TOKEN, function (array $m) use ($contact): string {
            $resolved = trim($this->token(strtolower($m[1]), $contact));

            return $resolved !== '' ? $resolved : trim($m[2] ?? '');
        }, $value));
    }

    public function hasTokens(string $value): bool
    {
        return preg_match(self::TOKEN, $value) === 1;
    }

    private function token(string $token, Contact $contact): string
    {
        $saved = trim((string) $contact->name);
        $profile = trim((string) $contact->profile_name);
        $username = ltrim(trim((string) $contact->username), '@');

        return match (true) {
            $token === 'name' => $saved !== '' ? $saved : ($profile !== '' ? $profile : $username),
            $token === 'first_name' => $saved !== '' ? (string) strtok($saved, ' ') : ($profile !== '' ? (string) strtok($profile, ' ') : $username),
            $token === 'username' => $username,
            $token === 'phone' => $contact->wa_id !== null ? '+'.$contact->wa_id : '',
            $token === 'email' => (string) $contact->email,
            str_starts_with($token, 'attr.') => (string) (($contact->custom_fields ?? [])[substr($token, 5)] ?? ''),
            default => '',
        };
    }
}
