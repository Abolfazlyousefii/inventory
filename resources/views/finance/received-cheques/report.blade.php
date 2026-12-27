@extends($print ? 'finance.received-cheques.print-layout' : 'layouts.app')
@section('title', 'گزارش چک‌های دریافتی')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/received-cheque-report.css') }}?v={{ filemtime(public_path('css/received-cheque-report.css')) }}">
@endpush
@section('content')
@php
    use App\Support\SalesActivityFormat as Fmt;
    $index = static fn (array $filters = []) => route('finance.cheques.index', $filters);
    $upcoming = static fn ($from, $to) => $index(['due' => 'upcoming', 'due_from' => $from, 'due_to' => $to, 'sort' => 'due']);
    $cards = [
        ['week', 'سررسید ۷ روز آینده', $upcoming($report['from'], $report['week_end'])],
        ['month', 'سررسید ۳۰ روز آینده', $upcoming($report['from'], $report['end'])],
        ['bounced', 'برگشتی‌های باز', $index(['state'=>'bounced'])],
    ];
    $weekdays = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
    $peak = max(1, (int) $report['days']->max('total'));
@endphp
<div class="crp" dir="rtl">
    <header class="crp-head">
        <div>
            <h1>گزارش چک‌های دریافتی</h1>
            <p>@if($print)آریا گستر · @endif{{ Fmt::date($report['today']) }} · مبالغ به ریال</p>
        </div>
        <nav aria-label="خروجی گزارش">
            @if($print)
                <a href="{{ route('finance.cheques.report') }}">بازگشت به گزارش</a>
                <button type="button" class="crp-primary" onclick="window.print()">چاپ یا ذخیرهٔ PDF</button>
            @else
                <a href="{{ $index() }}" class="crp-back">بازگشت به چک‌ها</a>
                <a href="{{ route('finance.cheques.report', ['format'=>'print']) }}" target="_blank" rel="noopener">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 8V3h12v5M6 17H3V8h18v9h-3M6 14h12v7H6zM17 11h1"/></svg>
                    چاپ
                </a>
                <a href="{{ route('finance.cheques.report', ['format'=>'xlsx']) }}" class="crp-primary">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>
                    اکسل
                </a>
            @endif
        </nav>
    </header>
    <div class="crp-cards">
        @foreach($cards as [$key, $label, $href])
            <a class="crp-card crp-{{ $key }}" @unless($print) href="{{ $href }}" @endunless>
                <div><strong>{{ $label }}</strong><span>{{ Fmt::number($report[$key]['qty']) }} فقره</span></div>
                <b>{{ Fmt::number($report[$key]['amount']) }} <small>ریال</small></b>
                <small>
                    @if($key === 'bounced')
                        {{ Fmt::number($report['customers']->count()) }} مشتری · کل دورهٔ جدید
                    @else
                        از <bdi>{{ Fmt::date($report['from']) }}</bdi> تا <bdi>{{ Fmt::date($report[$key === 'week' ? 'week_end' : 'end']) }}</bdi>
                    @endif
                </small>
            </a>
        @endforeach
    </div>
    <p class="crp-note">سررسیدها از فردا محاسبه می‌شوند و فقط چک‌های جدیدِ نزد شرکت و در جریان وصول را در بر می‌گیرند. مبلغ ۷ روز در جمع ۳۰ روز آمده است.</p>
    <div class="crp-tables">
        <section>
            <h2>تقویم سررسید <small>{{ Fmt::number($report['days']->count()) }} روز دارای چک</small></h2>
            <table aria-label="سررسیدهای ۳۰ روز آینده">
                <thead><tr><th>سررسید</th><th>تعداد</th><th>مبلغ (ریال)</th></tr></thead>
                <tbody>
                    @forelse($report['days'] as $day)
                        <tr>
                            <td><a @unless($print) href="{{ $upcoming($day->day, $day->day) }}" @endunless>
                                <bdi>{{ Fmt::date($day->day) }}</bdi>
                                <small>{{ $weekdays[(int) date('w', strtotime($day->day))] }}</small>
                            </a></td>
                            <td>{{ Fmt::number($day->qty) }}</td>
                            <td><bdi>{{ Fmt::number($day->total) }}</bdi>
                                <div class="crp-bar" aria-hidden="true"><i style="width:{{ round(100 * $day->total / $peak, 2) }}%"></i></div>
                            </td>
                        </tr>
                    @empty
                        <tr><td class="crp-empty" colspan="3">در این بازه چکی سررسید نمی‌شود.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
        <section>
            <h2>چک‌های برگشتی به تفکیک مشتری <small>به ترتیب مبلغ</small></h2>
            <table aria-label="چک‌های برگشتی باز به تفکیک مشتری">
                <thead><tr><th>مشتری</th><th>تعداد</th><th>مبلغ (ریال)</th></tr></thead>
                <tbody>
                    @forelse($report['customers'] as $row)
                        <tr>
                            <td><a @unless($print) href="{{ $index(['customer_id'=>$row->client_id, 'state'=>'bounced']) }}" @endunless>
                                {{ Fmt::fa($row->customer) }} <small>کد {{ Fmt::fa($row->client_id) }}</small>
                            </a></td>
                            <td>{{ Fmt::number($row->qty) }}</td>
                            <td><bdi>{{ Fmt::number($row->total) }}</bdi></td>
                        </tr>
                    @empty
                        <tr><td class="crp-empty" colspan="3">چک برگشتی باز وجود ندارد.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
@endsection
