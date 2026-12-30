<?php

namespace App\Imports;

class SalesImport extends TradeImport
{
    public function key(): string { return 'sales'; }

    public function title(): string { return 'Sale invoices'; }

    public function permission(): string { return 'imports.sales'; }

    public function description(): string
    {
        return 'Old or offline sale invoices: stock, customer balances and accounts are posted as usual.';
    }

    protected function type(): string { return 'sale'; }

    protected function numberKey(): string { return 'invoice_no'; }

    protected function partyKey(): string { return 'customer'; }

    protected function paidKey(): string { return 'received'; }

    protected function accountKey(): string { return 'received_in'; }

    protected function createsMissing(): bool { return false; }

    public function columns(): array
    {
        return [
            ['Invoice no', true, 'Your old invoice number; rows with the same number are one invoice', '1045'],
            ['Date', true, '', '20-12-2026'],
            ['Customer', false, 'Code or exact name; blank = walk-in', 'C-1001'],
            ['Warehouse', false, 'Blank = default warehouse', ''],
            ['SKU', true, 'Item code or barcode', 'OIL-001'],
            ['Unit', false, 'Blank = base unit', ''],
            ['Quantity', true, '', 6],
            ['Rate', true, '', 585],
            ['Discount %', false, '', ''],
            ...$this->batchColumns(),
            ['Freight', false, 'Charged to the customer, first row', ''],
            ['Received', false, 'Amount received, first row; blank = on credit (udhaar)', 3510],
            ['Received in', false, 'cash, bank or an account code', 'cash'],
            ['Notes', false, '', ''],
        ];
    }

    public function notes(): array
    {
        return [
            'Items must already exist, and there must be enough stock unless negative stock is allowed.',
            'Imported sales are not reported to FBR.',
            'An invoice already in BillTrix for the same customer and number is refused, so a file can be uploaded again safely.',
        ];
    }
}
