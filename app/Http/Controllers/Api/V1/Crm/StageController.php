<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Crm;

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use App\Domain\Audit\AuditLogger;
use App\Domain\Crm\Models\ContactStageEvent;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Services\EnquiryStages;
use App\Domain\Crm\Services\PipelineSettings;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Timeline\Enquiry;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ContactResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Contacts & CRM › pipeline stages, a contact's stage, and its stage history. */
final class StageController extends Controller
{
    private const MAX_STAGES = 30;

    public function __construct(private readonly AuditLogger $audit, private readonly PipelineSettings $pipeline) {}

    public function index(Request $request): JsonResponse
    {
        $stages = CrmStage::query()->when(! $request->boolean('include_archived'), fn ($q) => $q->active())
            ->orderBy('position')->orderBy('created_at')->get();
        $counts = Contact::query()->whereNotNull('stage_id')->groupBy('stage_id')->selectRaw('stage_id, count(*) AS n')->pluck('n', 'stage_id');
        $enquiries = Enquiry::query()->whereNotNull('stage_id')->groupBy('stage_id')->selectRaw('stage_id, count(*) AS n')->pluck('n', 'stage_id');

        return response()->json(['data' => $stages->map(fn (CrmStage $s) => $s->summary() + [
            'position' => $s->position,
            'contacts' => (int) ($counts[$s->id] ?? 0),
            'enquiries' => (int) ($enquiries[$s->id] ?? 0),
            'archived' => $s->archived_at !== null,
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'color' => ['nullable', Rule::in(CrmStage::COLORS)],
            // Won and Lost are fixed: exactly one of each (handoff IV.1). New stages are open ones.
            'group' => ['nullable', Rule::in([CrmStage::OPEN])],
        ]);
        if (CrmStage::query()->active()->count() >= self::MAX_STAGES) {
            throw ValidationException::withMessages(['name' => 'A pipeline can have up to '.self::MAX_STAGES.' stages.']);
        }
        $this->ensureUniqueName(trim($data['name']));

        $stage = CrmStage::query()->create([
            'name' => trim($data['name']),
            'color' => $data['color'] ?? 'grey',
            'group' => CrmStage::OPEN,
            'position' => (int) CrmStage::query()->active()->where('group', CrmStage::OPEN)->max('position') + 1,
        ]);
        $this->pipeline->renumber();
        $stage->refresh();
        $this->audit->record('crm_stage.created', $stage, after: $stage->summary());

        return response()->json(['data' => $stage->summary() + ['position' => $stage->position, 'contacts' => 0]], 201);
    }

    /** Creates the default pipeline (New, Qualified, Quoted, Booked, Won, Lost) for a workspace with no stages. */
    public function suggest(): JsonResponse
    {
        if (CrmStage::query()->active()->exists()) {
            throw ValidationException::withMessages(['stages' => 'This workspace already has stages.']);
        }
        DB::transaction(function () {
            foreach (CrmStage::SUGGESTED as $i => $s) {
                CrmStage::query()->create($s + ['position' => $i + 1]);
            }
        });
        $this->audit->record('crm_stage.suggested_created');

        return $this->index(request());
    }

    public function update(Request $request, CrmStage $stage): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:40'],
            'color' => ['sometimes', Rule::in(CrmStage::COLORS)],
            // A stage's group never changes: Won and Lost are fixed, one of each (handoff IV.1).
            'group' => ['sometimes', Rule::in([$stage->group])],
        ]);
        abort_if($stage->archived_at !== null, 422, 'Archived stages cannot be changed.');
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            $this->ensureUniqueName($data['name'], $stage->id);
        }
        $before = $stage->summary();
        $stage->fill($data)->save();
        $this->audit->record('crm_stage.updated', $stage, before: $before, after: $stage->summary());

        return response()->json(['data' => $stage->summary() + ['position' => $stage->position]]);
    }

    /** New order: every active stage id, top to bottom. */
    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:'.self::MAX_STAGES], 'ids.*' => ['uuid']]);
        // Won and Lost always stay last; only open stages are reordered (they may be sent or left out).
        $closed = CrmStage::query()->active()->where('group', '!=', CrmStage::OPEN)->pluck('id')->all();
        $ids = array_values(array_diff($data['ids'], $closed));
        $active = CrmStage::query()->active()->where('group', CrmStage::OPEN)->pluck('id')->all();
        if (array_diff($active, $ids) !== [] || array_diff($ids, $active) !== [] || count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ids' => 'Send every active stage once.']);
        }
        DB::transaction(function () use ($ids) {
            foreach ($ids as $i => $id) {
                CrmStage::query()->whereKey($id)->update(['position' => $i + 1]);
            }
            $this->pipeline->renumber();
        });

        return $this->index($request);
    }

    /**
     * Removes a stage. Every enquiry on it (open or closed, current or not) must be moved first, and
     * the pipeline always keeps at least one Open, one Won and one Lost stage. A stage that appears in
     * any history is archived (kept for reports and can be restored), otherwise it is deleted.
     */
    public function destroy(CrmStage $stage): JsonResponse
    {
        if ($stage->group !== CrmStage::OPEN) {
            throw ValidationException::withMessages(['stage' => 'Won and Lost are fixed stages. Rename them instead.']);
        }
        $enquiries = Enquiry::query()->where('stage_id', $stage->id)->count();
        if ($enquiries > 0 || Contact::query()->withTrashed()->where('stage_id', $stage->id)->exists()) {
            throw ValidationException::withMessages(['stage' => $enquiries === 1
                ? '1 enquiry is in this stage. Move it to another stage first.'
                : "{$enquiries} enquiries are in this stage. Move them to another stage first."]);
        }
        $this->ensureGroupKept($stage, 'Archiving');
        $used = ContactStageEvent::query()->where(fn ($q) => $q->where('from_stage_id', $stage->id)->orWhere('to_stage_id', $stage->id))->exists();
        $used ? $stage->forceFill(['archived_at' => now()])->save() : $stage->delete();
        $this->audit->record($used ? 'crm_stage.archived' : 'crm_stage.deleted', $used ? $stage : null, before: $stage->summary());

        return response()->json(null, 204);
    }

    /** Brings an archived stage back at the end of its group's place in the order. */
    public function restore(CrmStage $stage): JsonResponse
    {
        abort_if($stage->archived_at === null, 422, 'This stage is not archived.');
        if ($stage->group !== CrmStage::OPEN && CrmStage::query()->active()->where('group', $stage->group)->exists()) {
            throw ValidationException::withMessages(['stage' => 'There is already a '.ucfirst($stage->group).' stage. A pipeline has exactly one.']);
        }
        if (CrmStage::query()->active()->count() >= self::MAX_STAGES) {
            throw ValidationException::withMessages(['stage' => 'A pipeline can have up to '.self::MAX_STAGES.' stages.']);
        }
        $this->ensureUniqueName($stage->name);
        $stage->forceFill(['archived_at' => null, 'position' => (int) CrmStage::query()->active()->where('group', CrmStage::OPEN)->max('position') + 1])->save();
        $this->pipeline->renumber();
        $stage->refresh();
        $this->audit->record('crm_stage.restored', $stage, after: $stage->summary());

        return response()->json(['data' => $stage->summary() + ['position' => $stage->position, 'contacts' => 0]]);
    }

    /**
     * Moves the contact's current enquiry to a stage (item 4). The screen sends the stage version it
     * loaded: if someone changed the stage since, nothing is overwritten (409, "This lead was updated by …").
     */
    public function move(Request $request, Contact $contact, EnquiryStages $stages): ContactResource
    {
        abort_unless(app(TenantContext::class)->can(Permission::StagesChange), 403, 'You are not allowed to change stages.');
        $data = $request->validate([
            'stage_id' => ['present', 'nullable', 'uuid'],
            'version' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:200'],   // Lost reason, or the reference for Won without a verified payment
            'enquiry_id' => ['nullable', 'uuid'],            // another enquiry of this contact (default: the current one)
            // Where the change is made: the chat sidebar and Growth Hub › Leads for anyone who may change
            // stages; the Contacts & CRM edit form for Owners and Admins only.
            'via' => ['sometimes', 'in:chat,leads,contact'],
        ]);
        $via = $data['via'] ?? 'chat';
        if ($via === 'contact') {
            $role = app(TenantContext::class)->membership()?->role?->systemRole();
            abort_unless(in_array($role, [SystemRole::Owner, SystemRole::Admin], true), 403, 'Only Owners and Admins change the stage from the contact record.');
        }
        $enquiry = isset($data['enquiry_id']) ? Enquiry::query()->where('contact_id', $contact->id)->findOrFail($data['enquiry_id']) : null;
        $stages->move($contact, $data['stage_id'], 'user', (int) $data['version'], $data['reason'] ?? null, enquiry: $enquiry);

        return ContactResource::make($contact->load('stage'));
    }

    public function history(Contact $contact): JsonResponse
    {
        $events = ContactStageEvent::query()->where('contact_id', $contact->id)->orderByDesc('changed_at')->limit(200)->get();
        $ids = $events->flatMap(fn (ContactStageEvent $e) => [$e->from_stage_id, $e->to_stage_id])->filter()->unique();
        $names = CrmStage::query()->whereIn('id', $ids)->get()->keyBy('id');
        $members = DB::table('tenant_memberships')->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->whereIn('tenant_memberships.id', $events->pluck('changed_by_membership_id')->filter()->unique())
            ->pluck('users.name', 'tenant_memberships.id');

        return response()->json(['data' => $events->map(fn (ContactStageEvent $e) => [
            'id' => $e->id,
            'from' => $e->from_stage_id ? $names[$e->from_stage_id]?->summary() : null,
            'to' => $e->to_stage_id ? $names[$e->to_stage_id]?->summary() : null,
            'changed_by' => $e->changed_by_membership_id ? ($members[$e->changed_by_membership_id] ?? 'A teammate') : null,
            'source' => $e->source,
            'reason' => $e->reason,
            'version' => $e->version,
            'enquiry_id' => $e->enquiry_id,
            'changed_at' => $e->changed_at->toIso8601String(),
        ])]);
    }

    /** Open, Won and Lost each keep at least one active stage: reports and closing rely on them. */
    private function ensureGroupKept(CrmStage $stage, string $doing): void
    {
        $left = CrmStage::query()->active()->where('group', $stage->group)->whereKeyNot($stage->id)->count();
        if ($left === 0) {
            $label = ucfirst($stage->group);
            throw ValidationException::withMessages(['stage' => "{$doing} this stage would leave no {$label} stage. Keep at least one Open, one Won and one Lost stage."]);
        }
    }

    private function ensureUniqueName(string $name, ?string $except = null): void
    {
        $taken = CrmStage::query()->active()->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except, fn ($q, $id) => $q->whereKeyNot($id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'A stage with this name already exists.']);
        }
    }
}
