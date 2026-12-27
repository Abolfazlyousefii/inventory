@php
  use App\Support\SalesActivityFormat as FqFormat;

  $rial = fn($v) => FqFormat::number((int) $v) . ' ریال';
  $fmtDate = fn($d) => $d ? FqFormat::dateTime($d) : '—';
  $expired = (bool) $o->getAttribute('finance_reservation_expired');
  $seconds = $o->getAttribute('finance_seconds_remaining');
  $label = $o->getAttribute('finance_reservation_label');
  $expiresIso = $o->stock_frozen_until?->toIso8601String();
@endphp
@if($salesDesk ?? \App\Support\SalesWorkflow::enabled())
  @php
    $legacy = $o->sales_stage === null;
    $reviewUrl = $legacy ? route('preinvoice.draft.finance', $o->uuid) : route('sales-workflow.show', $o);
    $plan = $legacy ? [] : ($o->sales_terms['plan'] ?? []);
    $cash = $plan['cash'] ?? null;
    $total = $plan['total'] ?? null;
    $cheques = collect(is_array($plan['cheques'] ?? null) ? $plan['cheques'] : []);
    $valid = \App\Support\SalesWorkflow::hasMatchingSchedule($plan, (int) $o->total_price);
    $openAmount = $valid ? ($plan['open_amount'] ?? 0) : 0;
    $withoutReceipt = $openAmount > 0 && $openAmount === $total;
    $chequeTotal = $valid ? $cheques->sum('amount') : null;
    $history = collect($legacy ? [] : $o->sales_history);
    $decision = $history->last();
    $lastReturn = $history->last(static fn ($entry) => ($entry['action'] ?? '') === 'برگشت به مدیر فروش');
    $returnReason = trim((string) ($lastReturn['note'] ?? ''));
    $managerNote = trim((string) ($decision['note'] ?? ''));
  @endphp
  <article class="fq-sale" data-reservation-row aria-labelledby="fq-sale-{{ $o->id }}">
    <div class="fq-sale-customer">
      <header>
        <a id="fq-sale-{{ $o->id }}" class="fq-sale-code" href="{{ $reviewUrl }}">
          <span class="visually-hidden">پیش‌فاکتور</span><bdi dir="ltr">{{ FqFormat::fa($o->uuid) }}</bdi>
        </a>
        <strong>{{ FqFormat::fa($o->customer_name ?: 'بدون نام') }}</strong>
        @if($legacy)<span class="fq-sale-legacy">روند قبلی</span>@endif
        @if($openAmount)
          <span class="fq-sale-open">حساب‌باز · <bdi dir="ltr">{{ FqFormat::number($openAmount) }}</bdi> ریال</span>
        @endif
        @if($lastReturn)
          <span class="fq-sale-resubmitted">ارسال مجدد</span>
        @endif
      </header>
      @if(!empty($creditExcesses[$o->id]))
        <div class="fq-credit-warning">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
            <circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/>
          </svg>
          <span>عبور از سقف اعتبار</span>
          <strong><bdi dir="ltr">{{ FqFormat::number($creditExcesses[$o->id]) }}</bdi> ریال</strong>
        </div>
      @endif
      <div class="fq-sale-meta">
        @if($o->customer_mobile)<bdi dir="ltr">{{ FqFormat::fa($o->customer_mobile) }}</bdi>@endif
        <span>{{ FqFormat::number($o->items->sum('quantity')) }} عدد</span>
        @if($o->creator?->name)<span>ثبت‌کننده {{ FqFormat::fa($o->creator->name) }}</span>@endif
        <span>ثبت <bdi dir="ltr">{{ FqFormat::dateTime($o->created_at) }}</bdi></span>
      </div>
    </div>
    @if($legacy)
      <div class="fq-sale-terms">
        <dl class="fq-sale-amounts">
          <div><dt>مبلغ پیش‌فاکتور <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FqFormat::number($o->total_price) }}</bdi></dd></div>
          <div><dt>شرایط پرداخت</dt><dd>{{ FqFormat::fa(\Illuminate\Support\Str::limit($o->payment_terms_note ?: '—', 70)) }}</dd></div>
        </dl>
      </div>
    @elseif($valid)
      <div class="fq-sale-terms">
        <dl class="fq-sale-amounts">
          <div><dt>جمع مصوب <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FqFormat::number($total) }}</bdi></dd></div>
          @if($withoutReceipt)
            <div><dt>هنگام صدور</dt><dd>بدون دریافت</dd></div>
          @else
            <div><dt>نقدی <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FqFormat::number($cash) }}</bdi></dd></div>
            <div><dt>{{ $cheques->isEmpty() ? 'بدون چک' : 'جمع '.FqFormat::number($cheques->count()).' فقره چک' }} <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FqFormat::number($chequeTotal) }}</bdi></dd></div>
          @endif
        </dl>
        @if($cheques->isNotEmpty())
          <details class="fq-sale-schedule">
            <summary aria-label="ریز سررسیدهای پیش‌فاکتور {{ FqFormat::fa($o->uuid) }}">ریز سررسیدها</summary>
            <table aria-label="برنامهٔ چک‌های مصوب">
              <thead><tr><th scope="col">چک</th><th scope="col">سررسید</th><th scope="col">مبلغ (ریال)</th></tr></thead>
              <tbody>
                @foreach($cheques as $cheque)
                  <tr>
                    <th scope="row">{{ FqFormat::number($loop->iteration) }}</th>
                    <td><bdi dir="ltr">{{ FqFormat::fa($cheque['due_date']) }}</bdi></td>
                    <td><bdi dir="ltr">{{ FqFormat::number($cheque['amount']) }}</bdi></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </details>
        @endif
      </div>
    @else
      <div class="fq-sale-alert">مبالغ توافق نیاز به بررسی مدیر فروش دارد.</div>
    @endif
    <div class="fq-sale-deadline" data-reservation-timer data-expires-at="{{ $expiresIso }}" data-label="مهلت نامشخص">
      <span>پایان رزرو <bdi dir="ltr">{{ FqFormat::dateTime($o->stock_frozen_until) }}</bdi></span>
      <div><svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        <span class="visually-hidden">زمان باقی‌مانده</span>
        <bdi dir="ltr" class="reservation-countdown">{{ $expiresIso ? '—' : 'مهلت نامشخص' }}</bdi>
      </div>
    </div>
    <footer class="fq-sale-footer">
      @if($legacy)
        <div class="fq-sale-note">این پیش‌فاکتور با روند قبلی بررسی می‌شود.</div>
      @elseif($managerNote !== '' || $returnReason !== '')
        <div class="fq-sale-note">
          @if($returnReason !== '' || mb_strlen($managerNote) > 100)
            <details>
              <summary>
                <strong>{{ $lastReturn ? 'پاسخ مدیر فروش' : 'یادداشت مدیر فروش' }}</strong>
                <span>{{ FqFormat::fa($managerNote) }}</span>
                <b>{{ $returnReason !== '' ? 'علت ارجاع قبلی' : 'متن کامل' }}</b>
              </summary>
              @if($returnReason !== '')
                <p><strong>آخرین ارجاع مالی</strong> {{ FqFormat::fa($returnReason) }}</p>
              @endif
            </details>
          @else
            <strong>یادداشت مدیر فروش</strong>
            <span>{{ FqFormat::fa($managerNote) }}</span>
          @endif
        </div>
      @endif
      @include('preinvoice.partials.finance-actions', ['o' => $o, 'isExpired' => $expired])
    </footer>
  </article>
@elseif(!($mobile ?? false))
<tr data-reservation-row class="{{ $expired ? 'table-danger' : '' }}"><td><a class="fw-bold" href="{{ route('preinvoice.draft.finance',$o->uuid) }}">{{ FqFormat::fa($o->uuid) }}</a><div>{{ FqFormat::fa($o->customer_name ?: '—') }}</div><div class="small fq-muted">{{ FqFormat::fa($o->customer_mobile ?: 'بدون موبایل') }}</div></td><td>{{ FqFormat::fa($o->creator?->name ?? '—') }}</td><td>{{ FqFormat::number($o->items->sum('quantity')) }}</td><td>{{ $rial($o->total_price) }}</td><td class="small text-break">{{ Str::limit($o->payment_terms_note ?: '—',70) }}</td><td>{{ $fmtDate($o->created_at) }}</td><td>@include('preinvoice.partials.reservation-countdown',['o'=>$o])</td><td class="text-end">@include('preinvoice.partials.finance-actions',['o'=>$o,'isExpired'=>$expired])</td></tr>
@else
<div class="doc-mobile {{ $expired ? 'border-danger' : '' }}" data-reservation-row><div class="d-flex justify-content-between gap-2"><a class="fw-bold" href="{{ route('preinvoice.draft.finance',$o->uuid) }}">{{ FqFormat::fa($o->uuid) }}</a><span>{{ $rial($o->total_price) }}</span></div><div class="small fq-muted">{{ FqFormat::fa($o->customer_name ?: '—') }} | {{ FqFormat::fa($o->customer_mobile ?: 'بدون موبایل') }}</div><div class="doc-grid my-2"><div><span class="label">فروشنده</span>{{ FqFormat::fa($o->creator?->name ?? '—') }}</div><div><span class="label">اقلام</span>{{ FqFormat::number($o->items->sum('quantity')) }}</div><div><span class="label">ثبت</span>{{ $fmtDate($o->created_at) }}</div><div><span class="label">شرایط پرداخت</span>{{ Str::limit($o->payment_terms_note ?: '—',50) }}</div></div>@include('preinvoice.partials.reservation-countdown',['o'=>$o])<div class="mt-2">@include('preinvoice.partials.finance-actions',['o'=>$o,'isExpired'=>$expired])</div></div>
@endif
