<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Product;
use App\Models\Production;
use App\Models\ProductVariant;
use App\Models\Recipe;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Production: raw materials are issued at their average cost, the finished item comes in at
 * (materials + labour/overhead) ÷ quantity made. Labour/overhead is absorbed into stock:
 * Dr Stock, Cr "Production Labour & Overheads Absorbed" (or the account chosen).
 */
class ProductionService
{
    public function __construct(private SequenceService $sequences, private StockService $stock, private LedgerService $ledger) {}

    /**
     * @param  array  $data  date, warehouse_id, output_warehouse_id?, recipe_id?, product_id, variant_id?, quantity, batch_no?, expiry_date?,
     *                       labour_cost?, labour_account_id?, notes?, items: [product_id, variant_id?, quantity, batch_no?]
     */
    public function save(array $data): Production
    {
        return DB::transaction(function () use ($data) {
            $product = Product::findOrFail($data['product_id']);
            $variant = $this->variantOf($product, $data['variant_id'] ?? null, 'product_id');
            if (! $product->track_stock) {
                throw ValidationException::withMessages(['product_id' => __('":n" does not track stock, so it can\'t be produced.', ['n' => $product->name])]);
            }
            $qty = round((float) $data['quantity'], 4);
            if ($qty <= 0) {
                throw ValidationException::withMessages(['quantity' => __('Quantity made must be more than 0.')]);
            }
            $items = collect($data['items'] ?? [])->filter(fn ($i) => (float) ($i['quantity'] ?? 0) > 0)->values();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => __('Add the raw materials used.')]);
            }
            $warehouse = Warehouse::findOrFail($data['warehouse_id']);
            $output = Warehouse::findOrFail($data['output_warehouse_id'] ?? $warehouse->id);
            $labour = round(max((float) ($data['labour_cost'] ?? 0), 0), 2);
            $labourAccount = $labour > 0 ? $this->labourAccount($data['labour_account_id'] ?? null) : null;

            $run = Production::create([
                'warehouse_id' => $warehouse->id, 'output_warehouse_id' => $output->id, 'recipe_id' => $data['recipe_id'] ?? null,
                'number' => $this->sequences->next('production'), 'date' => $data['date'],
                'product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $qty,
                'batch_no' => $product->track_batches ? (($data['batch_no'] ?? null) ?: null) : null,
                'expiry_date' => $product->track_batches ? (($data['expiry_date'] ?? null) ?: null) : null,
                'labour_cost' => $labour, 'labour_account_id' => $labourAccount?->id, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            if ($product->track_batches && ! $run->batch_no) {
                throw ValidationException::withMessages(['batch_no' => __('":n" tracks batches: give the batch number made.', ['n' => $product->name])]);
            }

            $material = 0.0;
            $seen = [];
            $date = $run->date->toDateString();
            foreach ($items as $i => $item) {
                $raw = Product::findOrFail($item['product_id']);
                $rawVariant = $this->variantOf($raw, $item['variant_id'] ?? null, "items.$i.product_id");
                $key = $raw->id.'-'.(int) $rawVariant?->id.'-'.($item['batch_no'] ?? '');
                if ($raw->id === $product->id && (int) $rawVariant?->id === (int) $variant?->id) {
                    throw ValidationException::withMessages(["items.$i.product_id" => __('An item can\'t be used to make itself.')]);
                }
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(["items.$i.product_id" => __('":n" is listed twice.', ['n' => $raw->name])]);
                }
                $seen[$key] = true;
                $used = round((float) $item['quantity'], 4);
                $unitCost = $raw->track_stock
                    ? $this->stock->issue($raw, $warehouse->id, $used, $date, 'production_out', $run, null, null, ($item['batch_no'] ?? null) ?: null, $rawVariant)
                    : (float) ($rawVariant?->purchasePrice() ?? $raw->purchase_price);
                $material += $used * $unitCost;
                $run->items()->create(['product_id' => $raw->id, 'variant_id' => $rawVariant?->id, 'quantity' => $used, 'unit_cost' => $unitCost, 'batch_no' => ($item['batch_no'] ?? null) ?: null]);
            }
            $material = round($material, 2);
            $total = round($material + $labour, 2);
            $unit = round($total / $qty, 4);
            $run->update(['material_cost' => $material, 'total_cost' => $total, 'unit_cost' => $unit]);

            $this->stock->receive($product, $output->id, $qty, $unit, $date, 'production_in', $run, null,
                ['batch_no' => $run->batch_no, 'expiry_date' => $run->expiry_date?->toDateString()], $variant);

            // Materials only move within stock; labour/overhead is what adds value.
            if ($labour > 0) {
                $this->ledger->post([
                    'type' => 'stock', 'date' => $date, 'source' => $run, 'branch_id' => $output->branch_id, 'reference' => $run->number,
                    'narration' => __('Production :n: :q × :p', ['n' => $run->number, 'q' => qty($qty), 'p' => $product->name]),
                ], [
                    ['account' => 'inventory', 'debit' => $labour],
                    ['account' => $labourAccount, 'credit' => $labour],
                ]);
            }
            return $run;
        });
    }

    /** Undo a run, as long as the finished goods are still in stock. */
    public function delete(Production $run): void
    {
        DB::transaction(function () use ($run) {
            $onHand = $this->stock->onHand($run->product_id, $run->output_warehouse_id, $run->variant_id);
            if ($onHand + 0.0001 < (float) $run->quantity) {
                throw ValidationException::withMessages(['production' => __('Only :h of the :q made are still in stock, so this run can\'t be deleted. Adjust stock instead.', ['h' => qty($onHand), 'q' => qty($run->quantity)])]);
            }
            $this->stock->reverse($run);
            $this->ledger->deleteForSource($run);
            $run->delete();
        });
    }

    /** How many batches of a recipe the stock in a warehouse allows. */
    public function canMake(Recipe $recipe, int $warehouseId): float
    {
        $batches = INF;
        foreach ($recipe->items as $item) {
            if (! $item->product?->track_stock || (float) $item->quantity <= 0) {
                continue;
            }
            $batches = min($batches, floor($this->stock->onHand($item->product_id, $warehouseId, $item->variant_id) / (float) $item->quantity + 0.000001));
        }

        return $batches === INF ? 0 : max($batches, 0);
    }

    /** Recipe lines for a quantity of finished goods. */
    public function plan(Recipe $recipe, float $quantity): Collection
    {
        $factor = $quantity / max((float) $recipe->output_quantity, 0.0001);

        return $recipe->items->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id, 'quantity' => round((float) $i->quantity * $factor, 4)]);
    }

    private function variantOf(Product $product, $variantId, string $field): ?ProductVariant
    {
        if (! $product->has_variants) {
            return null;
        }
        $variant = $variantId ? ProductVariant::where('product_id', $product->id)->find($variantId) : null;

        return $variant ?? throw ValidationException::withMessages([$field => __('Choose a variation (size, colour…) for ":name".', ['name' => $product->name])]);
    }

    private function labourAccount($id): Account
    {
        if ($id) {
            $account = Account::where('is_group', false)->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['receivable', 'payable', 'inventory']))->find($id);
            if (! $account) {
                throw ValidationException::withMessages(['labour_account_id' => __('Choose another account for labour / overheads.')]);
            }

            return $account;
        }
        try {
            return Account::system('production_absorbed');
        } catch (\RuntimeException) {
            $parent = Account::where('code', '51')->where('is_group', true)->first();
            Account::flushSystemCache();

            return Account::create(['parent_id' => $parent?->id, 'code' => Account::where('code', '5104')->exists() ? '51049' : '5104', 'name' => 'Production Labour & Overheads Absorbed',
                'type' => 'expense', 'system_key' => 'production_absorbed']);
        }
    }
}
