<?php

namespace App\Imports;

class PurchasesImport extends TradeImport
{
    public function key(): string { return 'purchases'; }

    public function title(): string { return 'Purchase bills'; }

    public function permission(): string { return 'imports.purchases'; }

    public function description(): string
    {
        return 'Bulk purchase bills — also for one-time designs or items: new items and suppliers are created as they come.';
    }

    protected function type(): string { return 'purchase'; }

    protected function numberKey(): string { return 'bill_no'; }

    protected function partyKey(): string { return 'supplier'; }

    protected function paidKey(): string { return 'paid'; }

    protected function accountKey(): string { return 'paid_from'; }

    protected function createsMissing(): bool { return true; }

    public function columns(): array
    {
        return [
            ['Bill no', true, "Supplier's bill number; rows with the same number are one bill", 'INV-7781'],
            ['Date', true, 'e.g. 15-12-2026', '15-12-2026'],
            ['Supplier', true, 'Code or exact name; a new name creates the supplier', 'Al-Karim Textiles'],
            ['Warehouse', false, 'Blank = default warehouse', ''],
            ['SKU', false, 'Existing item code or barcode; or a new code for a new item', 'DSN-2201'],
            ['Product name', false, 'Needed for a new item', 'Lawn 3pc Design 2201'],
            ['Category', false, 'For a new item', 'Garments'],
            ['Subcategory', false, '', 'Lawn'],
            ['Unit', false, 'Blank = the item\'s base unit; or a pack unit like ctn', 'pcs'],
            ['Quantity', true, '', 40],
            ['Rate', true, 'Per unit, before discount', 2450],
            ['Discount %', false, '', ''],
            ['Sale price', false, 'For a new item', 3950],
            ...$this->batchColumns(),
            ['Freight', false, 'Bill total, first row of the bill', 1500],
            ['Paid', false, 'Amount paid with the bill, first row; blank = on credit', 0],
            ['Paid from', false, 'cash, bank or an account code', 'cash'],
            ['Notes', false, '', ''],
        ];
    }

    public function examples(): array
    {
        $cols = count($this->columns());
        $pad = fn (array $r) => array_pad($r, $cols, '');
        $b = count($this->batchColumns());

        return [
            $pad(array_merge(['INV-7781', '15-12-2026', 'Al-Karim Textiles', '', 'DSN-2201', 'Lawn 3pc Design 2201', 'Garments', 'Lawn', 'pcs', 40, 2450, '', 3950], array_fill(0, $b, ''), [1500, 50000, 'cash', ''])),
            $pad(['INV-7781', '15-12-2026', 'Al-Karim Textiles', '', 'DSN-2202', 'Lawn 3pc Design 2202', 'Garments', 'Lawn', 'pcs', 25, 2600, '', 4200]),
        ];
    }

    public function notes(): array
    {
        return [
            'Stock, the supplier\'s balance and the accounts are posted exactly as if the bill was typed in.',
            'Freight is added to the cost of the items. A bill already in BillTrix for the same supplier and bill no is refused, so a file can be fixed and uploaded again safely.',
        ];
    }
}
