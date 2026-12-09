<?php

declare(strict_types=1);

namespace App\Http\Middleware\Admin;

use App\Application\WhatsApp\OwnNumberHealthCheck;
use App\Domain\Billing\Models\SalesLead;
use App\Domain\Identity\Enums\AdminAbility;
use App\Domain\Identity\Models\AdminAlert;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'admin';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'admin' => function () use ($request) {
                    $admin = $request->user('admin');

                    return $admin instanceof PlatformAdmin ? [
                        'id' => $admin->id,
                        'name' => $admin->name,
                        'email' => $admin->email,
                        'role' => $admin->role->value,
                        'role_label' => $admin->role->label(),
                        'abilities' => $admin->abilityValues(),
                    ] : null;
                },
            ],
            // Shown as a badge in the sidebar; only computed for admins who can see Inquiries.
            'newInquiries' => function () use ($request) {
                $admin = $request->user('admin');

                return $admin instanceof PlatformAdmin && in_array(AdminAbility::InquiriesView->value, $admin->abilityValues(), true)
                    ? SalesLead::query()->where('status', 'new')->count()
                    : 0;
            },
            // Own numbers (and their portfolio tokens) the daily check found a problem with: sidebar badge.
            'ownNumberAlerts' => function () use ($request) {
                $admin = $request->user('admin');

                return $admin instanceof PlatformAdmin && in_array(AdminAbility::NumbersConnect->value, $admin->abilityValues(), true)
                    ? app(OwnNumberHealthCheck::class)->attentionCount()
                    : 0;
            },
            // In-app alerts (the bell): the admin's latest ten, and how many are unread.
            'alerts' => function () use ($request) {
                $admin = $request->user('admin');
                if (! $admin instanceof PlatformAdmin) {
                    return ['unread' => 0, 'items' => []];
                }

                return app(TenantContext::class)->bypass(fn () => [
                    'unread' => AdminAlert::query()->where('platform_admin_id', $admin->id)->whereNull('read_at')->count(),
                    'items' => AdminAlert::query()->where('platform_admin_id', $admin->id)->latest('created_at')->limit(10)->get()
                        ->map(fn (AdminAlert $a) => ['id' => $a->id, 'title' => $a->title, 'body' => $a->body, 'path' => $a->path,
                            'read' => $a->read_at !== null, 'created_at' => $a->created_at->toIso8601String()])->all(),
                ]);
            },
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // Meta's own code and message under "Details" (Own numbers), for support to look up.
                'details' => fn () => $request->session()->get('details'),
            ],
            'env' => app()->environment(),
        ];
    }
}
