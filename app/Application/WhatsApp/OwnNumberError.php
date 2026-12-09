<?php

declare(strict_types=1);

namespace App\Application\WhatsApp;

use App\Infrastructure\Meta\MetaApiException;
use RuntimeException;

/**
 * A plain-language problem in the Connect own number flow (Super Admin). `details` keeps Meta's
 * own code and message, shown under "Details" so support can look it up. Never holds a token.
 */
final class OwnNumberError extends RuntimeException
{
    /** Meta: the two-step verification PIN does not match. */
    private const PIN_MISMATCH = [133005];

    /** Meta: too many register / deregister calls for this number. */
    private const REGISTER_RATE_LIMIT = [133016];

    public function __construct(string $message, public readonly ?string $details = null, public readonly bool $rateLimited = false)
    {
        parent::__construct($message);
    }

    public static function fromMeta(MetaApiException $e): self
    {
        $details = 'Meta '.($e->metaCode !== null ? "#{$e->metaCode}" : "HTTP {$e->httpStatus}")
            .($e->metaSubcode !== null ? " (subcode {$e->metaSubcode})" : '').': '.$e->getMessage();

        $message = match (true) {
            $e->metaCode === 190 => 'This token no longer works. Generate a new one for the system user.',
            $e->metaCode === 200 || $e->metaCode === 10 || ($e->metaCode !== null && $e->metaCode > 200 && $e->metaCode <= 299) => 'The token can\'t reach this account. Assign the WhatsApp account to the system user.',
            in_array($e->metaCode, self::PIN_MISMATCH, true) => 'That PIN doesn\'t match the number\'s two-step verification PIN.',
            in_array($e->metaCode, self::REGISTER_RATE_LIMIT, true) => 'Meta has paused registration for this number. Try again later.',
            default => 'Meta refused the request. See the details below.',
        };

        return new self($message, $details, in_array($e->metaCode, self::REGISTER_RATE_LIMIT, true));
    }
}
