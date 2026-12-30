@extends('layouts.guest')
@section('title', config('billtrix.demo.enabled') ? __('Free Demo') : __('Sign In'))
@section('content')
@if (config('billtrix.demo.enabled'))
    @php($details = session('demo_step') === 'details' || $errors->hasAny(['name', 'business_name', 'city', 'business_type']) || old('name'))
    @if ($details)
        <div class="alert alert-info py-2">{{ __('Welcome! Tell us a little about you and the demo opens straight away.') }}</div>
    @else
        <p class="mb-3">{{ __('See BillTrix working with real sample data. Enter your mobile number to start — visited before? That is all you need.') }}</p>
    @endif
    <form method="POST" action="{{ route('demo.start') }}" novalidate>
        @csrf
        <div style="position:absolute;left:-9999px" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <div class="mb-3">
            <label class="form-label" for="demo-phone">{{ __('Mobile / WhatsApp number') }} <span class="text-danger">*</span></label>
            <input id="demo-phone" name="phone" type="tel" inputmode="tel" class="form-control form-control-lg @error('phone') is-invalid @enderror" value="{{ old('phone', request()->cookie('demo_phone')) }}" required maxlength="25" placeholder="03XX XXXXXXX" autocomplete="tel" @unless ($details) autofocus @endunless>
        </div>
        @if ($details)
            <div class="mb-3">
                <label class="form-label" for="demo-name">{{ __('Your name') }} <span class="text-danger">*</span></label>
                <input id="demo-name" name="name" type="text" class="form-control form-control-lg @error('name') is-invalid @enderror" value="{{ old('name') }}" required maxlength="80" autocomplete="name" autofocus>
            </div>
            <div class="mb-3">
                <label class="form-label" for="demo-business">{{ __('Shop / company name') }} <span class="text-danger">*</span></label>
                <input id="demo-business" name="business_name" type="text" class="form-control @error('business_name') is-invalid @enderror" value="{{ old('business_name') }}" required maxlength="120" autocomplete="organization">
            </div>
            <div class="row g-2">
                <div class="col-sm-6 mb-3">
                    <label class="form-label" for="demo-city">{{ __('City') }} <span class="text-danger">*</span></label>
                    <input id="demo-city" name="city" type="text" class="form-control @error('city') is-invalid @enderror" value="{{ old('city') }}" required maxlength="60" autocomplete="address-level2">
                </div>
                <div class="col-sm-6 mb-3">
                    <label class="form-label" for="demo-type">{{ __('Business type') }} <span class="text-danger">*</span></label>
                    <select id="demo-type" name="business_type" class="form-select @error('business_type') is-invalid @enderror" required>
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach (config('billtrix.demo.business_types') as $t)
                            <option value="{{ $t }}" @selected(old('business_type') === $t)>{{ __($t) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg w-100"><i class="fas fa-play me-1"></i> {{ __('Open the free demo') }}</button>
        @else
            <button type="submit" class="btn btn-primary btn-lg w-100">{{ __('Continue') }} <i class="fas fa-arrow-right ms-1"></i></button>
        @endif
        <p class="small text-center mt-2 mb-1">{!! __('By continuing, you agree to our :terms and :privacy.', [
            'terms' => '<a href="https://billtrix.com/terms-conditions/" target="_blank" rel="noopener">'.e(__('Terms & Conditions')).'</a>',
            'privacy' => '<a href="https://billtrix.com/privacy-policy/" target="_blank" rel="noopener">'.e(__('Privacy Policy')).'</a>',
        ]) !!}</p>
        <p class="text-muted small text-center mt-0 mb-0">{{ __('For business owners. We will WhatsApp you to help set BillTrix up for your business.') }}</p>
    </form>
@else
    @include('auth.partials.signin')
@endif
@endsection