@php
    use App\Services\ChequeResolutionService as Resolution;
    use App\Support\SalesActivityFormat as Fmt;
@endphp
@if($resolutions->isNotEmpty())
    @foreach($resolutions as $event)
        @if($loop->first)
            <div class="rc-outcome">
        @elseif($loop->iteration === 2)
            <details class="rc-fold"><summary>پیگیری‌های قبلی ({{ Fmt::number($resolutions->count()-1) }})</summary>
            <ol class="rc-history"><li>
        @else
            <li>
        @endif
        <b>{{ Resolution::LABELS[$event->kind] }}</b> · <bdi>{{ Fmt::date($event->effective_date) }}</bdi>
        @if($event->cash_reference)<span>رسید <bdi>{{ Fmt::fa($event->cash_reference) }}</bdi></span>@endif
        @if($event->kind === 'split')
            <div class="rc-split-source">
                بابت چک
                @if($event->cheque_id != $cheque->id)
                    <button class="rc-link" type="button" data-rc-detail="{{ route('finance.cheques.show', $event->cheque_id) }}">{{ Fmt::fa($event->original_number ?: 'اولیه') }}</button>
                @else
                    {{ Fmt::fa($event->original_number ?: 'اولیه') }}
                @endif
            </div>
            @foreach($divisions->get($event->id, []) as $piece)
                <div class="rc-between" data-rc-part>
                    @if(!$piece->cheque_id)
                        <span>نقدی</span>
                    @elseif($piece->cheque_id == $cheque->id)
                        <strong>چک {{ Fmt::fa($piece->cheque_number) }}</strong>
                    @else
                        <button class="rc-link" type="button" data-rc-detail="{{ route('finance.cheques.show', $piece->cheque_id) }}">چک {{ Fmt::fa($piece->cheque_number) }}</button>
                    @endif
                    @if($piece->due_date)<small>{{ Fmt::date($piece->due_date) }}</small>@endif
                    <bdi>{{ Fmt::number($piece->amount) }} ریال</bdi>
                </div>
            @endforeach
        @elseif($event->replacement_id)
            <div>چک
                @if($event->cheque_id != $cheque->id)
                    <button class="rc-link" type="button" data-rc-detail="{{ route('finance.cheques.show', $event->cheque_id) }}">{{ Fmt::fa($event->original_number ?: 'قبلی') }}</button>
                @else
                    {{ Fmt::fa($event->original_number ?: 'قبلی') }}
                @endif
                با چک
                @if($event->replacement_id != $cheque->id)
                    <button class="rc-link" type="button" data-rc-detail="{{ route('finance.cheques.show', $event->replacement_id) }}">{{ Fmt::fa($event->new_number) }}</button>
                @else
                    {{ Fmt::fa($event->new_number) }}
                @endif
                جایگزین شد.
            </div>
        @elseif($event->cheque_id != $cheque->id)
            <button type="button" class="rc-link" data-rc-detail="{{ route('finance.cheques.show', $event->cheque_id) }}">چک {{ Fmt::fa($event->original_number) }}</button>
        @endif
        @if($event->note)<p>{{ Fmt::fa($event->note) }}</p>@endif
        <small>{{ Fmt::fa($event->operator ?: 'کاربر نامشخص') }} · ثبت {{ Fmt::dateTime($event->created_at) }}</small>
        @if($loop->first)
            </div>
        @else
            </li>
            @if($loop->last)</ol></details>@endif
        @endif
    @endforeach
@endif
@if($canResolve)
    <details class="rc-fold rc-change rc-resolution" data-rc-resolution open>
        <summary>تعیین تکلیف چک برگشتی</summary>
        <form method="post" id="rc-resolution-form" class="rc-fields" action="{{ route('finance.cheques.resolution', $cheque) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $version }}">
            <label>نتیجهٔ پیگیری
                <select required name="kind">
                    @foreach(Resolution::LABELS as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <label>تاریخ پیگیری
                <input name="date" dir="ltr" type="text" required maxlength="10" value="{{ Fmt::date(now('Asia/Tehran')) }}" placeholder="۱۴۰۵/۰۱/۰۱">
            </label>
            <label data-rc-kind="replace" hidden>شماره چک جدید
                <input name="number" dir="ltr" required maxlength="100" disabled>
            </label>
            <label data-rc-kind="replace" hidden>بانک چک جدید
                <input name="bank" required maxlength="100" disabled>
            </label>
            <label data-rc-kind="replace" hidden>سررسید چک جدید
                <input name="due_date" dir="ltr" required maxlength="10" placeholder="۱۴۰۵/۰۱/۰۱" disabled>
            </label>
            <label data-rc-kind="replace" hidden>وضعیت صیادی
                <select name="sayad_status" disabled><option value="unregistered">ثبت‌نشده</option><option value="registered">ثبت‌شده</option></select>
            </label>
            <label data-rc-kind="split" hidden>نقدی (ریال) <small>اختیاری</small>
                <input type="text" name="cash_amount" data-rc-money dir="ltr" inputmode="numeric" placeholder="۰" maxlength="27" disabled>
            </label>
            <label class="rc-wide" data-rc-cash-reference hidden>شماره رسید نقدی
                <input name="cash_reference" required maxlength="100" disabled>
            </label>
            <section class="rc-wide rc-split" data-rc-kind="split" data-face="{{ $cheque->amount }}" aria-label="تقسیم مبلغ چک" hidden>
                <div class="rc-split-total">
                    <span>مبلغ چک <bdi>{{ Fmt::number($cheque->amount) }}</bdi> ریال</span>
                    <output data-rc-remainder aria-live="polite"></output>
                </div>
                <div data-rc-cheques></div>
                <template data-rc-row-template>
                    <div class="rc-split-row" role="group">
                        <div class="rc-wide rc-split-heading">
                            <strong data-rc-title></strong>
                            <button type="button" class="rc-link" data-rc-fill>درج مانده</button>
                            <button type="button" data-rc-remove>حذف</button>
                        </div>
                        <label>شماره چک<input data-field="number" dir="ltr" required maxlength="100"></label>
                        <label>بانک<input data-field="bank" required maxlength="100"></label>
                        <label class="rc-split-sayad">ثبت صیادی
                            <select data-field="sayad_status"><option value="unregistered">ثبت‌نشده</option><option value="registered">ثبت‌شده</option></select>
                        </label>
                        <label class="rc-split-amount">مبلغ (ریال)
                            <input data-field="amount" data-rc-money type="text" inputmode="numeric" dir="ltr" required maxlength="27" placeholder="۰">
                        </label>
                        <label class="rc-split-due">سررسید
                            <input data-field="due_date" dir="ltr" required maxlength="10" placeholder="۱۴۰۵/۰۱/۰۱">
                        </label>
                    </div>
                </template>
                <button type="button" class="rc-link rc-split-add" data-rc-add><svg aria-hidden="true"><use href="#rc-plus"/></svg>افزودن چک</button>
                <small data-rc-split-hint></small>
            </section>
            <label class="rc-wide">یادداشت <small>اختیاری</small><input type="text" name="note" maxlength="500"></label>
            <div class="rc-wide rc-note" data-rc-kind="replace" hidden>چک جدید به مبلغ {{ Fmt::number($cheque->amount) }} ریال جایگزین می‌شود. سهم فاکتورها ثابت می‌ماند.</div>
            <div class="rc-wide rc-note" data-rc-kind="cash" hidden>تسویهٔ کل مبلغ {{ Fmt::number($cheque->amount) }} ریال روی همین سند ثبت می‌شود. پرداخت دیگری ثبت نکنید.</div>
            <div class="rc-wide rc-note" data-rc-kind="recover" hidden>وصول کل مبلغ همین چک را پس از تأیید بانک ثبت کنید.</div>
            <label class="rc-wide rc-confirm"><input type="checkbox" name="confirmed" required value="1">نتیجهٔ پیگیری را تأیید می‌کنم.</label>
            <div class="rc-wide rc-error" role="alert" hidden></div>
            <button class="rc-btn rc-primary" type="submit">ثبت نتیجه</button>
        </form>
    </details>
@endif
