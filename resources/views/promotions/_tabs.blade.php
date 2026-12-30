<ul class="nav nav-tabs mb-0">
    <li class="nav-item"><a @class(['nav-link', 'active' => $active === 'offers']) href="{{ route('promotions.index') }}"><i class="fas fa-tags"></i> {{ __('Offers') }}</a></li>
    <li class="nav-item"><a @class(['nav-link', 'active' => $active === 'discount']) href="{{ route('coupons.index') }}"><i class="fas fa-ticket-alt"></i> {{ __('Discount vouchers') }}</a></li>
    <li class="nav-item"><a @class(['nav-link', 'active' => $active === 'gift']) href="{{ route('coupons.index', ['kind' => 'gift']) }}"><i class="fas fa-gift"></i> {{ __('Gift vouchers') }}</a></li>
</ul>
