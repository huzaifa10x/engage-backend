<?php

declare(strict_types=1);

namespace App\Domain\Crm\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Crm\Models\ContactStageEvent;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Crm\Models\LostReason;
use App\Domain\Messaging\Models\Contact;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Timeline\Enquiry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settings › Pipeline stages (handoff IV.1 and IV.3): the workspace's stages and lost reasons, edited
 * as one draft and saved at once.
 *
 *  - Open stages are a list in order; Won and Lost are fixed at the end, exactly one of each,
 *    renamable but never moved, duplicated or deleted. Names are required and unique.
 *  - A stage removed while deals sit in it needs a stage for them to move to; the save is refused
 *    until every one is mapped. A deal never points at a stage that doesn't exist.
 *  - Lost reasons: at least one, or Other switched on; names unique and never "Other". Renaming
 *    updates the deals that use it. A removed reason in use moves its deals to another reason or
 *    lets them keep it ("no longer offered"). A reason typed under Other can be made a proper one,
 *    and its deals move to it.
 */
final class PipelineSettings
{
    public const MAX_STAGES = 30;

    public const MAX_REASONS = 30;

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly SettingsLog $log,
    ) {}

    /** @return array<string, mixed> */
    public function show(): array
    {
        $stages = CrmStage::query()->active()->get();
        $deals = Enquiry::query()->whereNotNull('stage_id')->groupBy('stage_id')->selectRaw('stage_id, count(*) AS n')->pluck('n', 'stage_id');
        $row = fn (CrmStage $s) => ['id' => $s->id, 'name' => $s->name, 'color' => $s->color, 'deals' => (int) ($deals[$s->id] ?? 0)];
        $lostIds = $stages->where('group', CrmStage::LOST)->pluck('id');
        $lostCounts = Enquiry::query()->whereIn('stage_id', $lostIds)->whereNotNull('lost_reason')
            ->groupBy('lost_reason')->selectRaw('lost_reason, count(*) AS n')->pluck('n', 'lost_reason');
        $reasons = LostReason::query()->orderBy('position')->orderBy('created_at')->get();
        $listed = $reasons->map(fn (LostReason $r) => mb_strtolower($r->name))->all();
        $typed = [];
        $retired = [];
        foreach ($lostCounts as $text => $n) {
            $text = (string) $text;
            if (in_array(mb_strtolower($text), $listed, true)) {
                continue;
            }
            if (str_starts_with($text, LostReason::OTHER_PREFIX)) {
                $typed[] = ['reason' => mb_substr($text, mb_strlen(LostReason::OTHER_PREFIX)), 'deals' => (int) $n];
            } else {
                $retired[] = ['reason' => $text, 'deals' => (int) $n];   // includes "No reason recorded"
            }
        }
        usort($typed, fn ($a, $b) => strcasecmp($a['reason'], $b['reason']));

        return [
            'stages' => $stages->where('group', CrmStage::OPEN)->sortBy([['position', 'asc'], ['created_at', 'asc']])->values()->map($row)->all(),
            'won' => ($w = $stages->firstWhere('group', CrmStage::WON)) ? $row($w) : null,
            'lost' => ($l = $stages->firstWhere('group', CrmStage::LOST)) ? $row($l) : null,
            'lost_reasons' => $reasons->map(fn (LostReason $r) => ['id' => $r->id, 'name' => $r->name, 'deals' => (int) ($lostCounts[$r->name] ?? 0)])->all(),
            'other' => LostReasons::otherAllowed($this->context->tenantOrNull()),
            'typed_reasons' => $typed,
            'retired_reasons' => $retired,
            'last_changed' => ['stages' => SettingsLog::last('stages'), 'lost_reasons' => SettingsLog::last('lost_reasons')],
        ];
    }

    /**
     * @param  array{stages: list<array{id?: ?string, name: string, color?: ?string}>, won: array{name: string, color?: ?string}, lost: array{name: string, color?: ?string},
     *               moves?: array<string, string>, lost_reasons?: list<array{id?: ?string, name: string}>, other?: bool,
     *               reason_moves?: array<string, ?string>, promote?: list<string>}  $draft
     */
    public function save(array $draft): void
    {
        DB::transaction(function () use ($draft) {
            $stageSummary = $this->saveStages($draft);
            $reasonSummary = array_key_exists('lost_reasons', $draft) ? $this->saveReasons($draft) : null;
            if ($stageSummary !== null) {
                $this->log->record('stages', $stageSummary);
            }
            if ($reasonSummary !== null) {
                $this->log->record('lost_reasons', $reasonSummary);
            }
        });
    }

    /** @param array<string, mixed> $draft */
    private function saveStages(array $draft): ?string
    {
        $active = CrmStage::query()->active()->lockForUpdate()->get()->keyBy('id');
        $won = $active->firstWhere('group', CrmStage::WON);
        $lost = $active->firstWhere('group', CrmStage::LOST);

        /** @var array<int, array{id?: ?string, name: string, color?: ?string}> $sent */
        $sent = (array) $draft['stages'];
        $open = self::inOrder($sent);
        if ($open === []) {
            throw ValidationException::withMessages(['stages' => 'Keep at least one open stage.']);
        }
        if (count($open) + 2 > self::MAX_STAGES) {
            throw ValidationException::withMessages(['stages' => 'A pipeline can have up to '.self::MAX_STAGES.' stages.']);
        }
        $names = [];
        foreach ([...$open, $draft['won'], $draft['lost']] as $i => $s) {
            $name = trim((string) $s['name']);
            if ($name === '') {
                throw ValidationException::withMessages(['stages' => 'Every stage needs a name.']);
            }
            if (isset($names[mb_strtolower($name)])) {
                throw ValidationException::withMessages(['stages' => "Two stages are called “{$name}”. Give each stage its own name."]);
            }
            $names[mb_strtolower($name)] = true;
        }
        foreach ($open as $s) {
            $id = $s['id'] ?? null;
            if ($id !== null && (! $active->has($id) || $active[$id]->group !== CrmStage::OPEN)) {
                throw ValidationException::withMessages(['stages' => 'A stage in this list no longer exists. Reload and try again.']);
            }
        }

        $keptIds = array_values(array_filter(array_map(fn ($s) => $s['id'] ?? null, $open)));
        $removed = $active->filter(fn (CrmStage $s) => $s->group === CrmStage::OPEN && ! in_array($s->id, $keptIds, true));
        $moves = (array) ($draft['moves'] ?? []);
        $counts = Enquiry::query()->whereIn('stage_id', $removed->keys())->groupBy('stage_id')->selectRaw('stage_id, count(*) AS n')->pluck('n', 'stage_id');
        $contactsOn = Contact::query()->withTrashed()->whereIn('stage_id', $removed->keys())->distinct()->pluck('stage_id')->all();
        foreach ($removed as $id => $stage) {
            if ((($counts[$id] ?? 0) > 0 || in_array($id, $contactsOn, true)) && ! isset($moves[$id])) {
                throw ValidationException::withMessages(['moves' => "Choose where the deals in “{$stage->name}” go before saving."]);
            }
        }

        $changes = [];
        $created = [];
        // Names are unique, and a save may swap them: every stage gets a temporary name first.
        $names0 = $active->map(fn (CrmStage $s) => $s->name)->all();
        foreach ($active as $stage) {
            $stage->forceFill(['name' => '~'.$stage->id])->save();
        }
        // Write the open stages in order, then Won and Lost last.
        foreach ($open as $i => $s) {
            $name = trim((string) $s['name']);
            $color = $s['color'] ?? null;
            $id = $s['id'] ?? null;
            if ($id === null) {
                $stage = CrmStage::query()->create(['name' => $name, 'color' => $color ?? 'grey', 'group' => CrmStage::OPEN, 'position' => 1000 + $i]);
                $created[mb_strtolower($name)] = $stage->id;
                $changes[] = "added {$name}";
                $this->audit->record('crm_stage.created', $stage, after: $stage->summary());

                continue;
            }
            $stage = $active[$id];
            $was = $names0[$stage->id];
            $before = ['name' => $was] + $stage->summary();
            $stage->fill(['name' => $name, 'position' => 1000 + $i] + ($color !== null ? ['color' => $color] : []))->save();
            if ($was !== $name) {
                $changes[] = "renamed {$was} to {$name}";
            }
            if ($before !== $stage->summary()) {
                $this->audit->record('crm_stage.updated', $stage, before: $before, after: $stage->summary());
            }
        }
        foreach ([[$won, $draft['won']], [$lost, $draft['lost']]] as [$stage, $input]) {
            if ($stage === null) {
                continue;
            }
            $name = trim((string) $input['name']);
            $was = $names0[$stage->id];
            $stage->forceFill(['name' => $name] + (isset($input['color']) ? ['color' => $input['color']] : []))->save();
            if ($was !== $name) {
                $changes[] = "renamed {$was} to {$name}";
                $this->audit->record('crm_stage.updated', $stage, before: ['name' => $was], after: $stage->summary());
            }
        }

        // Deals in removed stages move to the stage chosen for them (an id, or the name of a stage in this draft).
        $resolveTarget = function (string $target) use ($created): ?CrmStage {
            $stage = CrmStage::query()->active()->find($target);
            if ($stage === null && isset($created[mb_strtolower(trim($target))])) {
                $stage = CrmStage::query()->find($created[mb_strtolower(trim($target))]);
            }
            $stage ??= CrmStage::query()->active()->whereRaw('lower(name) = lower(?)', [trim($target)])->first();

            return $stage;
        };
        foreach ($removed as $id => $stage) {
            if (isset($moves[$id])) {
                $target = $resolveTarget((string) $moves[$id]);
                if ($target === null || $target->id === $id || $removed->has($target->id)) {
                    throw ValidationException::withMessages(['moves' => "Choose a stage you're keeping for the deals in “{$names0[$id]}”."]);
                }
                $this->moveDeals($stage, $target, $names0[$id]);
            }
            $stage->forceFill(['name' => $names0[$id]]);   // its own name again, now that it leaves the list
            $used = ContactStageEvent::query()->where(fn ($q) => $q->where('from_stage_id', $id)->orWhere('to_stage_id', $id))->exists();
            $used ? $stage->forceFill(['archived_at' => now()])->save() : $stage->delete();
            $this->audit->record($used ? 'crm_stage.archived' : 'crm_stage.deleted', $used ? $stage : null, before: $stage->summary());
            $changes[] = "removed {$names0[$id]}";
        }

        $this->renumber();

        $before = array_values(array_intersect($active->where('group', CrmStage::OPEN)->sortBy('position')->keys()->all(), $keptIds));
        if ($changes === [] && $before !== $keptIds) {
            $changes[] = 'changed the order';
        }

        return $changes === [] ? null : ucfirst(implode(', ', $changes));
    }

    /**
     * The list in the order it was sent. Validated input lists items that have an id before those that
     * don't, so the keys (0, 1, 2 …) are what carry the order.
     *
     * @template T
     *
     * @param  array<int|string, T>  $items
     * @return list<T>
     */
    private static function inOrder(array $items): array
    {
        ksort($items);

        return array_values($items);
    }

    /** Positions 1…n for open stages in their order, then Won, then Lost. */
    public function renumber(): void
    {
        $ordered = CrmStage::query()->active()
            ->orderByRaw("CASE \"group\" WHEN 'open' THEN 0 WHEN 'won' THEN 1 ELSE 2 END")->orderBy('position')->orderBy('created_at')->pluck('id');
        foreach ($ordered as $i => $id) {
            CrmStage::query()->whereKey($id)->update(['position' => $i + 1]);
        }
    }

    /** Every deal (and contact) on a removed stage moves to the chosen one, written to each deal's history. */
    private function moveDeals(CrmStage $from, CrmStage $to, string $fromName): void
    {
        $now = now();
        $membership = $this->context->membership()?->id;
        Enquiry::query()->where('stage_id', $from->id)->lockForUpdate()->get()->each(function (Enquiry $deal) use ($from, $to, $fromName, $now, $membership) {
            $version = $deal->stage_version + 1;
            $deal->forceFill([
                'stage_id' => $to->id, 'stage_version' => $version, 'stage_changed_at' => $now, 'stage_entered_estimated' => false,
                'lost_reason' => $to->group === CrmStage::LOST ? ($deal->lost_reason ?? LostReason::NONE) : null,
            ])->save();
            ContactStageEvent::query()->create([
                'contact_id' => $deal->contact_id, 'enquiry_id' => $deal->id, 'from_stage_id' => $from->id, 'to_stage_id' => $to->id,
                'changed_by_membership_id' => $membership, 'source' => 'user', 'version' => $version,
                'reason' => "Stage “{$fromName}” was removed", 'changed_at' => $now,
            ]);
        });
        Contact::query()->withTrashed()->where('stage_id', $from->id)->update(['stage_id' => $to->id, 'stage_changed_at' => $now]);
    }

    /** @param array<string, mixed> $draft */
    private function saveReasons(array $draft): ?string
    {
        $tenant = $this->context->tenant();
        /** @var list<array{id?: ?string, name: string}> $list */
        $list = self::inOrder((array) $draft['lost_reasons']);
        $other = (bool) ($draft['other'] ?? LostReasons::otherAllowed($tenant));
        if ($list === [] && ! $other) {
            throw ValidationException::withMessages(['lost_reasons' => 'Keep at least one lost reason, or switch on Other.']);
        }
        if (count($list) > self::MAX_REASONS) {
            throw ValidationException::withMessages(['lost_reasons' => 'Up to '.self::MAX_REASONS.' lost reasons.']);
        }
        $seen = [];
        foreach ($list as $r) {
            $name = trim((string) $r['name']);
            if ($name === '') {
                throw ValidationException::withMessages(['lost_reasons' => 'Every lost reason needs a name.']);
            }
            if (strcasecmp($name, 'Other') === 0 || str_starts_with(mb_strtolower($name), 'other:') || strcasecmp($name, LostReason::NONE) === 0) {
                throw ValidationException::withMessages(['lost_reasons' => "“{$name}” can't be a reason name."]);
            }
            if (isset($seen[mb_strtolower($name)])) {
                throw ValidationException::withMessages(['lost_reasons' => "“{$name}” is listed twice."]);
            }
            $seen[mb_strtolower($name)] = true;
        }

        /** @var Collection<string, LostReason> $current */
        $current = LostReason::query()->lockForUpdate()->get()->keyBy('id');
        $lostStages = CrmStage::query()->where('group', CrmStage::LOST)->pluck('id');
        $deals = fn () => Enquiry::query()->whereIn('stage_id', $lostStages);
        $changes = [];
        $keep = [];
        $names0 = $current->map(fn (LostReason $r) => $r->name)->all();
        $renames = [];
        foreach ($current as $reason) {
            $reason->forceFill(['name' => '~'.$reason->id])->save();
        }
        foreach ($list as $i => $r) {
            $name = mb_substr(trim((string) $r['name']), 0, 80);
            $id = $r['id'] ?? null;
            if ($id !== null && $current->has($id)) {
                $reason = $current[$id];
                $was = $names0[$id];
                $reason->forceFill(['name' => $name, 'position' => $i + 1])->save();
                if ($was !== $name) {
                    $renames[$was] = $name;
                    $changes[] = "renamed {$was} to {$name}";
                }
                $keep[] = $id;

                continue;
            }
            $keep[] = LostReason::query()->create(['name' => $name, 'position' => $i + 1])->id;
            $changes[] = "added {$name}";
        }

        // Deals follow renamed reasons (in two steps, so swapped names don't mix).
        $step = 0;
        foreach ($renames as $from => $to) {
            $deals()->where('lost_reason', $from)->update(['lost_reason' => "\u{1}rename:".$step++]);
        }
        $step = 0;
        foreach ($renames as $to) {
            $deals()->where('lost_reason', "\u{1}rename:".$step++)->update(['lost_reason' => $to]);
        }
        $moves = (array) ($draft['reason_moves'] ?? []);
        foreach ($current as $id => $reason) {
            if (in_array($id, $keep, true)) {
                continue;
            }
            $target = $moves[$id] ?? null;
            $reason->name = $names0[$id];
            if ($target !== null) {
                $to = collect($list)->first(fn ($r) => mb_strtolower(trim((string) $r['name'])) === mb_strtolower(trim((string) $target))
                    || ($r['id'] ?? null) === $target);
                if ($to === null) {
                    throw ValidationException::withMessages(['reason_moves' => "Choose a reason you're keeping for the deals lost because “{$reason->name}”."]);
                }
                $deals()->where('lost_reason', $reason->name)->update(['lost_reason' => trim((string) $to['name'])]);
            }
            $reason->delete();
            $changes[] = "removed {$reason->name}";
        }

        // "Make it a reason": deals with that reason typed under Other move to the new reason.
        foreach ((array) ($draft['promote'] ?? []) as $typed) {
            $typed = trim((string) $typed);
            if ($typed === '' || ! isset($seen[mb_strtolower($typed)])) {
                continue;
            }
            $name = (string) collect($list)->first(fn ($r) => mb_strtolower(trim((string) $r['name'])) === mb_strtolower($typed))['name'];
            $deals()->whereRaw('lower(lost_reason) = lower(?)', [LostReason::OTHER_PREFIX.$typed])->update(['lost_reason' => trim($name)]);
        }

        if ($other !== LostReasons::otherAllowed($tenant)) {
            $tenant->forceFill(['lost_reason_other' => $other])->save();
            $changes[] = $other ? 'switched Other on' : 'switched Other off';
        }
        $before = $current->sortBy('position')->pluck('id')->values()->all();
        if ($changes === [] && array_values(array_intersect($before, $keep)) !== $keep) {
            $changes[] = 'changed the order';
        }
        if ($changes !== []) {
            $this->audit->record('lost_reasons.updated', after: ['changes' => $changes]);
        }

        return $changes === [] ? null : ucfirst(implode(', ', $changes));
    }
}
