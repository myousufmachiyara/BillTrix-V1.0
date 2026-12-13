<?php

namespace App\Models\Concerns;

use App\Support\BranchScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Limits a model to the branch in BranchScope (a restricted user's branch, or the branch an owner
 * is viewing). A model says how it belongs to a branch with `protected static string $branchVia`:
 *   'branch_id'    its own branch_id column (default)
 *   'warehouse_id' through its warehouse
 *   'transfer'     a stock transfer: either warehouse in the branch
 *   'id'           the branch itself
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $query) {
            if ($branch = BranchScope::id()) {
                static::scopeToBranch($query, $branch);
            }
        });

        static::creating(fn ($model) => BranchScope::guardWrite($model, static::branchVia()));
    }

    public static function branchVia(): string
    {
        return property_exists(static::class, 'branchVia') ? static::$branchVia : 'branch_id';
    }

    public static function scopeToBranch(Builder $query, int $branch): void
    {
        $model = $query->getModel();
        $warehouses = fn ($q) => $q->select('id')->from('warehouses')->where('branch_id', $branch);

        match (static::branchVia()) {
            'warehouse_id' => $query->whereIn($model->qualifyColumn('warehouse_id'), $warehouses),
            'transfer' => $query->where(fn ($w) => $w->whereIn($model->qualifyColumn('from_warehouse_id'), $warehouses)
                ->orWhereIn($model->qualifyColumn('to_warehouse_id'), $warehouses)),
            'id' => $query->where($model->qualifyColumn('id'), $branch),
            default => $query->where($model->qualifyColumn('branch_id'), $branch),
        };
    }
}
