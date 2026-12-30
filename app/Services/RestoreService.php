<?php

namespace App\Services;

use App\Models\User;
use App\Support\Audit;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Puts one business back to how it was in a backup zip made by Settings → Backup & Export.
 * Only that business's rows are replaced, never another business on the same server, all in one
 * transaction. A fresh copy of the current data is saved first so a wrong restore can be undone.
 * Users and the audit trail are kept as they are now (passwords are never in a backup).
 */
class RestoreService
{
    /** Business rows are removed in this order (rows that point at others go first). */
    private const DELETE_ORDER = [
        'shopify_logs', 'shopify_orders', 'shopify_links', 'shopify_stores',
        'coupon_uses', 'promotion_uses', 'product_promotion', 'promotions',
        'landed_cost_items', 'landed_cost_charges', 'landed_cost_invoices', 'landed_costs',
        'production_items', 'productions', 'recipe_items', 'recipes',
        'payment_allocations', 'journal_lines', 'cheque_events', 'cheques', 'coupons', 'journal_entries',
        'invoice_items', 'delivery_items', 'stock_movements', 'batch_stocks', 'deliveries', 'invoices', 'order_items', 'orders', 'cash_sessions',
        'stock_adjustment_items', 'stock_adjustments', 'stock_transfer_items', 'stock_transfers', 'stock_balances', 'batches',
        'party_prices', 'product_prices', 'product_units', 'attribute_value_product_variant', 'product_variants', 'products', 'attribute_values', 'attributes',
        'categories', 'units', 'parties', 'price_levels', 'tax_rates', 'accounts', 'document_sequences', 'warehouses', 'branches',
    ];

    /** Self-references cleared before deleting, so a row is never blocked by its own table. */
    private const SELF_REFERENCES = ['invoices' => 'return_of_id', 'orders' => 'quotation_id', 'accounts' => 'parent_id', 'categories' => 'parent_id'];

    /** Rows of these tables are kept as they are now. */
    private const KEPT = ['businesses', 'users', 'audit_logs'];

    public function __construct(private BackupService $backups) {}

    /** Read and check an uploaded backup; returns a summary to confirm. */
    public function inspect(string $zipPath): array
    {
        $data = $this->read($zipPath, ['businesses', 'products', 'parties', 'invoices', 'journal_entries', 'users']);
        $business = $data['businesses'][0] ?? null;
        $manifest = $data['_manifest'];

        if (! $business || count($data['businesses']) !== 1) {
            throw ValidationException::withMessages(['backup' => __('This is not a BillTrix backup of one business.')]);
        }
        if ((int) $business['id'] !== Tenant::idOrFail()) {
            throw ValidationException::withMessages(['backup' => __('This backup is of another business (:name). Only a backup of this business can be restored here.', ['name' => $business['name'] ?? '#'.$business['id']])]);
        }
        if ($manifest && ($manifest['schema'] ?? null) !== BackupService::schemaVersion()) {
            throw ValidationException::withMessages(['backup' => __('This backup was made with a different version of BillTrix (:v). Update both to the same version first.', ['v' => $manifest['schema'] ?? '?'])]);
        }

        $sales = collect($data['invoices'])->whereIn('type', ['sale', 'purchase']);

        return [
            'business' => $business['name'],
            'created_at' => $manifest['created_at'] ?? $data['_created'] ?? null,
            'checked_version' => (bool) $manifest,
            'counts' => [
                'Products' => count($data['products']),
                'Customers & suppliers' => count($data['parties']),
                'Invoices' => count($data['invoices']),
                'Vouchers & entries' => count($data['journal_entries']),
                'Users' => count($data['users']),
            ],
            'latest' => $sales->max('date') ? substr((string) $sales->max('date'), 0, 10) : null,
        ];
    }

    /** Save the current data as a restore point; returns its stored path. */
    public function restorePoint(): string
    {
        $file = $this->backups->exportBusiness();
        $path = 'restore-points/'.Tenant::idOrFail().'/before-restore-'.now()->format('Ymd-His').'.zip';
        Storage::disk('local')->put($path, file_get_contents($file));
        @unlink($file);

        return $path;
    }

    /** @return array<string, int> rows restored per table */
    public function restore(string $zipPath): array
    {
        $this->inspect($zipPath);
        $tables = $this->tables();
        $data = $this->read($zipPath, array_merge($tables, ['users']));
        $businessId = Tenant::idOrFail();
        @set_time_limit(600);

        return DB::transaction(function () use ($data, $tables, $businessId) {
            $this->deferForeignKeys(true);
            try {
                $usersBranch = User::withoutGlobalScopes()->where('business_id', $businessId)->pluck('branch_id', 'id');
                // Shopify keys are not in backup files: keep the live ones.
                $shopifyKeys = Schema::hasTable('shopify_stores') ? DB::table('shopify_stores')->where('business_id', $businessId)
                    ->get(['id', 'encrypted_token', 'encrypted_client_id', 'encrypted_client_secret', 'token_expires_at'])->keyBy('id') : collect();

                // 1. Remove this business's current rows.
                $ids = $this->currentIds($businessId);
                foreach (self::SELF_REFERENCES as $table => $column) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->where('business_id', $businessId)->update([$column => null]);
                    }
                }
                foreach (self::DELETE_ORDER as $table) {
                    $this->deleteRows($table, $businessId, $ids);
                }

                // 2. The business record itself (keep the live FBR token and the active flag).
                $this->restoreBusiness($data['businesses'][0], $businessId);

                // 3. People in the backup who no longer exist come back, switched off, so their entries still have an author.
                $addedUsers = $this->restoreMissingUsers($data['users'], $businessId);

                // 4. Everything else, parents first.
                $counts = ['users added (inactive)' => $addedUsers];
                foreach ($tables as $table) {
                    if (in_array($table, self::KEPT, true)) {
                        continue;
                    }
                    $counts[$table] = $this->insertRows($table, $data[$table] ?? []);
                }

                foreach ($shopifyKeys as $id => $keys) {
                    DB::table('shopify_stores')->where('id', $id)->update(collect((array) $keys)->except('id')->all());
                }

                // Deleting branches cleared users' branch: put it back.
                foreach ($usersBranch as $userId => $branchId) {
                    if ($branchId && DB::table('branches')->where('id', $branchId)->exists()) {
                        DB::table('users')->where('id', $userId)->update(['branch_id' => $branchId]);
                    }
                }
            } finally {
                $this->deferForeignKeys(false);
            }

            \App\Models\Account::flushSystemCache();
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

            return $counts;
        });
    }

    // ── internals ──────────────────────────────────────────────────────────

    private function tables(): array
    {
        return $this->backups->tables();
    }

    /** Child tables have no business_id: they are found through their parent. */
    private function currentIds(int $businessId): array
    {
        $ids = [];
        foreach (['journal_entries', 'invoices', 'orders', 'deliveries', 'stock_adjustments', 'stock_transfers', 'batches', 'products', 'product_variants', 'parties', 'attributes',
            'landed_costs', 'promotions', 'coupons', 'recipes', 'productions', 'shopify_stores'] as $t) {
            $ids[$t] = Schema::hasTable($t) ? DB::table($t)->where('business_id', $businessId)->pluck('id')->all() : [];
        }

        return $ids;
    }

    private function deleteRows(string $table, int $businessId, array $ids): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        if (Schema::hasColumn($table, 'business_id')) {
            DB::table($table)->where('business_id', $businessId)->delete();

            return;
        }
        if (isset(BackupService::CHILDREN[$table])) {
            [$fk, $parent] = BackupService::CHILDREN[$table];
            foreach (array_chunk($ids[$parent] ?? [], 500) as $chunk) {
                DB::table($table)->whereIn($fk, $chunk)->delete();
            }
        }
    }

    private function restoreBusiness(array $row, int $businessId): void
    {
        $current = DB::table('businesses')->where('id', $businessId)->first();
        $settings = is_array($row['settings'] ?? null) ? $row['settings'] : (json_decode((string) ($row['settings'] ?? ''), true) ?: []);
        $live = json_decode((string) ($current->settings ?? ''), true) ?: [];
        if (! empty($live['fbr_token'])) {
            $settings['fbr_token'] = $live['fbr_token'];
        }
        $values = $this->onlyColumns('businesses', collect($row)->except(['id', 'is_active', 'created_at'])->all());
        $values['settings'] = json_encode($settings, JSON_UNESCAPED_UNICODE);
        DB::table('businesses')->where('id', $businessId)->update($values);
    }

    private function restoreMissingUsers(array $rows, int $businessId): int
    {
        $added = 0;
        foreach ($rows as $row) {
            if (DB::table('users')->where('id', $row['id'])->exists()) {
                continue;
            }
            $values = $this->onlyColumns('users', $row);
            $values['business_id'] = $businessId;
            $values['is_active'] = false;
            $values['password'] = bcrypt(Str::random(40));
            if (DB::table('users')->where('email', $values['email'] ?? '')->exists()) {
                $values['email'] = 'restored-'.$row['id'].'.'.($values['email'] ?? 'user@billtrix.local');
            }
            if (! empty($values['username']) && DB::table('users')->where('username', $values['username'])->exists()) {
                $values['username'] = null;
            }
            DB::table('users')->insert($values);
            $added++;
        }

        return $added;
    }

    private function insertRows(string $table, array $rows): int
    {
        if (! $rows || ! Schema::hasTable($table)) {
            return 0;
        }
        $rows = array_map(fn ($r) => $this->onlyColumns($table, $r), $rows);
        foreach (array_chunk($rows, 300) as $chunk) {
            DB::table($table)->insert($chunk);
        }

        return count($rows);
    }

    /** Drop fields the current database doesn't have; JSON-encode arrays. */
    private function onlyColumns(string $table, array $row): array
    {
        static $columns = [];
        $columns[$table] ??= array_flip(Schema::getColumnListing($table));

        return collect($row)->intersectByKeys($columns[$table])
            ->map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v)->all();
    }

    /** Rows are re-inserted in dependency order; foreign keys are checked when the transaction commits. */
    private function deferForeignKeys(bool $on): void
    {
        match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => DB::statement('SET FOREIGN_KEY_CHECKS='.($on ? 0 : 1)),
            'sqlite' => DB::statement('PRAGMA defer_foreign_keys = '.($on ? 'ON' : 'OFF')),
            'pgsql' => $on ? DB::statement('SET CONSTRAINTS ALL DEFERRED') : null,
            default => null,
        };
    }

    /** @return array<string, array> table => rows, plus _manifest and _created */
    private function read(string $zipPath, array $tables): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true || $zip->locateName('data/businesses.json') === false) {
            throw ValidationException::withMessages(['backup' => __('This is not a BillTrix backup file. Use the .zip from "Download data".')]);
        }
        $out = ['_manifest' => null, '_created' => null];
        if (($m = $zip->getFromName('manifest.json')) !== false) {
            $out['_manifest'] = json_decode($m, true);
        }
        if (($readme = $zip->getFromName('README.txt')) !== false && preg_match('/Created (\S+ \S+)/', $readme, $mm)) {
            $out['_created'] = $mm[1];
        }
        foreach (array_unique($tables) as $table) {
            $json = $zip->getFromName("data/{$table}.json");
            $out[$table] = $json === false ? [] : (json_decode($json, true) ?? throw ValidationException::withMessages(['backup' => __('The backup file is damaged (:t).', ['t' => $table])]));
        }
        $zip->close();

        return $out;
    }
}
