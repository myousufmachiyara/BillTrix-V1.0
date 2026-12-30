<?php

namespace App\Http\Controllers\Trade;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Coupon;
use App\Services\CouponService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Discount voucher codes and gift vouchers. */
class CouponController extends Controller
{
    public function __construct(private CouponService $service) {}

    public function index(Request $request): View
    {
        $this->allow('promotions.view');
        $kind = $request->query('kind') === 'gift' ? 'gift' : 'discount';
        $coupons = Coupon::with('party:id,name')->withSum('uses', 'amount')->withCount('uses')->where('kind', $kind)
            ->when($request->filled('q'), fn ($q) => $q->where('code', 'like', '%'.strtoupper(trim($request->query('q'))).'%'))
            ->latest('id')->paginate(40)->withQueryString();

        return view('promotions.coupons', compact('coupons', 'kind'));
    }

    public function create(Request $request): View
    {
        $kind = $request->query('kind') === 'gift' ? 'gift' : 'discount';
        $this->allow($kind === 'gift' ? 'promotions.sell_gift' : 'promotions.manage');

        return view('promotions.coupon-form', ['kind' => $kind, 'code' => $this->service->newCode($kind === 'gift' ? 'GV' : 'DV'),
            'accounts' => Account::cashOrBank()->where('is_group', false)->orderBy('code')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $kind = $request->input('kind') === 'gift' ? 'gift' : 'discount';
        $this->allow($kind === 'gift' ? 'promotions.sell_gift' : 'promotions.manage');
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('coupons')->where('business_id', \App\Support\Tenant::idOrFail())],
            'value' => ['required', 'numeric', 'gt:0', ...($request->input('value_type') === 'percent' && $kind === 'discount' ? ['max:100'] : [])],
            'value_type' => ['nullable', 'in:amount,percent'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'starts_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:today'],
            'party_id' => ['nullable', $this->owned('parties')],
            'account_id' => [$kind === 'gift' ? 'required' : 'nullable', $this->owned('accounts')],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['code.regex' => __('Use letters, numbers and dashes only.')]);
        $data['code'] = strtoupper($data['code'] ?? '') ?: null;

        if ($kind === 'gift') {
            $coupon = $this->service->issueGift($data);

            return redirect()->route('coupons.show', $coupon)->with('success', __('Gift voucher :c sold for :v.', ['c' => $coupon->code, 'v' => money($coupon->value)]));
        }
        $coupon = Coupon::create(['kind' => 'discount', 'code' => $data['code'] ?? $this->service->newCode('DV'), 'value_type' => $data['value_type'] ?? 'amount', 'created_by' => auth()->id()]
            + collect($data)->only(['value', 'min_amount', 'max_uses', 'starts_on', 'expires_on', 'party_id', 'notes'])->all());

        return redirect()->route('coupons.show', $coupon)->with('success', __('Discount voucher :c created.', ['c' => $coupon->code]));
    }

    public function show(Coupon $coupon): View
    {
        $this->allow('promotions.view');
        $coupon->load(['party:id,name', 'uses.invoice:id,number,date,type']);

        return view('promotions.coupon-show', compact('coupon'));
    }

    public function update(Request $request, Coupon $coupon): RedirectResponse
    {
        $this->allow('promotions.manage');
        $data = $request->validate(['is_active' => ['boolean'], 'expires_on' => ['nullable', 'date']]);
        $coupon->update(['is_active' => $request->boolean('is_active'), 'expires_on' => $data['expires_on'] ?? null]);

        return back()->with('success', __('Saved.'));
    }

    public function destroy(Coupon $coupon): RedirectResponse
    {
        $this->allow('promotions.manage');
        $kind = $coupon->kind;
        $this->service->delete($coupon);

        return redirect()->route('coupons.index', ['kind' => $kind])->with('success', __('Deleted.'));
    }
}
