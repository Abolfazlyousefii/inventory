@extends('layouts.app')

@section('title', 'درخواست‌های کارت ویزیت')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/seller-business-card.css') }}">
@endpush

@section('content')
<div class="seller-card-ui seller-card-erp">
    @include('seller-card.icons')
    <section class="wrap">
        <div class="card-page-heading">
            <div class="section-title">
                <h2>درخواست‌های کارت ویزیت</h2>
                <p>تماس اول، نتیجه و اقدام بعدی هر مشتری را ثبت کن.</p>
            </div>
            @include('seller-card.tabs')
        </div>
        @php
            $digits = fn ($value) => \Morilog\Jalali\CalendarUtils::convertNumbers((string) $value);
            $date = fn ($value) => $digits(\App\Services\Personnel\PersonnelDates::display($value, 'Y/m/d H:i'));
        @endphp
        <div class="inbox-stats" aria-label="خلاصه درخواست‌ها">
            @foreach(['new' => ['new', 'inbox'], 'followed' => ['follow', 'phone'], 'customer' => ['client', 'check']] as $status => [$color, $icon])
                <div class="stat stat-{{ $color }}"><span>{{ $statuses[$status] }}</span><strong>{{ $digits($counts[$status] ?? 0) }}</strong><svg class="icon" aria-hidden="true"><use href="#seller-card-icon-{{ $icon }}"/></svg></div>
            @endforeach
        </div>
        <div class="inbox-panel surface">
            <div class="inbox-controls">
                <nav aria-label="فیلتر وضعیت" class="status-filters">
                    @foreach(['' => 'همه'] + $statuses as $key => $label)
                        <a class="button button-line" href="{{ route('seller-card.inbox', array_filter(['status' => $key, 'q' => $search], fn ($value) => $value !== '')) }}" @if(($filter ?? '') === $key) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <form action="{{ route('seller-card.inbox') }}" class="card-inbox-search">
                    @if($filter)<input type="hidden" name="status" value="{{ $filter }}">@endif
                    <label class="search"><input name="q" type="search" value="{{ $search }}" maxlength="70" aria-label="نام، فروشگاه یا موبایل" placeholder="نام، فروشگاه یا موبایل"></label>
                    <button class="button button-line" type="submit">جستجو</button>
                </form>
            </div>
            @if($leads?->count())
                <div class="lead-table">
                    <table>
                        <thead><tr><th scope="col">مشتری</th><th scope="col">موضوع درخواست</th><th scope="col">زمان ثبت</th><th scope="col">وضعیت</th><th scope="col">عملیات</th></tr></thead>
                        <tbody>
                            @foreach($leads as $lead)
                                <tr>
                                    <td><div class="lead-person"><span class="bubble" aria-hidden="true">{{ mb_substr($lead->name, 0, 1) }}</span>
                                        <div><strong>{{ $lead->name }}</strong><small>@if($lead->shop){{ $lead->shop }} · @endif<bdi dir="ltr">{{ $digits($lead->mobile) }}</bdi></small></div>
                                    </div></td>
                                    <td>{{ \App\Models\SellerBusinessCardLead::TOPICS[$lead->topic] }}</td>
                                    <td>{{ $date($lead->created_at) }}</td>
                                    <td><div class="lead-status"><span class="status status-{{ $lead->status }}">{{ $statuses[$lead->status] }}</span>
                                        @if($lead->due_at)<small>پیگیری {{ $date($lead->due_at) }}</small>@endif
                                    </div></td>
                                    <td><div class="lead-actions">
                                        <a class="lead-open button button-line" href="{{ route('seller-card.followup', $lead) }}" aria-label="ثبت پیگیری {{ $lead->name }}">ثبت پیگیری</a>
                                        @if($lead->customer_id)
                                            <span class="person-linked">ثبت‌شده در اشخاص</span>
                                        @elseif($canRegisterPerson)
                                            <a class="button button-line" href="{{ route('seller-card.followup', $lead) }}#lead-person-registration">ثبت در اشخاص</a>
                                        @endif
                                    </div></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if($leads->hasPages())<div class="card-paging">{{ $leads->links('pagination::bootstrap-5') }}</div>@endif
            @else
                <p class="empty">{{ $filter || $search !== '' ? 'درخواستی با این فیلتر پیدا نشد.' : 'پس از ارسال فرم مشتری، درخواست او اینجا نمایش داده می‌شود.' }}</p>
            @endif
        </div>
    </section>
</div>
@endsection
