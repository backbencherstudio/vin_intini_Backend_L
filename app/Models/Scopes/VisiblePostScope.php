<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Exclude posts taken down by an administrator from every platform query.
 *
 * Admin moderation and account cleanup code opt out with
 * `Post::withModerated()` / `->withoutGlobalScope(VisiblePostScope::class)`.
 */
class VisiblePostScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($model->qualifyColumn('hidden_at'));
    }
}
