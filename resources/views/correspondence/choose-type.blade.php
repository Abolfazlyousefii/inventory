@extends('layouts.app')
@section('title','ثبت سند جدید')
@include('correspondence.assets')
@push('styles')
    @include('correspondence.inbox-styles')
    <style>
        .co.co-choose-type .ci-panel {
            padding: 24px;
            gap: 20px;
        }
        .co.co-choose-type .co-type-intro {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px 16px;
        }
        .co.co-choose-type .co-type-intro h2 {
            font-size: 1.02rem;
            font-weight: 750;
        }
        .co.co-choose-type .co-type-intro p {
            margin-top: 4px;
            color: var(--co-muted);
            font-size: .79rem;
        }
        .co.co-choose-type .co-type-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            min-width: 0;
        }
        .co.co-choose-type .co-type-card--letter {
            --co-type-accent: #23677f;
            --co-type-accent-strong: #174d62;
            --co-type-tint: #edf7fa;
            --co-type-border: #c8e0e8;
            --co-type-card-bg: #fbfeff;
        }
        .co.co-choose-type .co-type-card--advance {
            --co-type-accent: #16815d;
            --co-type-accent-strong: #126448;
            --co-type-tint: #edf8f2;
            --co-type-border: #c8e6d5;
            --co-type-card-bg: #fbfefc;
        }
        .co.co-choose-type .co-type-card--expense {
            --co-type-accent: #b96a2d;
            --co-type-accent-strong: #8d4b1f;
            --co-type-tint: #fff5e9;
            --co-type-border: #f0d9c1;
            --co-type-card-bg: #fffdfa;
        }
        html[data-app-theme="dark"] .co.co-choose-type .co-type-card--letter {
            --co-type-accent: #67bfd8;
            --co-type-accent-strong: #a0dced;
            --co-type-tint: #193844;
            --co-type-border: #315e6e;
            --co-type-card-bg: #172b34;
        }
        html[data-app-theme="dark"] .co.co-choose-type .co-type-card--advance {
            --co-type-accent: #51c394;
            --co-type-accent-strong: #93e0bc;
            --co-type-tint: #183a30;
            --co-type-border: #2d654e;
            --co-type-card-bg: #1a2e26;
        }
        html[data-app-theme="dark"] .co.co-choose-type .co-type-card--expense {
            --co-type-accent: #e5a56a;
            --co-type-accent-strong: #f2c08e;
            --co-type-tint: #47311f;
            --co-type-border: #795333;
            --co-type-card-bg: #35281d;
        }
        .co.co-choose-type .co-type-card {
            display: flex;
            flex-direction: column;
            gap: 18px;
            min-width: 0;
            min-height: 205px;
            padding: 20px;
            border: 1px solid var(--co-type-border, var(--co-line));
            border-radius: 14px;
            background: var(--co-type-card-bg, var(--co-surface));
            color: var(--co-text);
            text-decoration: none;
            box-shadow: inset 0 3px 0 var(--co-type-accent, var(--co-ink));
            transition: border-color .16s ease, background .16s ease, box-shadow .16s ease, transform .16s ease;
        }
        .co.co-choose-type .co-type-card:hover {
            border-color: var(--co-type-accent);
            background: var(--co-type-tint);
            color: var(--co-text);
            text-decoration: none;
            box-shadow: inset 0 3px 0 var(--co-type-accent), 0 10px 24px rgb(23 39 55 / 9%);
            transform: translateY(-2px);
        }
        .co.co-choose-type .co-type-card:focus-visible {
            outline: 2px solid var(--co-ink);
            outline-offset: 3px;
        }
        .co.co-choose-type .co-type-card-head {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            min-width: 0;
        }
        .co.co-choose-type .co-type-card-icon {
            display: grid;
            place-items: center;
            flex: 0 0 auto;
            width: 48px;
            height: 48px;
            border: 1px solid var(--co-type-accent);
            border-radius: 12px;
            background: var(--co-type-accent);
            color: #fff;
        }
        .co.co-choose-type .co-type-card-icon .co-icon {
            width: 23px;
            height: 23px;
        }
        .co.co-choose-type .co-type-card-copy {
            display: grid;
            gap: 5px;
            min-width: 0;
            padding-top: 2px;
        }
        .co.co-choose-type .co-type-card-copy strong {
            color: var(--co-type-accent-strong);
            font-size: .96rem;
            font-weight: 750;
            line-height: 1.7;
        }
        .co.co-choose-type .co-type-card-copy > span {
            color: var(--co-muted);
            font-size: .77rem;
            font-weight: 400;
            line-height: 1.9;
        }
        .co.co-choose-type .co-type-card-action {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-top: auto;
            padding: 9px 11px;
            border: 1px solid var(--co-type-border);
            border-radius: 9px;
            background: var(--co-type-tint);
            color: var(--co-type-accent-strong);
            font-size: .78rem;
            font-weight: 750;
            line-height: 1.6;
        }
        .co.co-choose-type .co-type-card-arrow {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: var(--co-type-accent);
            color: #fff;
            transition: transform .16s ease;
        }
        .co.co-choose-type .co-type-card-arrow .co-icon {
            width: 17px;
            height: 17px;
        }
        .co.co-choose-type .co-type-card:hover .co-type-card-arrow {
            transform: translateX(-3px);
        }
        .co.co-choose-type .co-type-card:only-child {
            grid-column: 2;
        }
        @container co (max-width: 900px) {
            .co.co-choose-type .co-type-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .co.co-choose-type .co-type-card--expense {
                grid-column: 1 / -1;
                width: calc(50% - 7px);
                justify-self: center;
            }
            .co.co-choose-type .co-type-card:only-child {
                grid-column: 1 / -1;
                width: calc(50% - 7px);
                justify-self: center;
            }
        }
        @container co (max-width: 620px) {
            .co.co-choose-type .ci-panel {
                padding: 14px;
                gap: 16px;
            }
            .co.co-choose-type .co-type-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 10px;
            }
            .co.co-choose-type .co-type-card,
            .co.co-choose-type .co-type-card--expense,
            .co.co-choose-type .co-type-card:only-child {
                grid-column: auto;
                width: 100%;
                min-height: 0;
                justify-self: stretch;
                padding: 17px;
                gap: 15px;
            }
            .co.co-choose-type .co-type-card-icon {
                width: 44px;
                height: 44px;
            }
        }
        @media (prefers-reduced-motion: reduce) {
            .co.co-choose-type .co-type-card,
            .co.co-choose-type .co-type-card-arrow {
                transition: none;
            }
            .co.co-choose-type .co-type-card:hover {
                transform: none;
            }
        }
    </style>
@endpush
@section('content')
<div class="co co-inbox co-choose-type" dir="rtl">
    @include('correspondence.inbox-heading', ['headingSubtitle'=>'ثبت سند جدید', 'headingActionUrl'=>route('correspondence.index'), 'headingActionLabel'=>'بازگشت به کارتابل', 'headingActionIcon'=>'back'])
    <section class="co-panel ci-panel co-type-panel" aria-labelledby="co-choose-type">
        <div class="co-type-intro">
            <div>
                <h2 id="co-choose-type">نوع سند را انتخاب کنید</h2>
                <p>برای شروع، نوع سند موردنظر خود را انتخاب کنید.</p>
            </div>
        </div>

        <div class="co-type-grid">
            <a class="co-type-card co-type-card--letter" href="{{ route('correspondence.create') }}">
                <span class="co-type-card-head">
                    <span class="co-type-card-icon co-type-card-icon--letter" aria-hidden="true">@include('correspondence.icon',['icon'=>'office-mail'])</span>
                    <span class="co-type-card-copy">
                        <strong>مکاتبه</strong>
                        <span>تنظیم و ارسال نامه اداری، تعیین گیرندگان و افزودن پیوست‌ها.</span>
                    </span>
                </span>
                <span class="co-type-card-action">
                    <span>شروع مکاتبه</span>
                    <span class="co-type-card-arrow" aria-hidden="true">@include('correspondence.icon',['icon'=>'arrow'])</span>
                </span>
            </a>

            @if($canRequestPayment)
                @foreach(\App\Services\Correspondence\MailboxPayments::LABELS as $kind => $label)
                    @php
                        $paymentOption = match ($kind) {
                            'advance' => [
                                'icon' => 'wallet',
                                'description' => 'ثبت درخواست مساعده و پیگیری مراحل بررسی و پرداخت.',
                                'action' => 'ثبت درخواست مساعده',
                            ],
                            'expense' => [
                                'icon' => 'receipt',
                                'description' => 'ثبت درخواست پرداخت هزینه همراه با مبلغ، تاریخ و دریافت‌کننده وجه.',
                                'action' => 'ثبت درخواست پرداخت',
                            ],
                            default => [
                                'icon' => 'file',
                                'description' => 'ثبت و پیگیری درخواست.',
                                'action' => 'ادامه',
                            ],
                        };
                    @endphp
                    <a class="co-type-card co-type-card--{{ $kind }}" href="{{ route(\App\Models\PersonnelEntry::inboxRoutePrefix($kind).'.create') }}">
                        <span class="co-type-card-head">
                            <span class="co-type-card-icon co-type-card-icon--{{ $kind }}" aria-hidden="true">@include('correspondence.icon',['icon'=>$paymentOption['icon']])</span>
                            <span class="co-type-card-copy">
                                <strong>{{ $label }}</strong>
                                <span>{{ $paymentOption['description'] }}</span>
                            </span>
                        </span>
                        <span class="co-type-card-action">
                            <span>{{ $paymentOption['action'] }}</span>
                            <span class="co-type-card-arrow" aria-hidden="true">@include('correspondence.icon',['icon'=>'arrow'])</span>
                        </span>
                    </a>
                @endforeach
            @endif
        </div>
    </section>
</div>
@endsection
