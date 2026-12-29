@php
    use App\Support\SalesActivityFormat as FollowUpFormat;
    $today = today()->toDateString();
@endphp
<div class="fq-card overflow-hidden">
    <div class="fq-approved">
        @forelse($deferredRows as $row)
            @php
                $sale = $row['invoice'];
                $details = $row['details'];
                $plan = $details['plan'];
                $due = $details['follow_up_date'];
                $number = FollowUpFormat::fa($sale->uuid);
                $cheques = collect($plan['cheques'] ?? []);
            @endphp
            <article class="fq-sale" aria-label="پیگیری فاکتور {{ $number }}">
                <div class="fq-sale-customer">
                    <header>
                        @if($row['view'])
                            <a class="fq-sale-code" href="{{ $row['view'] }}" aria-label="مشاهدهٔ فاکتور {{ $number }}"><bdi dir="ltr">{{ $number }}</bdi></a>
                        @else
                            <bdi dir="ltr" class="fq-sale-code">{{ $number }}</bdi>
                        @endif
                        <strong>{{ FollowUpFormat::fa($sale->customer_name ?: 'بدون نام') }}</strong>
                    </header>
                    <div class="fq-sale-meta">
                        @if($sale->customer_mobile)<bdi dir="ltr">{{ FollowUpFormat::fa($sale->customer_mobile) }}</bdi>@endif
                        <span>{{ $sale->shipped_at ? 'ارسال‌شده' : ($details['can_ship_early'] ? 'مجوز ارسال پیش از تکمیل دریافت‌ها' : 'ارسال پس از تکمیل دریافت‌ها') }}</span>
                    </div>
                </div>
                <div class="fq-sale-terms">
                    <dl class="fq-sale-amounts">
                        <div><dt>مانده <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FollowUpFormat::number($details['remaining']) }}</bdi></dd></div>
                        <div><dt>نقدی مصوب <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FollowUpFormat::number($plan['cash'] ?? 0) }}</bdi></dd></div>
                        <div><dt>چک مصوب <small>(ریال)</small></dt><dd><bdi dir="ltr">{{ FollowUpFormat::number($cheques->sum('amount')) }}</bdi></dd></div>
                    </dl>
                    @if($cheques->isNotEmpty())
                        <details class="fq-sale-schedule">
                            <summary>سررسید {{ FollowUpFormat::number($cheques->count()) }} فقره چک مصوب</summary>
                            <table aria-label="برنامهٔ مصوب چک‌های فاکتور {{ $number }}">
                                <thead><tr><th scope="col">چک</th><th scope="col">سررسید</th><th scope="col">مبلغ (ریال)</th></tr></thead>
                                <tbody>
                                    @foreach($cheques as $cheque)
                                        <tr>
                                            <th scope="row">{{ FollowUpFormat::number($loop->iteration) }}</th>
                                            <td><bdi dir="ltr">{{ FollowUpFormat::fa($cheque['due_date'] ?? '—') }}</bdi></td>
                                            <td><bdi dir="ltr">{{ FollowUpFormat::number($cheque['amount']) }}</bdi></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </details>
                    @endif
                </div>
                <div class="fq-sale-deadline">
                    <span>{{ $due < $today ? 'پیگیری عقب‌افتاده' : ($due === $today ? 'پیگیری امروز' : 'موعد پیگیری') }}</span>
                    <div><time datetime="{{ $due }}" dir="ltr" @class(['fw-bold', 'timer-red' => $due < $today, 'timer-yellow' => $due === $today])>{{ FollowUpFormat::date($due) }}</time></div>
                </div>
                <footer class="fq-sale-footer">
                    <div class="fq-sale-note">
                        <details>
                            <summary>
                                <strong>تأیید {{ FollowUpFormat::fa($row['approver']) }}</strong>
                                <span><bdi dir="ltr">{{ FollowUpFormat::dateTime($details['approved_at']) }}</bdi></span>
                                <b>دلیل تعویق</b>
                            </summary>
                            <p>{{ FollowUpFormat::fa($details['reason']) }}</p>
                        </details>
                    </div>
                    <div class="fq-actions">
                        @if($row['receive'])
                            <a class="btn fq-sale-review" href="{{ $row['receive'] }}" aria-label="ثبت دریافت فاکتور {{ $number }}">ثبت دریافت</a>
                        @elseif($row['statement'])
                            <a class="btn fq-sale-review" href="{{ $row['statement'] }}">ثبت در گردش حساب</a>
                        @elseif($row['view'])
                            <a class="btn fq-sale-review" href="{{ $row['view'] }}">مشاهدهٔ فاکتور</a>
                        @endif
                    </div>
                </footer>
            </article>
        @empty
            <div class="empty-state">فاکتوری در انتظار تکمیل دریافت نیست.</div>
        @endforelse
    </div>
    @if($deferredRows->hasPages())<div class="p-2">{{ $deferredRows->links() }}</div>@endif
</div>
