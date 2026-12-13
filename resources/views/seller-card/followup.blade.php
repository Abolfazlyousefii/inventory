@extends('layouts.app')

@section('title', 'پیگیری درخواست کارت ویزیت')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/seller-business-card.css') }}">
@endpush

@section('content')
<div class="seller-card-ui seller-card-erp">
    @include('seller-card.icons')
    <section class="wrap">
        <div class="card-page-heading">
            <div class="section-title"><h2>پیگیری {{ $lead->name }}</h2></div>
            @include('seller-card.tabs')
        </div>
        <div class="surface card-followup">
            <div class="lead-summary">
                <a href="tel:+98{{ substr($lead->mobile, 1) }}"><bdi dir="ltr">{{ $lead->mobile }}</bdi></a>
                <span>{{ \App\Models\SellerBusinessCardLead::TOPICS[$lead->topic] }}</span>
                @if($lead->shop)<span>{{ $lead->shop }}</span>@endif
                @if($lead->city)<span>{{ $lead->city }}</span>@endif
            </div>
            @php($oldText = fn ($key, $default) => is_scalar(old($key, $default)) ? old($key, $default) : $default)
            <form method="POST" action="{{ route('seller-card.update-followup', $lead) }}" class="card-followup-form">
                @csrf
                @method('PATCH')
                <input type="hidden" name="version" value="{{ $oldText('version', $lead->version) }}">
                <label class="field" for="lead-status">وضعیت درخواست
                    <select id="lead-status" name="status" required>
                        @foreach(\App\Models\SellerBusinessCardLead::STATUSES as $value => $label)
                            <option value="{{ $value }}" @selected(old('status', $lead->status) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="field" for="lead-note">نتیجهٔ تماس یا اقدام بعدی
                    <textarea id="lead-note" name="note" rows="3" maxlength="350" placeholder="مثلاً لیست قیمت خواست. فردا پیگیری شود.">{{ $oldText('note', $lead->note) }}</textarea>
                </label>
                <div class="form-grid">
                    <label class="field" for="lead-due-date"><span>تاریخ پیگیری بعدی <small>شمسی، اختیاری</small></span>
                        <input id="lead-due-date" name="due_date" maxlength="10" dir="ltr" autocomplete="off" data-jdp data-jdp-only-date value="{{ $oldText('due_date', $lead->due_at ? \App\Services\Personnel\PersonnelDates::display($lead->due_at) : '') }}" placeholder="۱۴۰۵/۰۹/۰۱">
                    </label>
                    <label class="field" for="lead-due-time"><span>ساعت پیگیری <small>به وقت تهران</small></span>
                        <input id="lead-due-time" name="due_time" type="time" dir="ltr" value="{{ $oldText('due_time', $lead->due_at?->format('H:i')) }}">
                    </label>
                </div>
                <div class="share-actions">
                    <button type="submit" class="button button-dark">ذخیره پیگیری <svg class="icon" aria-hidden="true"><use href="#seller-card-icon-check"/></svg></button>
                    <a href="{{ route('seller-card.inbox') }}" class="button button-line">بازگشت به درخواست‌ها</a>
                </div>
            </form>
        </div>
        @if($canRegisterPerson || $lead->customer_id)
            <section id="lead-person-registration" class="surface card-followup card-person-registration" aria-labelledby="lead-person-title">
                <h2 id="lead-person-title">پرونده مشتری در اشخاص</h2>
                @if($lead->customer_id)
                    <p>این درخواست به یک پرونده مشتری متصل است.</p>
                @else
                    <p>نام، شماره تماس، فروشگاه و شهر را از همین درخواست به پرونده مشتری منتقل کن.</p>
                    <form method="POST" action="{{ route('seller-card.register-person', $lead) }}">
                        @csrf
                        <button type="submit" class="button button-dark">ثبت مشتری در اشخاص</button>
                    </form>
                @endif
            </section>
        @endif
    </section>
    <script defer src="{{ asset('js/seller-business-card.js') }}"></script>
</div>
@endsection
