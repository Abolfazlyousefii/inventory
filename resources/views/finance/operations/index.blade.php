<x-app-layout>
    <x-slot name="title">عملیات مالی</x-slot>

    @php $financeReportsCss = public_path('css/finance-reports.css'); @endphp
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/finance-reports.css') }}?v={{ is_file($financeReportsCss) ? filemtime($financeReportsCss) : 1 }}">
        <link rel="stylesheet" href="{{ asset('css/finance-report-directory.css') }}?v={{ filemtime(public_path('css/finance-report-directory.css')) }}">
    @endpush

    <div class="finance-report-page finance-directory">
        <div class="finance-report-directory-heading">
            <h1>عملیات مالی</h1>
            <p>ابزارهای مدیریت و برنامه‌ریزی امور مالی شرکت</p>
        </div>
        <div class="finance-reports-grid">
            @if(auth()->user()?->hasAnyRole(['admin','finance']) || auth()->user()?->can('finance.approve'))
            <a class="finance-report-directory-card is-cheque-calendar" href="{{ route('finance.saeidian-cheques.index') }}">
                <div class="finance-directory-card-top">
                    <span class="finance-directory-icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="6" width="24" height="23" rx="3"/><path d="M10 3v6M22 3v6M4 13h24M10 18h3m6 0h3M10 23h3"/><path d="m19 24 2 2 4-5"/></svg></span>
                    <span class="finance-directory-tag">برنامه‌ریزی مالی</span>
                </div>
                <div><h2>تقویم مالی آریا</h2><p>مدیریت چک‌های صادره، تعهدات مالی، خواباندن چک مشتری و بررسی کسری روزانه.</p></div>
                <span class="finance-directory-card-link">مشاهده تقویم <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 10H5m5-5-5 5 5 5"/></svg></span>
            </a>
            @endif
            <a class="finance-report-directory-card is-sales" href="{{ route('finance.reports.payment-calculator.index') }}">
                <div class="finance-directory-card-top">
                    <span class="finance-directory-icon" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><rect x="6" y="3" width="20" height="26" rx="3"/><path d="M10 9h12M11 15h3m4 0h3m-10 5h3m4 0h3m-10 5h3m4 0h3"/></svg>
                    </span>
                    <span class="finance-directory-tag">ابزار محاسبات مالی</span>
                </div>
                <div><h2>ماشین حساب فروش شرایطی</h2><p>محاسبه پیش‌پرداخت، سررسید و مبلغ چک‌های مشتری، سود روزانه و ماهانه و جمع پرداخت‌ها.</p></div>
                <span class="finance-directory-card-link">شروع محاسبه <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 10H5m5-5-5 5 5 5"/></svg></span>
            </a>
        </div>
    </div>
</x-app-layout>
