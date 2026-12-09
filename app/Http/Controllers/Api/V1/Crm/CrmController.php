<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Crm;

use App\Application\Crm\BulkEditContacts;
use App\Application\Crm\ContactImporter;
use App\Application\Crm\TagCatalog;
use App\Domain\Access\PhoneVisibility;
use App\Domain\Audit\AuditLogger;
use App\Domain\Crm\Models\ContactField;
use App\Domain\Crm\Models\ContactTag;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Models\NextStep;
use App\Domain\Crm\Models\Segment;
use App\Domain\Crm\Services\CustomFields;
use App\Domain\Crm\Services\SegmentQuery;
use App\Domain\Crm\Services\SettingsLog;
use App\Domain\Messaging\Enums\ConsentState;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Messaging\Services\ContactSearch;
use App\Domain\Plans\Entitlements\EntitlementService;
use App\Domain\Plans\FeatureKey;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Timeline\Enquiry;
use App\Domain\Timeline\Timeline;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Contacts & CRM: tags, custom fields, segments (saved rules), CSV import and export. */
final class CrmController extends Controller
{
    public function __construct(
        private readonly SegmentQuery $segments,
        private readonly EntitlementService $entitlements,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly SettingsLog $settingsLog,
    ) {}

    // ── Tags ───────────────────────────────────────────────────────────────────────────────

    public function tags(): JsonResponse
    {
        $counts = collect(DB::select('SELECT tag, count(*) AS contacts FROM contacts, unnest(tags) AS tag WHERE tenant_id = ? AND deleted_at IS NULL GROUP BY tag', [$this->context->id()]))
            ->mapWithKeys(fn (object $row) => [(string) $row->tag => (int) $row->contacts]);

        return response()->json(['data' => ContactTag::query()->orderBy('name')->get()->map(fn (ContactTag $t) => [
            'id' => $t->id, 'name' => $t->name, 'contacts' => $counts[$t->name] ?? 0,
        ])]);
    }

    public function storeTag(Request $request, TagCatalog $tags): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:40']]);
        $name = $tags->ensure([$data['name']], 'name')[0] ?? throw ValidationException::withMessages(['name' => 'Enter a tag name.']);

        return response()->json(['data' => ['name' => $name]], 201);
    }

    /** Deletes the tag and removes it from every contact. */
    public function destroyTag(ContactTag $tag): JsonResponse
    {
        $tagged = Contact::query()->withTrashed()->whereRaw('tags @> ARRAY[?]::text[]', [$tag->name]);
        $ids = (clone $tagged)->pluck('id')->all();
        $tagged->update(['tags' => DB::raw('array_remove(tags, '.DB::getPdo()->quote($tag->name).')')]);
        // One query removes it everywhere: each contact's history still shows the removal.
        Timeline::bulk(Timeline::TAG_DELETED, function () use ($ids, $tag): void {
            foreach ($ids as $id) {
                Timeline::record((string) $id, 'tag.removed', null, 'contact', (string) $id, ['tag' => $tag->name]);
            }
        });
        $tag->delete();
        $this->audit->record('tag.deleted', null, meta: ['name' => $tag->name]);

        return response()->json(null, 204);
    }

    /** Add / remove tags on many contacts at once (table selection). */
    public function bulkTag(Request $request, TagCatalog $tags): JsonResponse
    {
        $data = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1', 'max:500'],
            'contact_ids.*' => ['uuid'],
            'add' => ['nullable', 'array', 'max:20'],
            'remove' => ['nullable', 'array', 'max:20'],
        ]);
        $add = $tags->ensure((array) ($data['add'] ?? []), 'add');
        $remove = array_map(fn ($t) => trim((string) $t), (array) ($data['remove'] ?? []));

        $changed = 0;
        Timeline::bulk(Timeline::BULK_UPDATE, function () use ($data, $add, $remove, &$changed): void {
            Contact::query()->whereIn('id', $data['contact_ids'])->get()->each(function (Contact $contact) use ($add, $remove, &$changed): void {
                $contact->tags = array_values(array_diff(array_unique(array_merge($contact->tags, $add)), $remove));
                $changed += $contact->isDirty('tags') ? (int) $contact->save() : 0;
            });
        });

        return response()->json(['data' => ['updated' => $changed]]);
    }

    /**
     * Edit the selected contacts together: tags, one custom field, stage, consent. `confirm_count` is
     * the number of contacts the teammate confirmed in the dialog.
     */
    public function bulkEdit(Request $request, BulkEditContacts $bulk): JsonResponse
    {
        $data = $request->validate([
            'contact_ids' => ['required', 'array', 'min:1', 'max:'.BulkEditContacts::MAX],
            'contact_ids.*' => ['uuid'],
            'confirm_count' => ['required', 'integer', 'min:1'],
            'tags_add' => ['nullable', 'array', 'max:20'],
            'tags_add.*' => ['string', 'max:40'],
            'tags_remove' => ['nullable', 'array', 'max:20'],
            'tags_remove.*' => ['string', 'max:40'],
            'field' => ['nullable', 'array'],
            'field.key' => ['required_with:field', 'string', 'max:40'],
            'field.value' => ['nullable'],
            'stage' => ['nullable', 'array'],
            'stage.id' => ['nullable', 'uuid'],
            'stage.reason' => ['nullable', 'string', 'max:200'],
            'consent' => ['nullable', 'array'],
            'consent.state' => ['required_with:consent', Rule::in([ConsentState::OptedIn->value, ConsentState::OptedOut->value])],
            'consent.note' => ['nullable', 'string', 'max:190'],
        ]);

        $changes = array_intersect_key($data, array_flip(['tags_add', 'tags_remove', 'field', 'consent']));
        if ($request->has('stage')) {
            $changes['stage'] = ['id' => $data['stage']['id'] ?? null, 'reason' => $data['stage']['reason'] ?? null];
        }

        return response()->json(['data' => $bulk->apply($data['contact_ids'], $changes, (int) $data['confirm_count'])]);
    }

    // ── Custom fields ──────────────────────────────────────────────────────────────────────

    /** The workspace's custom fields, and what its plan allows (for the "3 of 5 fields" line and the type picker). */
    public function fields(CustomFields $custom): JsonResponse
    {
        $allowance = $custom->allowance($this->context->tenant());

        $fields = ContactField::query()->orderBy('position')->orderBy('label')->get();
        // How many contacts have a value, and how many saved segments use the field (shown before delete).
        $values = $fields->isEmpty() ? [] : (array) DB::selectOne('SELECT '.$fields->map(fn (ContactField $f, int $i) => "count(*) FILTER (WHERE coalesce(custom_fields->>:k{$i}, '') <> '') AS c{$i}")->implode(', ')
            .' FROM contacts WHERE deleted_at IS NULL', $fields->mapWithKeys(fn (ContactField $f, int $i) => ["k{$i}" => $f->key])->all());
        $segments = Segment::query()->get(['rules']);
        // "4 of 17": the share of contacts that have each field filled in.
        $total = (int) (DB::selectOne('SELECT count(*) AS n FROM contacts WHERE deleted_at IS NULL')->n ?? 0);

        return response()->json([
            'data' => $fields->map(fn (ContactField $f, int $i) => $this->field($f) + [
                'contacts' => (int) ($values["c{$i}"] ?? 0),
                'segments' => $segments->filter(fn (Segment $seg) => str_contains((string) json_encode($seg->rules), '"attr:'.$f->key.'"'))->count(),
            ]),
            'meta' => $allowance + ['used' => $fields->count(), 'contacts' => $total, 'last_changed' => SettingsLog::last('fields')],
        ]);
    }

    public function storeField(Request $request, CustomFields $custom): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'type' => ['nullable', 'string', Rule::in([...CustomFields::BASIC_TYPES, ...CustomFields::ADVANCED_TYPES])],
            'options' => ['nullable', 'array', 'max:50'],
            'options.*' => ['nullable', 'string', 'max:80'],
            'rules' => ['nullable', 'array'],
        ] + self::FIELD_SETTINGS);
        $tenant = $this->context->tenant();
        $type = $data['type'] ?? 'text';
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($data['label'])), '_');
        if ($key === '' || in_array($key, CustomFields::RESERVED, true)) {
            throw ValidationException::withMessages(['label' => 'Choose a different field name.']);
        }
        if (ContactField::query()->where('key', mb_substr($key, 0, 40))->exists()) {
            throw ValidationException::withMessages(['label' => 'A field with this name already exists.']);
        }
        $definition = $custom->definition($tenant, $type, $data);

        $field = $this->entitlements->withinLimit($tenant, FeatureKey::CustomFields, 1, function () use ($custom, $tenant, $key, $data, $type, $definition) {
            // "Unlimited" plans are unlimited within fair use; beyond it, support raises the ceiling.
            $fairUse = $custom->allowance($tenant)['fair_use'];
            if ($fairUse !== null && ContactField::query()->count() >= $fairUse) {
                throw ValidationException::withMessages(['label' => "You have {$fairUse} custom fields, the fair-use ceiling of your plan. Contact support if you need more."]);
            }

            return ContactField::query()->create(['key' => mb_substr($key, 0, 40), 'label' => $data['label'], 'type' => $type] + $definition
                + $this->fieldSettings($data) + ['position' => (int) ContactField::query()->max('position') + 1]);
        });
        $this->audit->record('contact_field.created', null, after: $this->field($field), meta: ['field_id' => $field->id]);
        $this->settingsLog->record('fields', "Added {$field->label}");

        return response()->json(['data' => $this->field($field)], 201);
    }

    /**
     * Rename a field or change its choices and rules. The key (where values are stored) and the type
     * stay, so values already on contacts keep their meaning.
     */
    public function updateField(Request $request, ContactField $field, CustomFields $custom): JsonResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:60'],
            'options' => ['sometimes', 'nullable', 'array', 'max:50'],
            'options.*' => ['nullable', 'string', 'max:80'],
            'rules' => ['sometimes', 'nullable', 'array'],
            'type' => ['sometimes', Rule::in([$field->type])],   // chosen when the field is created; never changes
        ] + self::FIELD_SETTINGS);
        $before = $this->field($field);
        $oldOptions = $field->options ?? [];
        $definition = $custom->definition($this->context->tenant(), $field->type, [
            'options' => array_key_exists('options', $data) ? $data['options'] : $field->options,
            'rules' => array_key_exists('rules', $data) ? $data['rules'] : $field->rules,
        ]);
        $field->forceFill(array_filter(['label' => $data['label'] ?? null]) + $definition + $this->fieldSettings($data))->save();
        // A dropdown option that was removed is cleared from the contacts that had it.
        $gone = array_values(array_diff($oldOptions, $field->options ?? []));
        if ($field->type === 'select' && $gone !== []) {
            Contact::query()->whereIn(DB::raw('custom_fields->>'.DB::getPdo()->quote($field->key)), $gone)
                ->update(['custom_fields' => DB::raw('custom_fields - '.DB::getPdo()->quote($field->key))]);
        }
        $this->audit->record('contact_field.updated', null, before: $before, after: $this->field($field), meta: ['field_id' => $field->id]);
        if ($before !== $this->field($field)) {
            $this->settingsLog->record('fields', $before['label'] !== $field->label ? "Renamed {$before['label']} to {$field->label}" : "Changed {$field->label}");
        }

        return response()->json(['data' => $this->field($field)]);
    }

    /** Removes the definition; values already stored on contacts are kept. */
    public function destroyField(ContactField $field): JsonResponse
    {
        $this->audit->record('contact_field.deleted', null, before: $this->field($field), meta: ['field_id' => $field->id]);
        $field->delete();
        $this->settingsLog->record('fields', "Deleted {$field->label}");

        return response()->json(null, 204);
    }

    /** New field order: every field id, top to bottom. */
    public function reorderFields(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['uuid']]);
        $all = ContactField::query()->pluck('id')->all();
        if (array_diff($all, $data['ids']) !== [] || array_diff($data['ids'], $all) !== [] || count($data['ids']) !== count(array_unique($data['ids']))) {
            throw ValidationException::withMessages(['ids' => 'Send every field once.']);
        }
        DB::transaction(function () use ($data) {
            foreach (array_values($data['ids']) as $i => $id) {
                ContactField::query()->whereKey($id)->update(['position' => $i + 1]);
            }
        });
        $this->settingsLog->record('fields', 'Changed the field order');

        return $this->fields(app(CustomFields::class));
    }

    /** Group, help text, Required (shown as Missing) and Show in Inbox (handoff VI.3). */
    private const FIELD_SETTINGS = [
        'group' => ['sometimes', 'nullable', 'string', 'max:60'],
        'help' => ['sometimes', 'nullable', 'string', 'max:200'],
        'required' => ['sometimes', 'boolean'],
        'show_in_inbox' => ['sometimes', 'boolean'],
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fieldSettings(array $data): array
    {
        $out = [];
        foreach (['group', 'help'] as $text) {
            if (array_key_exists($text, $data)) {
                $value = trim((string) $data[$text]);
                $out[$text] = $value === '' ? null : $value;
            }
        }
        foreach (['required', 'show_in_inbox'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $out[$flag] = (bool) $data[$flag];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function field(ContactField $f): array
    {
        return ['id' => $f->id, 'key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'options' => $f->options, 'rules' => (object) ($f->rules ?? []),
            'group' => $f->group, 'help' => $f->help, 'required' => (bool) $f->required, 'show_in_inbox' => (bool) $f->show_in_inbox, 'position' => (int) $f->position];
    }

    // ── Segments ───────────────────────────────────────────────────────────────────────────

    public function segmentsIndex(): JsonResponse
    {
        return response()->json(['data' => Segment::query()->orderBy('created_at')->orderBy('id')->get()->map(fn (Segment $s) => $this->segment($s, withCounts: true))]);
    }

    public function storeSegment(Request $request): JsonResponse
    {
        $data = $this->segmentInput($request);
        if (Segment::query()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'A segment with this name already exists.']);
        }

        $segment = $this->entitlements->withinLimit($this->context->tenant(), FeatureKey::SavedSegments, 1,
            fn () => Segment::query()->create($data + ['created_by_membership_id' => $this->context->membership()?->id]));
        $this->audit->record('segment.created', $segment, meta: ['name' => $segment->name, 'to' => $this->counts($segment->match, $segment->rules)['matched']]);

        return response()->json(['data' => $this->segment($segment, withCounts: true)], 201);
    }

    public function updateSegment(Request $request, Segment $segment): JsonResponse
    {
        $data = $this->segmentInput($request);
        if (Segment::query()->where('name', $data['name'])->whereKeyNot($segment->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'A segment with this name already exists.']);
        }
        $from = $this->counts($segment->match, $segment->rules)['matched'];
        $segment->fill($data)->save();
        // The segment's Activity tab (prototype): "Edited by Muhammad: 5 → 3 contacts".
        $this->audit->record('segment.updated', $segment, meta: ['name' => $segment->name, 'from' => $from, 'to' => $this->counts($segment->match, $segment->rules)['matched']]);

        return response()->json(['data' => $this->segment($segment, withCounts: true)]);
    }

    public function destroySegment(Segment $segment): JsonResponse
    {
        $segment->delete();

        return response()->json(null, 204);
    }

    /**
     * Segments › Follow-up list (prototype): one follow-up per contact in the segment, assigned to the
     * contact owner (no owner: the person creating it) unless one teammate is chosen, linked to the
     * contact's active deal. Contacts who already have an open follow-up can be skipped.
     */
    public function segmentFollowUps(Request $request, Segment $segment): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'due_at' => ['required', 'date'],
            'assigned_membership_id' => ['nullable', 'uuid', Rule::exists('tenant_memberships', 'id')->where('tenant_id', $this->context->tenant()->id)],
            'skip_existing' => ['nullable', 'boolean'],
        ]);
        $me = $this->context->membership()?->id;
        $contacts = $this->segments->apply(Contact::query(), $segment->match, $segment->rules)->limit(2000)->get(['id', 'owner_membership_id']);
        $busy = ($data['skip_existing'] ?? true)
            ? NextStep::query()->whereIn('contact_id', $contacts->pluck('id'))->open()->pluck('contact_id')->flip() : collect();
        $closed = CrmStage::query()->whereIn('group', [CrmStage::WON, CrmStage::LOST])->pluck('id');
        $deals = Enquiry::query()->whereIn('contact_id', $contacts->pluck('id'))->where(fn ($q) => $q->whereNull('stage_id')->orWhereNotIn('stage_id', $closed))
            ->orderByDesc('updated_at')->get(['id', 'contact_id'])->unique('contact_id')->pluck('id', 'contact_id');
        $created = 0;
        DB::transaction(function () use ($contacts, $busy, $deals, $data, $me, &$created) {
            foreach ($contacts as $c) {
                if ($busy->has($c->id)) {
                    continue;
                }
                $step = NextStep::query()->create([
                    'contact_id' => $c->id, 'enquiry_id' => $deals[$c->id] ?? null, 'type' => 'message', 'title' => $data['title'], 'due_at' => Carbon::parse($data['due_at']),
                    'assigned_membership_id' => $data['assigned_membership_id'] ?? $c->owner_membership_id ?? $me, 'created_by_membership_id' => $me,
                ]);
                Timeline::record($c->id, 'next_step.added', null, 'next_step', $step->id, ['type' => 'message', 'type_label' => 'Message', 'title' => $step->title, 'due_at' => $step->due_at->toIso8601String()], enquiryId: $step->enquiry_id);
                $created++;
            }
        });
        $this->audit->record('segment.follow_ups', $segment, meta: ['segment' => $segment->name, 'created' => $created]);

        return response()->json(['data' => ['created' => $created, 'skipped' => $contacts->count() - $created]]);
    }

    /**
     * A segment's Activity tab (prototype): created, edited (with how many contacts before and after),
     * follow-up lists made from it and campaigns sent to it, newest first.
     */
    public function segmentActivity(Segment $segment): JsonResponse
    {
        $names = fn (array $ids) => DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');
        $logs = DB::table('audit_log')->where('entity_type', $segment->getMorphClass())->where('entity_id', (string) $segment->id)
            ->whereIn('action', ['segment.created', 'segment.updated', 'segment.follow_ups'])->orderByDesc('created_at')->limit(50)->get();
        $who = $names($logs->where('actor_type', 'user')->pluck('actor_id')->all());
        $rows = $logs->map(function (object $l) use ($who) {
            $meta = (array) json_decode((string) ($l->meta ?? '[]'), true);
            $by = $l->actor_type === 'user' ? ($who[$l->actor_id] ?? 'A teammate') : 'engageX';

            return ['at' => Carbon::parse((string) $l->created_at)->toIso8601String(), 'text' => match ($l->action) {
                'segment.created' => "Created by {$by}",
                'segment.updated' => "Edited by {$by}: ".($meta['from'] ?? '?').' → '.($meta['to'] ?? '?').' contacts',
                default => "Follow-up list made by {$by}: ".($meta['created'] ?? 0).' follow-ups',
            }];
        });
        $campaigns = DB::table('campaigns')->where('segment_id', $segment->id)->whereIn('status', ['sending', 'completed'])
            ->orderByDesc(DB::raw('coalesce(started_at, created_at)'))->limit(20)->get(['name', 'started_at', 'created_at']);
        foreach ($campaigns as $c) {
            $rows->push(['at' => Carbon::parse((string) ($c->started_at ?? $c->created_at))->toIso8601String(), 'text' => "Campaign “{$c->name}” sent"]);
        }

        return response()->json(['data' => $rows->sortByDesc('at')->values()]);
    }

    /** Live "who fits / who may be messaged" for a rule being edited or an audience being chosen. */
    public function previewSegment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'segment_id' => ['nullable', 'uuid'],
            'match' => ['nullable', Rule::in(['all', 'any'])],
            'rules' => ['nullable', 'array', 'max:20'],
        ]);
        if (isset($data['segment_id'])) {
            $segment = Segment::query()->findOrFail($data['segment_id']);
            [$match, $rules] = [$segment->match, $segment->rules];
        } else {
            [$match, $rules] = [$data['match'] ?? 'all', $this->segments->normalize((array) ($data['rules'] ?? []))];
        }

        return response()->json(['data' => $this->counts($match, $rules)]);
    }

    // ── Import / export ────────────────────────────────────────────────────────────────────

    public function import(Request $request, ContactImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:40'],
            'opted_in' => ['nullable', 'boolean'],
            'consent_source' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json(['data' => Timeline::bulk(Timeline::IMPORT, fn () => $importer->import($data['file'], array_values((array) ($data['tags'] ?? [])), (bool) ($data['opted_in'] ?? false), $data['consent_source'] ?? null))]);
    }

    /**
     * The contacts an export contains: everything, or narrowed by segment, tag, consent, field
     * conditions, search, the number they were synced from and the date they were added.
     *
     * @return array{0: Builder<Contact>, 1: ?Segment, 2: array<string, mixed>}
     */
    private function exportQuery(Request $request): array
    {
        $data = $request->validate([
            'segment_id' => ['nullable', 'uuid'], 'tag' => ['nullable', 'string', 'max:40'],
            'consent' => ['nullable', Rule::in(['unknown', 'opted_in', 'opted_out'])], 'filter' => ['nullable'],
            'q' => ['nullable', 'string', 'max:100'], 'synced_from' => ['nullable', 'uuid'], 'source' => ['nullable', 'string', 'max:40'],
            'added_from' => ['nullable', 'date'], 'added_to' => ['nullable', 'date', 'after_or_equal:added_from'],
        ]);
        $segment = isset($data['segment_id']) ? Segment::query()->findOrFail($data['segment_id']) : null;
        $filter = $this->segments->filter($data['filter'] ?? null);
        $zone = $this->context->tenant()->timezone ?: 'UTC';

        $query = Contact::query()
            ->when($segment, fn (Builder $q) => $this->segments->apply($q, $segment->match, $segment->rules))
            ->when($filter, fn (Builder $q) => $this->segments->apply($q, $filter['match'], $filter['rules']))
            ->when($data['consent'] ?? null, fn (Builder $q, string $c) => $q->where('consent_state', $c))
            ->when($data['tag'] ?? null, fn (Builder $q, string $tag) => $q->whereRaw('tags @> ARRAY[?]::text[]', [$tag]))
            ->when($data['synced_from'] ?? null, fn (Builder $q, string $id) => $q->where('synced_from_phone_number_id', $id))
            ->when($data['source'] ?? null, fn (Builder $q, string $source) => $q->where('source', $source))
            // Whole days in the workspace's time zone.
            ->when($data['added_from'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '>=', Carbon::parse($d, $zone)->startOfDay()->utc()))
            ->when($data['added_to'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '<=', Carbon::parse($d, $zone)->endOfDay()->utc()))
            ->when($data['q'] ?? null, function (Builder $q, string $term) {
                $digits = preg_replace('/\D+/', '', $term);
                $q->where(fn (Builder $w) => $w
                    ->where('name', 'ilike', "%{$term}%")
                    ->orWhere('profile_name', 'ilike', "%{$term}%")
                    ->tap(fn (Builder $w) => ContactSearch::orIdentity($w, $term))
                    ->orWhere('email', 'ilike', "%{$term}%")
                    ->when($digits !== '', fn (Builder $w) => $w->orWhere('wa_id', 'like', "%{$digits}%")));
            });

        return [$query, $segment, $data];
    }

    /** How many contacts an export with these filters would contain (shown before downloading). */
    public function exportCount(Request $request): JsonResponse
    {
        [$query] = $this->exportQuery($request);

        return response()->json(['data' => ['count' => $query->count()]]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$query, $segment, $data] = $this->exportQuery($request);
        $query->orderBy('created_at');
        $keys = ContactField::query()->orderBy('key')->pluck('key')->all();
        $this->audit->record('contacts.exported', null, meta: array_filter([
            'segment' => $segment?->name, 'tag' => $data['tag'] ?? null, 'consent' => $data['consent'] ?? null,
            'search' => $data['q'] ?? null, 'added_from' => $data['added_from'] ?? null, 'added_to' => $data['added_to'] ?? null,
        ]));

        // The body is streamed after the request middleware has finished, so the workspace context
        // is re-entered for the duration of the stream.
        $tenant = $this->context->tenant();
        $membership = $this->context->membership();
        // The username is always exported; the BSUID only for workspace Owners and Admins.
        $role = $membership?->role;
        $withBsuid = $role !== null && $role->is_system && in_array($role->key, ['owner', 'admin'], true);

        return response()->streamDownload(fn () => $this->context->run($tenant, function () use ($query, $keys, $withBsuid): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['phone', 'username', ...($withBsuid ? ['whatsapp_user_id'] : []), 'name', 'email', 'tags', 'consent', ...$keys], ',', '"', '');
            $query->chunk(1000, function ($contacts) use ($out, $keys, $withBsuid): void {
                foreach ($contacts as $c) {
                    // Leading = + - @ would be run as a formula by spreadsheet apps.
                    $safe = fn (?string $v) => $v !== null && preg_match('/^[=+\-@]/', $v) === 1 && ! preg_match('/^\+\d+$/', $v) ? "'".$v : (string) $v;
                    fputcsv($out, [
                        (string) app(PhoneVisibility::class)->show($c->wa_id), $c->username !== null ? "'@".$c->username : '',
                        ...($withBsuid ? [(string) $c->bsuid] : []), $safe($c->name ?? $c->profile_name), $safe($c->email), implode(';', $c->tags), $c->consent_state->value,
                        // Lists (multi-select) as "a;b", yes/no as true/false — never "Array".
                        ...array_map(fn (string $k) => $safe(match (true) {
                            ! isset($c->custom_fields[$k]) => null,
                            is_array($c->custom_fields[$k]) => implode(';', array_map('strval', $c->custom_fields[$k])),
                            is_bool($c->custom_fields[$k]) => $c->custom_fields[$k] ? 'true' : 'false',
                            default => (string) $c->custom_fields[$k],
                        }), $keys),
                    ], ',', '"', '');
                }
            });
            fclose($out);
        }, $membership), 'contacts-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────

    /** @return array{name: string, match: string, rules: list<array<string, mixed>>} */
    private function segmentInput(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'match' => ['required', Rule::in(['all', 'any'])],
            'rules' => ['required', 'array', 'min:1', 'max:20'],
        ]);

        return ['name' => trim($data['name']), 'match' => $data['match'], 'rules' => $this->segments->normalize($data['rules'])];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @return array{matched: int, eligible_marketing: int, eligible_utility: int, split: array{has_phone: int, username_only: int}}
     */
    private function counts(string $match, array $rules): array
    {
        $base = fn () => $this->segments->apply(Contact::query(), $match, $rules);
        $reachable = fn (Builder $q) => $q->where('consent_state', '!=', ConsentState::OptedOut->value)
            ->where(fn (Builder $w) => $w->whereNotNull('wa_id')->orWhereNotNull('bsuid'));

        return [
            'matched' => $base()->count(),
            'eligible_marketing' => $reachable($base())->where('consent_state', ConsentState::OptedIn->value)->where('marketing_opted_out', false)->count(),
            'eligible_utility' => $reachable($base())->count(),
            // WhatsApp usernames: reachable with a phone, and by username only (their WhatsApp user ID).
            'split' => ['has_phone' => $reachable($base())->whereNotNull('wa_id')->count(), 'username_only' => $reachable($base())->whereNull('wa_id')->count()],
        ];
    }

    /** @return array<string, mixed> */
    private function segment(Segment $segment, bool $withCounts = false): array
    {
        return [
            'id' => $segment->id,
            'name' => $segment->name,
            'match' => $segment->match,
            'rules' => $segment->rules,
            'updated_at' => $segment->updated_at?->toIso8601String(),
            'created_at' => $segment->created_at?->toIso8601String(),
            // The Segments list (prototype): who made it, when it was last used for a campaign, and what is scheduled.
            // "last edited by Muhammad 9 days ago": the person behind the latest change.
            'edited_by' => ($actor = DB::table('audit_log')->where('entity_type', $segment->getMorphClass())->where('entity_id', (string) $segment->id)
                ->whereIn('action', ['segment.created', 'segment.updated'])->where('actor_type', 'user')->orderByDesc('created_at')->value('actor_id'))
                ? DB::table('users')->where('id', $actor)->value('name') : null,
            'created_by' => $segment->created_by_membership_id === null ? null : DB::table('tenant_memberships')->join('users', 'users.id', '=', 'tenant_memberships.user_id')
                ->where('tenant_memberships.id', $segment->created_by_membership_id)->value('users.name'),
            'last_used_at' => ($used = DB::table('campaigns')->where('segment_id', $segment->id)->whereIn('status', ['sending', 'completed'])->max(DB::raw('coalesce(started_at, created_at)')))
                ? Carbon::parse((string) $used)->toIso8601String() : null,
            'scheduled_at' => ($next = DB::table('campaigns')->where('segment_id', $segment->id)->where('status', 'scheduled')->min('scheduled_at'))
                ? Carbon::parse((string) $next)->toIso8601String() : null,
        ] + ($withCounts ? ['counts' => $this->counts($segment->match, $segment->rules)] : []);
    }
}
