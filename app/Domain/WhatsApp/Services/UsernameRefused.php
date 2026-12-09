<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Services;

use RuntimeException;

/** A username request refused before Meta is called (format, changes left, number not connected). */
final class UsernameRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
