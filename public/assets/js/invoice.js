/*
 * BillTrix invoice editor — sales, purchases and returns.
 * Mirrors the server calculation in App\Services\InvoiceService so the screen
 * shows exactly what will be posted. The server always recalculates.
 */
(function ($) {
    'use strict';
    const t = (k) => (window.BT_I18N && window.BT_I18N[k]) || k;

    const BT = window.BT;

    BT.invoiceEditor = function (cfg) {
        const $form = $(cfg.form);
        const $tbody = $form.find('#lines tbody');
        const $party = $form.find('[name=party_id]');
        const $warehouse = $form.find('[name=warehouse_id]');
        const isSale = cfg.type === 'sale' || cfg.type === 'sale_return';
        const isReturn = cfg.type.endsWith('_return');
        const fromOriginal = !!cfg.returnOf;
        let partyMeta = cfg.party || {};

        // ── rows ─────────────────────────────────────────────────────────
        function rowHtml(l) {
            const units = (l.units || []).map((u) =>
                `<option value="${u.unit_id}" data-factor="${u.factor}" data-sale="${u.sale_price ?? ''}" data-purchase="${u.purchase_price ?? ''}" ${+u.unit_id === +l.unit_id ? 'selected' : ''}>${BT.esc(u.name)}${u.factor !== 1 ? ' (' + BT.qty(u.factor) + ')' : ''}</option>`
            ).join('');
            const stock = l.stock === null || l.stock === undefined ? '' :
                `<span class="badge stock-badge ${l.stock > 0 ? 'bg-light text-dark' : 'bg-danger'}" title="${t('In stock (base units)')}">${BT.qty(l.stock)} ${t('in stock')}</span>`;
            const max = l.max_quantity ? `<div class="small text-muted">${l.order_item_id ? t('pending') : t('of')} ${BT.qty(l.max_quantity)}</div>` : '';
            const hidden = ['id', 'order_item_id', 'delivery_item_id'].filter((k) => l[k]).map((k) => `<input type="hidden" data-f="${k}" value="${l[k]}">`).join('');
            const lockQty = fromOriginal || l.lock;
            // Sales: pick a batch, or leave it on "earliest expiry" (FEFO).
            const saleBatch = cfg.batches && l.track_batches && cfg.type === 'sale' && !l.lock
                ? `<div class="mt-1"><select data-f="batch_no" class="form-select form-select-sm" style="max-width:260px" title="${t('Batch')}">
                      <option value="">${t('Auto — earliest expiry first')}</option>
                      ${(l.batches || []).map((b) => `<option value="${BT.esc(b.batch_no)}" ${b.batch_no === l.batch_no ? 'selected' : ''}>${BT.esc(b.batch_no)}${b.expiry_date ? ' · ' + t('exp') + ' ' + BT.esc(b.expiry_date) : ''} · ${BT.qty(b.quantity)}</option>`).join('')}
                      ${l.batch_no && !(l.batches || []).some((b) => b.batch_no === l.batch_no) ? `<option value="${BT.esc(l.batch_no)}" selected>${BT.esc(l.batch_no)}</option>` : ''}
                   </select></div>`
                : '';
            const batchFields = saleBatch || (cfg.batches && l.track_batches && cfg.type !== 'sale'
                ? `<div class="d-flex gap-1 mt-1"><input data-f="batch_no" class="form-control form-control-sm" style="max-width:120px" placeholder="${t('Batch no.')}" value="${BT.esc(l.batch_no || '')}" ${cfg.type === 'purchase' ? 'required' : ''}>`
                  + (cfg.type === 'purchase' ? `<input type="date" data-f="expiry_date" class="form-control form-control-sm" style="max-width:150px" title="${t('Expiry')}" value="${l.expiry_date || ''}">` : '') + '</div>'
                : '');
            const note = l.note ? `<span class="badge bg-info-subtle text-dark stock-badge">${BT.esc(l.note)}</span>` : '';

            return `<tr data-avg="${l.avg_cost || 0}" data-base-sale="${l.base_sale ?? ''}" data-base-purchase="${l.base_purchase ?? ''}">
                <td class="col-product">
                    <input type="hidden" data-f="product_id" value="${l.product_id}">${l.variant_id ? `<input type="hidden" data-f="variant_id" value="${l.variant_id}">` : ''}
                    <input type="hidden" data-f="source_item_id" value="${l.source_item_id ?? ''}">${hidden}
                    <div class="fw-semibold">${BT.esc(l.name)}</div>${note}${stock}${batchFields}<div class="row-msg small text-warning"></div>
                </td>
                <td ${cfg.multiUnit || (l.units || []).length > 1 ? '' : 'class="d-none"'}><select class="form-select form-select-sm" data-f="unit_id" ${lockQty || l.order_item_id ? 'disabled' : ''}>${units}</select></td>
                <td><input type="number" step="any" min="0" class="form-control form-control-sm text-end" data-f="quantity" value="${l.quantity ?? 1}" ${l.max_quantity ? `max="${l.max_quantity}"` : ''} ${l.lock ? 'readonly' : ''}>${max}</td>
                <td><input type="number" step="any" min="0" class="form-control form-control-sm text-end" data-f="price" value="${BT.round(l.price ?? 0, 4)}" ${fromOriginal || cfg.lockPrice ? 'readonly tabindex="-1"' : ''}></td>
                <td><input type="number" step="any" min="0" max="100" class="form-control form-control-sm text-end" data-f="discount_percent" value="${l.discount_percent || 0}" ${fromOriginal || cfg.lockPrice ? 'readonly tabindex="-1"' : ''}></td>
                <td ${cfg.tax ? '' : 'class="d-none"'}><input type="number" step="any" min="0" max="100" class="form-control form-control-sm text-end" data-f="tax_rate" value="${l.tax_rate || 0}" ${fromOriginal ? 'readonly' : ''}></td>
                <td class="num col-amount" data-amount>0.00</td>
                <td class="text-center">${fromOriginal || l.lock ? '' : '<button type="button" class="btn btn-link text-danger p-0" data-remove title="' + t('Remove') + '"><i class="fas fa-times"></i></button>'}</td>
            </tr>`;
        }

        function priceFor(p, unit) {
            const factor = +unit.factor || 1;
            if (isSale) return unit.sale_price !== null && unit.sale_price !== undefined ? +unit.sale_price : +p.sale_price * factor;
            return unit.purchase_price !== null && unit.purchase_price !== undefined ? +unit.purchase_price : +p.purchase_price * factor;
        }

        function addProduct(p, qty) {
            // Same product and unit already on the bill → just add quantity (scanner friendly).
            const unitId = p.unit_id || p.base_unit_id;
            const productId = p.product_id || p.id;
            const variantId = p.variant_id || '';
            const $existing = $tbody.find('tr').filter(function () {
                return +$(this).find('[data-f=product_id]').val() === +productId && String($(this).find('[data-f=variant_id]').val() || '') === String(variantId)
                    && +$(this).find('[data-f=unit_id]').val() === +unitId;
            }).first();
            if ($existing.length) {
                const $q = $existing.find('[data-f=quantity]');
                $q.val(BT.round(BT.num($q.val()) + (qty || 1), 4)).trigger('input');
                flash($existing);
                return;
            }
            const unit = (p.units || []).find((u) => +u.unit_id === +unitId) || { factor: 1 };
            const $row = $(rowHtml({
                product_id: productId, variant_id: p.variant_id || null, name: p.name, units: p.units, unit_id: unitId, quantity: qty || 1,
                price: priceFor(p, unit), discount_percent: 0, tax_rate: cfg.tax ? p.tax_rate : 0,
                avg_cost: p.avg_cost, stock: cfg.type === 'sale' || cfg.type === 'purchase_return' ? p.stock : null,
                base_sale: p.sale_price, base_purchase: p.purchase_price, track_batches: p.track_batches, batches: p.batches || [],
            }));
            $tbody.append($row);
            recalc();
            $row.find('[data-f=quantity]').trigger('focus').trigger('select');
        }

        function flash($row) {
            $row.addClass('table-success');
            setTimeout(() => $row.removeClass('table-success'), 400);
        }

        // ── totals (same rules as the server) ──────────────────────────────
        function recalc() {
            let subtotal = 0, itemDisc = 0, tax = 0, linesTotal = 0, count = 0;
            $tbody.find('tr').each(function () {
                const $r = $(this);
                const q = BT.num($r.find('[data-f=quantity]').val());
                const price = BT.num($r.find('[data-f=price]').val());
                const dp = Math.min(Math.max(BT.num($r.find('[data-f=discount_percent]').val()), 0), 100);
                const rate = cfg.tax ? BT.num($r.find('[data-f=tax_rate]').val()) : 0;
                const gross = q * price;
                const disc = BT.round(gross * dp / 100);
                const taxable = gross - disc;
                const t = cfg.inclusive ? BT.round(taxable * rate / (100 + rate)) : BT.round(taxable * rate / 100);
                const amount = BT.round(cfg.inclusive ? taxable : taxable + t);
                $r.find('[data-amount]').text(BT.money(amount));

                // Below-cost hint for sales.
                const factor = +$r.find('[data-f=unit_id] option:selected').data('factor') || 1;
                const avg = +$r.data('avg') || 0;
                const netUnit = q > 0 ? (amount - t) / (q * factor) : 0;
                const warn = cfg.type === 'sale' && avg > 0 && q > 0 && netUnit + 0.0001 < avg;
                $r.toggleClass('row-warn', warn).find('.row-msg').text(warn ? `${t('Below cost')} (${BT.money(avg * factor)})` : '');

                if (q > 0) count++;
                subtotal += gross; itemDisc += disc; tax += t; linesTotal += amount;
            });

            const discount = Math.max(BT.num($form.find('[name=discount]').val()), 0);
            const other = Math.max(BT.num($form.find('[name=other_charges]').val()), 0);
            const roundOff = BT.num($form.find('[name=round_off]').val());
            const base = BT.round(linesTotal - discount + other + roundOff);
            // Withholding tax: added on sales, deducted on purchases. Default rate follows the party's filer status.
            const $wr = $form.find('[name=wht_rate]');
            if (cfg.wht && $wr.length && !$wr.data('touched')) {
                const p = partyMeta || {};
                $wr.val(p.walk_in || p.wht_exempt ? 0 : (p.is_filer === false ? cfg.wht.nonfiler : cfg.wht.filer));
            }
            const whtRate = cfg.wht ? Math.min(Math.max(BT.num($wr.val()), 0), 100) : 0;
            const wht = BT.round(base * whtRate / 100);
            const fee = cfg.fee || 0;
            const total = BT.round(base + (isSale ? wht : -wht) + fee);
            $form.find('[data-t=wht]').text((wht > 0 ? (isSale ? '+' : '−') : '') + BT.money(wht));
            $form.find('[data-t=fee]').text(BT.money(fee));

            $form.find('[data-t=subtotal]').text(BT.money(subtotal));
            $form.find('[data-t=item_discount]').text(BT.money(itemDisc));
            $form.find('[data-t=tax]').text(BT.money(tax));
            $form.find('[data-t=total]').text(BT.money(total));
            $form.find('[data-t=count]').text(count);

            const $paid = $form.find('[name=paid_amount]');
            if ($form.find('[name=payment_mode]:checked').val() === 'cash') $paid.val(total.toFixed(2));
            const paid = BT.num($paid.val());
            const due = BT.round(total - paid);
            $form.find('[data-t=due]').text(BT.money(Math.max(due, 0)));
            $form.find('[data-t=change]').text(BT.money(Math.max(-due, 0)));
            $form.find('.change-row').toggleClass('d-none', due >= 0);

            // Credit limit hint.
            const limit = +partyMeta.credit_limit || 0;
            $form.find('#credit-warning').toggleClass('d-none', !(cfg.type === 'sale' && cfg.creditLimits && limit > 0 && due > 0 && due > limit))
                .text(`${t('This bill alone exceeds the credit limit of')} ${BT.money(limit)}.`);
            return total;
        }

        // ── events ────────────────────────────────────────────────────────
        $tbody.on('input change', 'input, select', recalc);
        $tbody.on('change', '[data-f=unit_id]', function () {
            const $r = $(this).closest('tr');
            const $o = $(this).find('option:selected');
            const factor = +$o.data('factor') || 1;
            const fixed = isSale ? $o.data('sale') : $o.data('purchase');
            const base = isSale ? $r.data('base-sale') : $r.data('base-purchase');
            if (fixed !== '' && fixed !== undefined) $r.find('[data-f=price]').val(BT.round(+fixed, 4));
            else if (base !== '' && base !== undefined) $r.find('[data-f=price]').val(BT.round(+base * factor, 4));
            recalc();
        });
        $tbody.on('click', '[data-remove]', function () { $(this).closest('tr').remove(); recalc(); });
        $form.on('input change', '[name=discount],[name=other_charges],[name=round_off],[name=paid_amount],[name=wht_rate]', recalc);
        $form.on('input', '[name=wht_rate]', function () { $(this).data('touched', true); });
        if ($form.find('[name=wht_rate]').val() !== '') $form.find('[name=wht_rate]').data('touched', true);
        $form.on('change', '[name=payment_mode]', function () {
            const cash = this.value === 'cash';
            $form.find('[name=paid_amount]').prop('readonly', cash);
            if (!cash) $form.find('[name=paid_amount]').val('0');
            recalc();
        });

        // Product search
        const $search = $form.find('#product-search');
        if ($search.length) {
            BT.productSelect($search, () => ({ warehouse_id: $warehouse.val(), party_id: $party.val() }));
            $search.on('select2:select', (e) => { addProduct(e.params.data, 1); $search.val(null).trigger('change'); });
        }

        // Barcode scanner: scanners type fast and end with Enter.
        const $scan = $form.find('#barcode');
        $scan.on('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            let code = $.trim(this.value);
            if (!code) return;
            let qty = 1;
            const m = code.match(/^(\d+(?:\.\d+)?)\*(.+)$/); // "5*8961234567890" → qty 5
            if (m) { qty = +m[1]; code = m[2]; }
            $.getJSON(BT.urls.products, { q: code, barcode: 1, warehouse_id: $warehouse.val(), party_id: $party.val() }, (d) => {
                if (d.results && d.results.length) { addProduct(d.results[0], qty); $scan.val('').trigger('focus'); }
                else { $scan.addClass('is-invalid'); setTimeout(() => $scan.removeClass('is-invalid'), 800); }
            });
        });

        // Party change → remember price level / credit limit
        $party.on('select2:select', (e) => { partyMeta = e.params.data; $form.find('[name=wht_rate]').data('touched', false); recalc(); });

        // Keyboard: F2 = scan box, F3 = search, F9 = save
        $(document).on('keydown', function (e) {
            if (e.key === 'F2') { e.preventDefault(); $scan.trigger('focus'); }
            if (e.key === 'F3') { e.preventDefault(); $search.select2('open'); }
            if (e.key === 'F9') { e.preventDefault(); $form.find('button[type=submit][value=print], button[type=submit]').first().trigger('click'); }
        });
        $form.on('keydown', 'input', function (e) {
            if (e.key === 'Enter' && this.id !== 'barcode' && this.type !== 'submit') e.preventDefault();
        });

        // Submit: drop zero lines (returns list every original line) and name fields.
        $form.on('submit', function (e) {
            let i = 0;
            $form.find('input[name^="items["],select[name^="items["]').removeAttr('name');
            $tbody.find('tr').each(function () {
                const $r = $(this);
                if (BT.num($r.find('[data-f=quantity]').val()) <= 0) { $r.find('[data-f]').removeAttr('name'); return; }
                $r.find('[data-f]').each(function () {
                    $(this).attr('name', `items[${i}][${$(this).data('f')}]`).prop('disabled', false);
                });
                i++;
            });
            if (i === 0) { e.preventDefault(); alert(t('Add at least one item.')); return false; }
        });

        // Sell at the set price: users without "change price" can't edit prices or give discounts (the server checks too).
        if (cfg.lockPrice) $form.find('[name=discount]').val(0).prop('readonly', true);

        // ── offline (new sale invoices) ──────────────────────────────────
        // Items and customers are kept on this device; with no internet a bill is queued here with its own id
        // and sent once the connection is back (the server ignores a second copy).
        if (cfg.offline) {
            const O = cfg.offline;
            const store = {
                get(k, d) { try { const v = localStorage.getItem(k); return v ? JSON.parse(v) : d; } catch (e) { return d; } },
                set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); return true; } catch (e) { return false; } },
            };
            const local = () => store.get(O.catalogKey, { products: [], customers: [] });
            const queue = () => store.get(O.queueKey, []);
            const setQueue = (q) => { store.set(O.queueKey, q); showQueue(); };
            const uuid = () => (window.crypto && crypto.randomUUID) ? crypto.randomUUID()
                : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16); });
            const refresh = () => { if (navigator.onLine) $.getJSON(O.catalogUrl, { warehouse_id: $warehouse.val() }, (d) => store.set(O.catalogKey, d)); };
            const findProducts = (q) => {
                const n = (q || '').toLowerCase();
                return local().products.filter((p) => !n || p.name.toLowerCase().includes(n) || (p.sku || '').toLowerCase() === n || p.barcode === q).slice(0, 30)
                    .map((p) => ({ ...p, text: p.name + (p.sku ? ` [${p.sku}]` : '') }));
            };
            const findCustomers = (q) => {
                const n = (q || '').toLowerCase();
                return local().customers.filter((c) => !n || c.text.toLowerCase().includes(n) || (c.code || '').toLowerCase() === n).slice(0, 30);
            };
            // Search the network first, the device copy when there is no connection.
            const transport = (fallback) => (params, success) => {
                if (!navigator.onLine) { success({ results: fallback(params.data.q) }); return { abort() {} }; }
                return $.ajax(params).done(success).fail(() => success({ results: fallback(params.data.q) }));
            };
            const rewire = ($el, fallback, extra) => {
                if (!$el.length) return;
                const opts = $el.data('select2') ? $el.data('select2').options.options : {};
                if ($el.data('select2')) $el.select2('destroy');
                $el.select2($.extend(true, {}, opts, { ajax: { url: opts.ajax?.url, transport: transport(fallback), data: extra || opts.ajax?.data, processResults: (d) => d } }));
            };
            rewire($search, findProducts, (p) => ({ q: p.term, warehouse_id: $warehouse.val(), party_id: $party.val() }));
            rewire($party, findCustomers, (p) => ({ q: p.term, type: 'customer' }));
            $scan.on('keydown', function (e) {
                if (e.key !== 'Enter' || navigator.onLine) return;
                e.stopImmediatePropagation();
                const code = $.trim(this.value);
                const p = local().products.find((x) => x.barcode === code || x.sku === code);
                if (p) { addProduct(p, 1); $scan.val(''); } else { $scan.addClass('is-invalid'); setTimeout(() => $scan.removeClass('is-invalid'), 800); }
            });

            const $box = $(`<div class="alert alert-warning d-none" id="offline-box"></div>`).prependTo($form);
            function showQueue() {
                const q = queue(), failed = q.filter((b) => b.error);
                if (!q.length && navigator.onLine) { $box.addClass('d-none'); return; }
                $box.removeClass('d-none').html(`${navigator.onLine ? '' : `<div><i class="fas fa-wifi"></i> <strong>${t('No connection.')}</strong> ${t('Bills you save now are kept on this device and sent when the connection is back.')}</div>`}
                    ${q.length ? `<div class="mt-1">${q.length - failed.length} ${t('bill(s) waiting to be sent')}${navigator.onLine ? ` <button type="button" class="btn btn-sm btn-warning ms-2" data-sync>${t('Send now')}</button>` : ''}</div>` : ''}
                    ${failed.map((b) => `<div class="small text-danger mt-1">${BT.esc(b.at)} · ${BT.esc(b.party)} · ${BT.money(b.total)}: ${BT.esc(b.error)} <button type="button" class="btn btn-link btn-sm p-0 text-danger" data-drop="${b.body.client_uuid}">${t('Remove')}</button></div>`).join('')}`);
            }
            let syncing = false;
            async function sync() {
                if (syncing || !navigator.onLine) return;
                syncing = true;
                try {
                    for (const bill of queue().filter((b) => !b.error)) {
                        try {
                            const r = await $.ajax({ url: O.storeUrl, method: 'POST', contentType: 'application/json', data: JSON.stringify(bill.body), timeout: 20000 });
                            setQueue(queue().filter((b) => b.body.client_uuid !== bill.body.client_uuid));
                            $box.removeClass('d-none alert-warning').addClass('alert-success').html(`${t('Offline bill sent')}: <a href="${BT.esc(r.url)}">${BT.esc(r.number)}</a>`);
                        } catch (x) {
                            if (!x.status || x.status >= 500) break;
                            if (x.status === 419 || x.status === 401) break;
                            const msg = x.responseJSON?.errors ? Object.values(x.responseJSON.errors).flat().join(' ') : (x.responseJSON?.message || `HTTP ${x.status}`);
                            setQueue(queue().map((b) => b.body.client_uuid === bill.body.client_uuid ? { ...b, error: msg } : b));
                        }
                    }
                } finally { syncing = false; }
            }
            $box.on('click', '[data-sync]', sync);
            $box.on('click', '[data-drop]', function () {
                if (confirm(t('Remove this bill? It will not be recorded.'))) setQueue(queue().filter((b) => b.body.client_uuid !== $(this).data('drop')));
            });
            window.addEventListener('online', () => { showQueue(); sync(); refresh(); });
            window.addEventListener('offline', showQueue);
            setInterval(sync, 30000);

            // Saving with no connection: keep the bill here instead of posting the form.
            $form.on('submit', function (e) {
                if (navigator.onLine || e.isDefaultPrevented()) return;
                e.preventDefault();
                if ($tbody.find('[data-f=order_item_id],[data-f=delivery_item_id]').length) { alert(t('Bills from orders or challans need a connection.')); return false; }
                const val = (n) => $form.find(`[name=${n}]`).val();
                const items = [];
                $tbody.find('tr').each(function () {
                    const $r = $(this), it = {};
                    if (BT.num($r.find('[data-f=quantity]').val()) <= 0) return;
                    $r.find('[data-f]').each(function () { const v = $(this).val(); if (v !== '' && v !== null) it[$(this).data('f')] = v; });
                    items.push(it);
                });
                const total = recalc();
                const body = {
                    client_uuid: uuid(), sold_at: val('date'), party_id: val('party_id'), warehouse_id: val('warehouse_id'), reference: val('reference') || null,
                    customer_name: val('customer_name') || null, customer_phone: val('customer_phone') || null, discount: BT.num(val('discount')),
                    other_charges: BT.num(val('other_charges')), round_off: BT.num(val('round_off')), notes: val('notes') || null,
                    payment_mode: $form.find('[name=payment_mode]:checked').val(), paid_amount: BT.num(val('paid_amount')), payment_account_id: val('payment_account_id') || null,
                    apply_offers: $form.find('[name=apply_offers]').is(':checked'), items,
                };
                setQueue([...queue(), { at: new Date().toLocaleString(), party: $party.find('option:selected').text(), total, body }]);
                // Start the next bill.
                $tbody.empty(); $form.find('[name=discount],[name=other_charges],[name=round_off]').val(0); $form.find('[name=notes],[name=reference]').val('');
                recalc();
                $form.find('button[type=submit]').prop('disabled', false);
                alert(t('No connection — bill saved on this device and will be sent automatically.'));
                return false;
            });
            refresh();
            showQueue();
            sync();
        }

        // Initial rows
        (cfg.lines || []).forEach((l) => $tbody.append(rowHtml(l)));
        if ($form.find('[name=payment_mode]:checked').val() === 'cash') $form.find('[name=paid_amount]').prop('readonly', true);
        recalc();
        if (!isReturn) setTimeout(() => $scan.trigger('focus'), 100);
    };
})(jQuery);
