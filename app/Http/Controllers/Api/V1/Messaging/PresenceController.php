<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Domain\Access\SystemRole;
use App\Domain\Analytics\PilotMeasures;
use App\Domain\Messaging\Services\AutoAssign;
use App\Domain\Messaging\Services\Presence;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Available / Away (Inbox and CRM handoff II.3): the switch in the top bar (desktop) and on More and
 * Home (phone), the activity signal both send on real use, and who is available (Owners and Admins).
 */
final class PresenceController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => Presence::summary($this->member())]);
    }

    public function update(Request $request, AutoAssign $assign): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:available,away']]);
        $member = $this->member();
        if (Presence::set($member, $data['status'])) {
            $assign->handOut($member);   // chats waiting in Unassigned go out now
        }

        return response()->json(['data' => Presence::summary($member)]);
    }

    /** Real use on desktop or the phone (clicks, typing, scrolling, opening chats), sent at most once a minute. */
    public function activity(AutoAssign $assign): JsonResponse
    {
        $member = $this->member();
        if (Presence::touch($member)) {
            $assign->handOut($member);
        }

        return response()->json(['data' => Presence::summary($member)]);
    }

    /** The CRM panel or the deal drawer was opened today (pilot measure "still used", handoff XII.5). */
    public function usage(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:panel,drawer']]);
        $member = $this->member();
        DB::table('crm_usage_days')->insertOrIgnore([
            'tenant_id' => $member->tenant_id, 'membership_id' => $member->id, 'day' => now('Asia/Dubai')->toDateString(), 'kind' => $data['kind'],
        ]);

        return response()->json(null, 204);
    }

    /** The pilot measures for a period (default: the last 7 days), for Owners and Admins. */
    public function pilotMeasures(Request $request, PilotMeasures $measures): JsonResponse
    {
        $role = $this->member()->role?->systemRole();
        abort_unless(in_array($role, [SystemRole::Owner, SystemRole::Admin], true), 403);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $to = isset($data['to']) ? Carbon::parse($data['to']) : now();
        $from = isset($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subWeek();

        return response()->json(['data' => $measures->for($from, $to)]);
    }

    /** Owners and Admins see who is available. */
    public function team(): JsonResponse
    {
        $role = $this->member()->role?->systemRole();
        abort_unless(in_array($role, [SystemRole::Owner, SystemRole::Admin], true), 403, 'Only Owners and Admins see who is available.');
        $members = TenantMembership::query()->active()->get();
        $names = DB::table('users')->whereIn('id', $members->pluck('user_id'))->pluck('name', 'id');

        return response()->json(['data' => $members->map(fn (TenantMembership $m) => ['membership_id' => $m->id, 'name' => $names[$m->user_id] ?? null] + Presence::summary($m))
            ->sortBy([['available', 'desc'], ['name', 'asc']])->values()]);
    }

    private function member(): TenantMembership
    {
        return $this->context->membership() ?? abort(403);
    }
}
