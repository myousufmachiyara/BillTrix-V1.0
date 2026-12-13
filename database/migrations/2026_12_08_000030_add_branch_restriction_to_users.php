<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // When on, the user sees and works in their own branch only (lists, reports, stock, API).
            $table->boolean('restrict_to_branch')->default(false)->after('branch_id');
        });

        // On by default for counter and store staff who already have a branch.
        $roleIds = DB::table('roles')->whereIn('name', ['Cashier', 'Storekeeper'])->pluck('id');
        if ($roleIds->isNotEmpty()) {
            $userIds = DB::table('model_has_roles')->whereIn('role_id', $roleIds)->where('model_type', 'user')->pluck('model_id');
            DB::table('users')->whereIn('id', $userIds)->whereNotNull('branch_id')->update(['restrict_to_branch' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('restrict_to_branch'));
    }
};
