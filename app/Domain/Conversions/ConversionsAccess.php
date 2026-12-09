<?php

declare(strict_types=1);

namespace App\Domain\Conversions;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Conversions to Meta are on for every workspace (META_CONVERSIONS_FOR_ALL, the platform-wide
 * switch; true by default). The platform team can still switch one workspace off, or on while the
 * platform-wide switch is off: stored in tenants.settings.meta_conversions.allowed
 * (`engage:conversions --disallow=` / `--allow=`). Each WhatsApp account still reports only once
 * it has given the whatsapp_business_manage_events permission and reporting is turned on for it.
 */
final class ConversionsAccess
{
    public static function allowed(Tenant $tenant): bool
    {
        $stored = ((array) ($tenant->settings ?? []))['meta_conversions']['allowed'] ?? null;

        return is_bool($stored) ? $stored : (bool) config('engage.meta.conversions_for_all', true);
    }

    public static function set(Tenant $tenant, bool $allowed): void
    {
        $settings = (array) ($tenant->settings ?? []);
        $settings['meta_conversions'] = ['allowed' => $allowed] + (array) ($settings['meta_conversions'] ?? []);
        $settings['meta_conversions']['allowed'] = $allowed;
        $tenant->forceFill(['settings' => $settings])->save();
    }
}
