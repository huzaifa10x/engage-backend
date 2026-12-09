<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Context;

/**
 * Identity terms of a contact search (brief IV.2): the @username matches with or without the @.
 * The BSUID is never searchable for workspace teammates; only a platform admin in a support
 * session (impersonation) can find a contact by it, and only by the whole value.
 */
final class ContactSearch
{
    /**
     * Adds "or username / BSUID matches" to an OR group of contact search conditions.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $where
     * @return Builder<TModel>
     */
    public static function orIdentity(Builder $where, string $term, string $table = ''): Builder
    {
        $prefix = $table !== '' ? $table.'.' : '';
        $username = ltrim(trim($term), '@');
        if ($username !== '') {
            $where->orWhere($prefix.'username', 'ilike', '%'.addcslashes($username, '%_\\').'%');
        }
        if (self::canSearchBsuid() && preg_match('/^[A-Za-z]{2}\.[A-Za-z0-9]{1,128}$/', trim($term)) === 1) {
            $where->orWhere($prefix.'bsuid', trim($term));
        }

        return $where;
    }

    /** Platform admins only: a support session opened from Super Admin. */
    public static function canSearchBsuid(): bool
    {
        return Context::hasHidden('impersonator_id');
    }
}
