<?php

namespace App\Models\Concerns;

use App\Support\Ctx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant boundary (specification section 1): every query on a business table is filtered by the
 * caller's organization and new rows are stamped with it. A record id from another organization is
 * therefore invisible — lookups 404 and cross-organization references fail at write time.
 *
 * Without an organization in context (console, seeders) the scope is inactive; use
 * Ctx::forOrganization() in jobs and commands.
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', static function (Builder $builder): void {
            if ($orgId = Ctx::orgId()) {
                $builder->where($builder->getModel()->getTable().'.organization_id', $orgId);
            }
        });

        static::creating(static function (Model $model): void {
            if (empty($model->getAttribute('organization_id')) && ($orgId = Ctx::orgId())) {
                $model->setAttribute('organization_id', $orgId);
            }
        });
    }
}
