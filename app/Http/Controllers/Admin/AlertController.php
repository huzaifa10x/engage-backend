<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\Models\AdminAlert;
use App\Domain\Identity\Models\PlatformAdmin;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The Super Admin bell: marks the signed-in admin's in-app alerts as read. */
final class AlertController extends Controller
{
    public function read(Request $request, TenantContext $context): RedirectResponse
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof PlatformAdmin, 403);

        $context->bypass(fn () => AdminAlert::query()->where('platform_admin_id', $admin->id)->whereNull('read_at')->update(['read_at' => now()]));

        return back();
    }
}
