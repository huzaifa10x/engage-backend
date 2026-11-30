<?php

declare(strict_types=1);

namespace App\Domain\Crm\Services;

use App\Domain\Crm\Models\SettingsChange;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Who changed a settings page and when (handoff VIII.1): "Last changed by Waqar, 3 Dec 14:05".
 * One row per saved change; the page shows the newest.
 */
final class SettingsLog
{
    public function __construct(private readonly TenantContext $context) {}

    public function record(string $page, string $summary): void
    {
        $membership = $this->context->membership();
        $name = $membership !== null
            ? DB::table('users')->where('id', $membership->user_id)->value('name')
            : null;
        SettingsChange::query()->create([
            'page' => $page,
            'membership_id' => $membership?->id,
            'user_name' => is_string($name) ? $name : null,
            'summary' => mb_substr($summary, 0, 300),
            'changed_at' => now(),
        ]);
    }

    /** @return array{by: ?string, at: string, summary: string}|null */
    public static function last(string $page): ?array
    {
        $row = SettingsChange::query()->where('page', $page)->orderByDesc('changed_at')->first();

        return $row === null ? null : ['by' => $row->user_name, 'at' => $row->changed_at->toIso8601String(), 'summary' => $row->summary];
    }
}
