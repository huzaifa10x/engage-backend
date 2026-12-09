<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\WhatsApp;

use App\Application\WhatsApp\NumberAccess;
use App\Domain\Access\SystemRole;
use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Models\PhoneNumber;
use App\Domain\WhatsApp\Services\BusinessUsernames;
use App\Domain\WhatsApp\Services\UsernameRefused;
use App\Http\Controllers\Controller;
use App\Infrastructure\Meta\MetaApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings › Numbers › "WhatsApp username" card, one per connected number. Everyone who sees the
 * number can view it; only workspace Owners and Admins change it (every change is in the settings log).
 */
final class BusinessUsernameController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly NumberAccess $access, private readonly BusinessUsernames $usernames) {}

    public function show(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureCanSee($phoneNumber);

        return response()->json(['data' => $this->usernames->card($phoneNumber, ! $request->boolean('cached')) + ['can_edit' => $this->canEdit()]]);
    }

    public function suggestions(PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureCanSee($phoneNumber);
        try {
            return response()->json(['data' => $this->usernames->suggestions($phoneNumber)]);
        } catch (MetaApiException $e) {
            return response()->json(['data' => [], 'error' => BusinessUsernames::explain($e)]);
        }
    }

    /** Live format check, before anything is sent to Meta. */
    public function check(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureCanSee($phoneNumber);
        $data = $request->validate(['username' => ['required', 'string', 'max:64']]);

        return response()->json(['data' => ['valid' => BusinessUsernames::invalid($data['username']) === null, 'error' => BusinessUsernames::invalid($data['username'])]]);
    }

    public function store(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureCanEdit($phoneNumber);
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'reserved' => ['sometimes', 'boolean'],          // claiming one of Meta's reserved suggestions
            'force_transfer' => ['sometimes', 'boolean'],    // after 147005, the user confirmed the move
        ]);
        try {
            $result = $this->usernames->request($phoneNumber, $data['username'], (bool) ($data['reserved'] ?? false), (bool) ($data['force_transfer'] ?? false));
        } catch (UsernameRefused $e) {
            return response()->json(['error' => ['code' => 'username_refused', 'message' => $e->getMessage(), 'details' => ['reason' => $e->reason]]], 422);
        } catch (MetaApiException $e) {
            return $this->metaError($e);
        }

        return response()->json(['data' => $this->usernames->card($phoneNumber, false) + ['can_edit' => true, 'secured' => $result['secured'], 'result_status' => $result['status']]]);
    }

    public function destroy(PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureCanEdit($phoneNumber);
        try {
            $this->usernames->release($phoneNumber);
        } catch (MetaApiException $e) {
            return $this->metaError($e);
        }

        return response()->json(['data' => $this->usernames->card($phoneNumber, false) + ['can_edit' => true]]);
    }

    /** Meta's refusal in the standard error shape; details.action tells the card what to offer (see BusinessUsernames::explain). */
    private function metaError(MetaApiException $e): JsonResponse
    {
        $x = BusinessUsernames::explain($e);

        return response()->json(['error' => ['code' => 'username_meta_error', 'message' => $x['message'], 'details' => ['meta_code' => $x['code'], 'action' => $x['action']]]], 422);
    }

    private function canEdit(): bool
    {
        $role = $this->context->membership()?->loadMissing('role')->role;

        return $role !== null && $role->is_system && in_array($role->key, [SystemRole::Owner->value, SystemRole::Admin->value], true);
    }

    private function ensureCanSee(PhoneNumber $number): void
    {
        $this->access->ensureCanAccess($this->context->membership()?->loadMissing('role') ?? abort(403), $number);
    }

    private function ensureCanEdit(PhoneNumber $number): void
    {
        $this->ensureCanSee($number);
        abort_unless($this->canEdit(), 403, 'Only workspace Owners and Admins can change the WhatsApp username.');
    }
}
