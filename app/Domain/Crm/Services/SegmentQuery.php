<?php

declare(strict_types=1);

namespace App\Domain\Crm\Services;

use App\Domain\Crm\Models\ContactField;
use App\Domain\Crm\Models\CrmStage;
use App\Domain\Messaging\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\ValidationException;

/**
 * Compiles a segment rule tree into SQL at query time ("query-on-read"). Every value is bound,
 * and field / operator names come from the whitelist below — never from the request.
 */
final class SegmentQuery
{
    public const TAG_PATTERN = '/^[\p{L}\p{N} _\-.&+]{1,40}$/u';

    private const TEXT = ['contains', 'is_empty', 'is_not_empty'];

    private const DATE = ['within_days', 'older_than_days', 'is_empty'];

    private const FIELDS = [
        'tags' => ['has', 'not_has'],
        'consent_state' => ['is', 'is_not'],
        'source' => ['is', 'is_not'],
        'name' => self::TEXT,
        'email' => self::TEXT,
        'last_inbound_at' => self::DATE,         // "Customer last wrote"; is_empty = never
        'created_at' => self::DATE,
        // The prototype's conditions (one engine for the Contacts filter, Segments and campaign audiences).
        'deal_stage' => ['is', 'is_not'],         // stage ids; optional `days`: in that stage for more than N days
        'bought' => ['is'],                       // yes | no: has a Won deal
        'last_won' => ['within_days', 'older_than_days'],
        'lost_reason' => ['is'],                  // reasons; "Other" = any reason typed under Other
        'window' => ['is'],                       // open | closed
        'phone_number' => ['is', 'is_not'],       // WhatsApp number ids the contact has a chat on
        'owner' => ['is', 'is_not'],              // membership ids, "none" = no contact owner
        'last_marketing_at' => self::DATE,
        // Usernames and BSUID: "Phone number: known / hidden", "Has a WhatsApp username", and the
        // country (taken from the BSUID prefix when there is no phone, so AE, SA … still work).
        'phone_known' => ['is'],                  // known | hidden
        'has_username' => ['is'],                 // yes | no
        'country' => ['is', 'is_not'],            // country codes (or names typed on the record)
    ];

    /** Conditions where several values can be ticked: the contact matches any of them. */
    private const LISTS = ['tags', 'consent_state', 'source', 'deal_stage', 'lost_reason', 'phone_number', 'owner', 'country'];

    private const CHOICES = ['bought' => ['yes', 'no'], 'window' => ['open', 'closed'], 'phone_known' => ['known', 'hidden'], 'has_username' => ['yes', 'no']];

    /** Custom fields: text / number / yes-no / select values, dates (YYYY-MM-DD) and multi-select lists. */
    private const ATTRIBUTE_OPS = ['equals', 'not_equals', 'contains', 'gt', 'lt', 'before', 'after', 'includes', 'is_empty', 'is_not_empty'];

    private const NO_VALUE = ['is_empty', 'is_not_empty'];

    /**
     * Whitelists and normalises rules coming from the client.
     *
     * @param  array<int, mixed>  $rules
     * @return list<array{field: string, op: string, value?: string|int|float|list<string>, days?: int}>
     */
    public function normalize(array $rules): array
    {
        $out = [];
        foreach (array_values($rules) as $i => $rule) {
            $field = is_array($rule) ? (string) ($rule['field'] ?? '') : '';
            $op = is_array($rule) ? (string) ($rule['op'] ?? '') : '';
            $ops = self::FIELDS[$field] ?? (preg_match('/^attr:[a-z0-9_]{1,40}$/', $field) === 1 ? self::ATTRIBUTE_OPS : null);

            if ($ops === null || ! in_array($op, $ops, true)) {
                throw ValidationException::withMessages(["rules.{$i}" => 'This condition is not supported.']);
            }
            if (in_array($op, self::NO_VALUE, true)) {
                $out[] = ['field' => $field, 'op' => $op];

                continue;
            }

            $value = $rule['value'] ?? null;
            if (in_array($field, self::LISTS, true) && is_array($value)) {
                $list = array_values(array_unique(array_filter(array_map(fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 190) : '', $value), fn ($v) => $v !== '')));
                if ($list === [] || count($list) > 50) {
                    throw ValidationException::withMessages(["rules.{$i}.value" => 'Tick at least one.']);
                }
                if ($field === 'consent_state' && array_diff($list, ['unknown', 'opted_in', 'opted_out']) !== []) {
                    throw ValidationException::withMessages(["rules.{$i}.value" => 'Choose a consent status.']);
                }
                $out[] = ['field' => $field, 'op' => $op, 'value' => $list] + $this->days($field, $rule);

                continue;
            }
            if (! is_scalar($value) || trim((string) $value) === '') {
                throw ValidationException::withMessages(["rules.{$i}.value" => 'Enter a value for this condition.']);
            }
            $value = trim((string) $value);

            if (in_array($op, ['before', 'after'], true)) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                    throw ValidationException::withMessages(["rules.{$i}.value" => 'Enter a date (YYYY-MM-DD).']);
                }
            } elseif (in_array($op, ['within_days', 'older_than_days', 'gt', 'lt'], true)) {
                if (! is_numeric($value)) {
                    throw ValidationException::withMessages(["rules.{$i}.value" => 'Enter a number.']);
                }
                $value = in_array($op, ['gt', 'lt'], true) ? (float) $value : max(0, (int) $value);
            } elseif ($field === 'consent_state' && ! in_array($value, ['unknown', 'opted_in', 'opted_out'], true)) {
                throw ValidationException::withMessages(["rules.{$i}.value" => 'Choose a consent status.']);
            } elseif (isset(self::CHOICES[$field]) && ! in_array($value, self::CHOICES[$field], true)) {
                throw ValidationException::withMessages(["rules.{$i}.value" => 'Choose one of the options.']);
            } else {
                $value = mb_substr($value, 0, 190);
            }

            $out[] = ['field' => $field, 'op' => $op, 'value' => in_array($field, self::LISTS, true) ? [(string) $value] : $value] + $this->days($field, $rule);
        }

        return $out;
    }

    /**
     * "In that stage for more than N days" (deal stage only).
     *
     * @return array{days?: int}
     */
    private function days(string $field, mixed $rule): array
    {
        $days = is_array($rule) ? ($rule['days'] ?? null) : null;
        if ($field !== 'deal_stage' || $days === null || $days === '' || $days === 0) {
            return [];
        }
        if (! is_numeric($days) || (int) $days < 1 || (int) $days > 3650) {
            throw ValidationException::withMessages(['rules' => 'Enter a number of days.']);
        }

        return ['days' => (int) $days];
    }

    /**
     * An ad-hoc filter from a request (contacts list, campaign audience): {match, rules} as an array
     * or a JSON string. Custom fields must exist in this workspace. Null = no filter.
     *
     * @return ?array{match: 'all'|'any', rules: list<array{field: string, op: string, value?: string|int|float}>}
     */
    public function filter(mixed $raw, string $attribute = 'filter'): ?array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
            if (! is_array($raw)) {
                throw ValidationException::withMessages([$attribute => 'The filter is not valid.']);
            }
        }
        if (! is_array($raw) || ($raw['rules'] ?? []) === []) {
            return null;
        }
        if (! is_array($raw['rules']) || count($raw['rules']) > 20) {
            throw ValidationException::withMessages([$attribute => 'Use at most 20 conditions.']);
        }
        $rules = $this->normalize($raw['rules']);
        $keys = array_values(array_unique(array_map(fn (array $r) => substr($r['field'], 5), array_filter($rules, fn (array $r) => str_starts_with($r['field'], 'attr:')))));
        if ($keys !== []) {
            $known = ContactField::query()->whereIn('key', $keys)->pluck('key')->all(); // this workspace's fields only
            foreach (array_diff($keys, $known) as $missing) {
                throw ValidationException::withMessages([$attribute => "The custom field \"{$missing}\" does not exist."]);
            }
        }

        return ['match' => ($raw['match'] ?? 'all') === 'any' ? 'any' : 'all', 'rules' => $rules];
    }

    /**
     * @param  Builder<Contact>  $query
     * @param  array<int, array<string, mixed>>  $rules
     * @return Builder<Contact>
     */
    public function apply(Builder $query, string $match, array $rules): Builder
    {
        if ($rules === []) {
            return $query; // no conditions = every contact
        }
        $boolean = $match === 'any' ? 'or' : 'and';

        return $query->where(function (Builder $group) use ($rules, $boolean): void {
            foreach ($rules as $rule) {
                $group->where(function (Builder $q) use ($rule): void {
                    $this->condition($q, (string) $rule['field'], (string) $rule['op'], $rule['value'] ?? null, (int) ($rule['days'] ?? 0));
                }, null, null, $boolean);
            }
        });
    }

    /** @param Builder<Contact> $q */
    private function condition(Builder $q, string $field, string $op, mixed $value, int $days = 0): void
    {
        if (str_starts_with($field, 'attr:')) {
            $this->attribute($q, substr($field, 5), $op, $value);

            return;
        }
        // Saved segments from before lists hold one value; both shapes work.
        $list = array_values(array_map('strval', is_array($value) ? $value : [$value]));
        $negate = in_array($op, ['is_not', 'not_has'], true);
        $deals = fn (QueryBuilder $e) => $e->from('enquiries as e')->whereColumn('e.contact_id', 'contacts.id');
        $inGroup = fn (string $group) => fn (QueryBuilder $s) => $s->from('crm_stages')->where('group', $group)->select('id');
        $wonAt = 'coalesce(e.stage_changed_at, e.updated_at)';
        $exists = function (Builder $q, \Closure $sub, bool $not = false): void {
            $not ? $q->whereNotExists($sub) : $q->whereExists($sub);
        };

        switch ($field) {
            case 'tags':
                $q->whereRaw(($negate ? 'NOT ' : '').'(tags && ?::text[])', [$this->pgArray($list)]);

                return;
            case 'consent_state':
            case 'source':
                $negate ? $q->whereNotIn($field, $list) : $q->whereIn($field, $list);

                return;
            case 'owner':
                $ids = array_values(array_filter($list, fn ($v) => $v !== 'none'));
                $match = fn (Builder $w) => $w->where(fn (Builder $o) => $o->when($ids !== [], fn ($x) => $x->orWhereIn('owner_membership_id', $ids))
                    ->when(in_array('none', $list, true), fn ($x) => $x->orWhereNull('owner_membership_id')));
                $negate ? $q->whereNot($match) : $match($q);

                return;
            case 'deal_stage':
                $exists($q, fn (QueryBuilder $e) => $deals($e)->whereIn('e.stage_id', $list)
                    ->when($days > 0, fn ($w) => $w->where('e.stage_changed_at', '<', now()->subDays($days))), $negate);

                return;
            case 'bought':
                $exists($q, fn (QueryBuilder $e) => $deals($e)->whereIn('e.stage_id', $inGroup(CrmStage::WON)), $value === 'no');

                return;
            case 'last_won':
                $sql = "(SELECT max({$wonAt}) FROM enquiries e WHERE e.contact_id = contacts.id AND e.stage_id IN (SELECT id FROM crm_stages WHERE \"group\" = 'won'))";
                $q->whereRaw("{$sql} ".($op === 'within_days' ? '>=' : '<').' ?', [now()->subDays((int) $value)]);

                return;
            case 'lost_reason':
                $exists($q, fn (QueryBuilder $e) => $deals($e)->whereIn('e.stage_id', $inGroup(CrmStage::LOST))
                    ->where(fn (QueryBuilder $w) => $w
                        ->whereIn('e.lost_reason', array_values(array_filter($list, fn ($r) => $r !== 'No reason recorded' && $r !== 'Other')))
                        ->when(in_array('Other', $list, true), fn ($x) => $x->orWhere('e.lost_reason', 'like', 'Other: %'))
                        ->when(in_array('No reason recorded', $list, true), fn ($x) => $x->orWhereNull('e.lost_reason')->orWhere('e.lost_reason', 'No reason recorded'))));

                return;
            case 'window':
                $exists($q, fn (QueryBuilder $c) => $c->from('conversations as cv')->whereColumn('cv.contact_id', 'contacts.id')->where('cv.window_expires_at', '>', now()), $value === 'closed');

                return;
            case 'phone_known':
                $value === 'hidden' ? $q->whereNull('wa_id') : $q->whereNotNull('wa_id');

                return;
            case 'has_username':
                $value === 'no' ? $q->where(fn (Builder $w) => $w->whereNull('username')->orWhere('username', '')) : $q->whereNotNull('username')->where('username', '<>', '');

                return;
            case 'country':
                $codes = array_map(fn (string $c) => mb_strtoupper(trim($c)), $list);
                $negate
                    ? $q->where(fn (Builder $w) => $w->whereNull('country')->orWhereRaw('upper(trim(country)) <> ALL (?::text[])', [$this->pgArray($codes)]))
                    : $q->whereRaw('upper(trim(country)) = ANY (?::text[])', [$this->pgArray($codes)]);

                return;
            case 'phone_number':
                $exists($q, fn (QueryBuilder $c) => $c->from('conversations as cv')->whereColumn('cv.contact_id', 'contacts.id')->whereIn('cv.phone_number_id', $list), $negate);

                return;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string) $value).'%';
        $isDate = in_array($field, ['last_inbound_at', 'created_at', 'last_marketing_at'], true);

        match ($op) {
            'has' => $q->whereRaw('tags @> ARRAY[?]::text[]', [(string) $value]),
            'not_has' => $q->whereRaw('NOT (tags @> ARRAY[?]::text[])', [(string) $value]),
            'is' => $q->where($field, (string) $value),
            'is_not' => $q->where($field, '!=', (string) $value),
            'contains' => $q->where($field, 'ilike', $like),
            'is_empty' => $isDate ? $q->whereNull($field) : $q->whereRaw("coalesce({$field}, '') = ''"),
            'is_not_empty' => $q->whereRaw("coalesce({$field}, '') <> ''"),
            'within_days' => $q->where($field, '>=', now()->subDays((int) $value)),
            'older_than_days' => $q->where($field, '<', now()->subDays((int) $value)),
            default => $q->whereRaw('false'),
        };
    }

    /** @param list<string> $values */
    private function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /** @param Builder<Contact> $q */
    private function attribute(Builder $q, string $key, string $op, mixed $value): void
    {
        $text = 'custom_fields->>?';
        $numeric = "(custom_fields->>?) ~ '^-?[0-9]+(\\.[0-9]+)?$' AND (custom_fields->>?)::numeric";
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string) $value).'%';

        match ($op) {
            'equals' => $q->whereRaw("lower({$text}) = lower(?)", [$key, (string) $value]),
            'not_equals' => $q->whereRaw("({$text} IS NULL OR lower({$text}) <> lower(?))", [$key, $key, (string) $value]),
            'contains' => $q->whereRaw("{$text} ILIKE ?", [$key, $like]),
            'gt' => $q->whereRaw("{$numeric} > ?", [$key, $key, (float) $value]),
            // Dates are stored as YYYY-MM-DD (optionally with a time): compared on the date part.
            'before' => $q->whereRaw("({$text}) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND left({$text}, 10) < ?", [$key, $key, (string) $value]),
            'after' => $q->whereRaw("({$text}) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND left({$text}, 10) > ?", [$key, $key, (string) $value]),
            // A multi-select list holds the option (or a single value equals it).
            'includes' => $q->whereRaw("((jsonb_typeof(custom_fields->?) = 'array' AND jsonb_exists(custom_fields->?, ?)) OR lower({$text}) = lower(?))", [$key, $key, (string) $value, $key, (string) $value]),
            'lt' => $q->whereRaw("{$numeric} < ?", [$key, $key, (float) $value]),
            'is_empty' => $q->whereRaw("coalesce({$text}, '') = ''", [$key]),
            'is_not_empty' => $q->whereRaw("coalesce({$text}, '') <> ''", [$key]),
            default => $q->whereRaw('false'),
        };
    }
}
