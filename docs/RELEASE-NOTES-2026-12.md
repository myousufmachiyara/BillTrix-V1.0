# BillTrix — December 2026 update

## New
- **Plans (Basic / Standard).** `BILLTRIX_DEFAULT_PLAN` sets the plan for the install; `php artisan billtrix:plan` lists or changes one business.
  Standard-only: multiple branches, multiple warehouses, variations, batches, price levels, sales/purchase orders, PDC,
  offers & vouchers, Shopify, production, P&L comparison. Locked features show a "Standard" badge.
- **Day close, lock date and back-dated entries.** Accounts → Day close. Nothing dated on or before the closed day can be
  added, changed or deleted (screens, API, offline sync, imports). Staff back-date window in Business & Features → Books & dates
  (`books.backdate` permission lets managers go further). Only the owner (`books.reopen`) can reopen, with a reason (audit trail).
- **Import Center** (Settings → Import Center): chart of accounts, units, categories, warehouses, products, variations,
  units & packing, recipes, customers & suppliers, customer prices, opening balances, opening stock, purchase bills
  (creates new items and suppliers — one-time designs), sale invoices. Check → preview → import; nothing is saved unless the
  whole file is clean. Templates have Instructions and Valid values sheets. Go-live checklist on top.
- **Extra purchase expenses** (Purchases → Extra Expenses / "Add expenses" on a purchase bill): customs, transport, loading …
  spread by value or quantity; stock in hand gets the higher cost, the share of sold units goes to cost of sales.
- **Offers & vouchers** (Sales → Offers & Vouchers): % off items/category, buy X get Y free, % off bills over an amount;
  discount voucher codes; gift vouchers sold for cash and spent at the POS (in parts).
- **Offline sale invoices**: the New Sale screen keeps items and customers on the device and queues bills with no internet.
- **Shopify** (Settings → Shopify, several stores): connect with an access token or client ID/secret; import or push products;
  stock and prices to Shopify; Shopify orders billed automatically (paid → settled, COD → on the Shopify customer's account).
- **Production** (Production menu): recipes (BOM) and production runs costed at materials + labour/overhead.

## Deploy
1. Copy the files over the repo; delete `app/Services/ImportService.php` and `resources/views/settings/import.blade.php`.
2. `php artisan migrate --force`
3. `php artisan billtrix:upgrade` (new permissions; adds the Gift Vouchers Outstanding and Production Labour & Overheads Absorbed accounts)
4. Add to `.env`: `BILLTRIX_DEFAULT_PLAN=basic` on a Basic install (default is standard) and optionally `SHOPIFY_API_VERSION=2026-07`.
5. `php artisan optimize:clear`
6. The existing `schedule:run` cron now also runs `billtrix:shopify-sync` every 15 minutes (only for connected stores).
7. Demo install: `php artisan billtrix:demo-reset --force` loads the new sample data (offers, vouchers, recipe, production, extra expenses).
