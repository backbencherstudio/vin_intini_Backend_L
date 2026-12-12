<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Exclude posts taken down by an administrator — individually, or because
 * the group they were shared in is suspended, or because their author's
 * account is suspended or closed — from every platform query.
 *
 * Admin moderation and account cleanup code opt out with
 * `Post::withModerated()` / `->withoutGlobalScope(VisiblePostScope::class)`.
 */
class VisiblePostScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('hidden_at'))
            ->whereNotExists(function (QueryBuilder $query) use ($model): void {
                $query->selectRaw('1')
                    ->from('post_groups')
                    ->join('groups', 'groups.id', '=', 'post_groups.group_id')
                    ->whereColumn('post_groups.post_id', $model->qualifyColumn('id'))
                    ->whereNotNull('groups.suspended_at');
            })
            // Posts by suspended or closed accounts disappear with the account.
            ->whereNotExists(function (QueryBuilder $query) use ($model): void {
                $query->selectRaw('1')
                    ->from('users as post_author')
                    ->whereColumn('post_author.id', $model->qualifyColumn('user_id'))
                    ->where(function (QueryBuilder $hidden): void {
                        $hidden->where('post_author.is_suspended', true)
                            ->orWhereNotNull('post_author.deleted_at');
                    });
            });
    }
}
