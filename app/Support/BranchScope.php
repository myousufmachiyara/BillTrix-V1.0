<?php

namespace App\Support;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;

/**
 * Which branch the current request is limited to, if any.
 *
 *  - A user with "Restrict to own branch" only ever sees and works in their branch (web and API).
 *  - Everyone else sees all branches, and can narrow a report or list to one branch
 *    with ?view_branch=<id> on an ordinary page (never on JSON lookups or saves).
 *
 * Models opt in with the BelongsToBranch trait; the filter is a global scope, so
 * every list, report, lookup and route binding gets it without screen-by-screen code.
 */
class BranchScope
{
    private static int $disabled = 0;

    /** The branch the current query must be limited to, or null for all branches. */
    public static function id(): ?int
    {
        if (self::$disabled > 0) {
            return null;
        }
        if ($restricted = self::restrictedId()) {
            return $restricted;
        }
        if (! auth()->hasUser() || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return null;
        }
        $request = request();
        $view = $request->query('view_branch');
        if ($request->isMethod('GET') && ! $request->expectsJson() && is_scalar($view) && ctype_digit((string) $view)) {
            return (int) $view;
        }

        return null;
    }

    /** The branch of a signed-in user who is restricted to it. */
    public static function restrictedId(): ?int
    {
        if (self::$disabled > 0 || ! auth()->hasUser()) {
            return null;
        }
        $user = auth()->user();

        return $user->restrict_to_branch && $user->branch_id ? (int) $user->branch_id : null;
    }

    /** Run a callback with no branch filter (whole-business checks such as a customer's credit limit). */
    public static function without(callable $callback): mixed
    {
        self::$disabled++;
        try {
            return $callback();
        } finally {
            self::$disabled--;
        }
    }

    /** A restricted user may only create records in their own branch. */
    public static function guardWrite(Model $model, string $via): void
    {
        $branch = self::restrictedId();
        if (! $branch) {
            return;
        }

        $owner = match ($via) {
            'branch_id' => $model->getAttribute('branch_id') ?? $model->setAttribute('branch_id', $branch)->getAttribute('branch_id'),
            'warehouse_id' => self::branchOfWarehouse($model->getAttribute('warehouse_id')),
            'transfer' => self::branchOfWarehouse($model->getAttribute('from_warehouse_id')),
            default => $branch,
        };

        abort_if((int) $owner !== $branch, 403, __('You can only work in your own branch.'));
    }

    private static function branchOfWarehouse($warehouseId): ?int
    {
        return self::without(fn () => Warehouse::whereKey($warehouseId)->value('branch_id'));
    }
}
