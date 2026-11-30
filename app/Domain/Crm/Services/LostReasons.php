<?php

declare(strict_types=1);

namespace App\Domain\Crm\Services;

use App\Domain\Crm\Models\LostReason;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Validation\ValidationException;

/**
 * Turns what an agent picked into the reason stored on a Lost deal (handoff IV.3): one of the
 * workspace's reasons (by name, any letter case), or a typed reason stored as "Other: …" when Other
 * is switched on. A reason is always required when a person or the API moves a deal to Lost.
 */
final class LostReasons
{
    /** @return list<string> the workspace's reasons, in order */
    public static function names(): array
    {
        /** @var list<string> */
        return LostReason::query()->orderBy('position')->orderBy('created_at')->pluck('name')->all();
    }

    public static function otherAllowed(?Tenant $tenant): bool
    {
        return $tenant === null || (bool) ($tenant->getAttribute('lost_reason_other') ?? true);
    }

    public static function resolve(?string $input, ?Tenant $tenant): string
    {
        $text = trim((string) $input);
        if ($text === '' || strcasecmp($text, 'Other') === 0 || strcasecmp(rtrim($text), rtrim(LostReason::OTHER_PREFIX)) === 0) {
            throw ValidationException::withMessages(['reason' => 'Say why this deal was lost.']);
        }
        foreach (self::names() as $name) {
            if (mb_strtolower($name) === mb_strtolower($text)) {
                return $name;
            }
        }
        $typed = str_starts_with(mb_strtolower($text), mb_strtolower(LostReason::OTHER_PREFIX)) ? trim(mb_substr($text, mb_strlen(LostReason::OTHER_PREFIX))) : $text;
        if ($typed === '') {
            throw ValidationException::withMessages(['reason' => 'Type the reason under Other.']);
        }
        if (! self::otherAllowed($tenant)) {
            throw ValidationException::withMessages(['reason' => 'Choose one of the lost reasons.']);
        }

        return mb_substr(LostReason::OTHER_PREFIX.$typed, 0, 200);
    }

    public static function seedDefaults(string $tenantId): void
    {
        foreach (LostReason::DEFAULTS as $i => $name) {
            LostReason::query()->create(['tenant_id' => $tenantId, 'name' => $name, 'position' => $i + 1]);
        }
    }
}
