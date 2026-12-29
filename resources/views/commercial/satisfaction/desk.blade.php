@extends('layouts.app')
@section('title', 'میز تماس و پیگیری فروش')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/customer-survey-desk.css') }}?v={{ filemtime(public_path('css/customer-survey-desk.css')) }}">
@endpush

@section('content')
@php
    $referrals = app(\App\Services\CallReferrals::class);
    $canRefer = $referrals->canCreate(auth()->user());
    $recipients = $canRefer ? $referrals->recipients(auth()->user()) : collect();
    $suggestions = $recipients->isNotEmpty() ? $referrals->suggestions(auth()->user(), $recipients) : [];
@endphp
<div class="survey-desk" dir="rtl">
    <div class="sd-top">
        <nav aria-label="میز تماس و پیگیری فروش">
            <button type="button" data-tab="desk" aria-pressed="true">برنامهٔ امروز</button>
            <button type="button" data-tab="search" aria-pressed="false">جست‌وجوی مشتری</button>
            <button type="button" data-tab="records" aria-pressed="false">سوابق تماس</button>
            <button type="button" data-tab="reports" aria-pressed="false">گزارش‌ها</button>
        </nav>
        <div class="sd-between">
            <small id="todayLabel"></small>
            @if($canRefer)
                <button type="button" class="sd-new-lead" id="newLead" aria-haspopup="dialog">
                    <span aria-hidden="true">＋</span> فرصت فروش جدید
                </button>
            @endif
        </div>
    </div>
    <div id="deskError" role="alert" hidden></div>
    @if($canRefer)
        <dialog id="leadDialog" class="sd-box sd-pad" aria-labelledby="leadTitle">
            <h2 id="leadTitle">فرصت فروش جدید</h2>
            <small>برای مدیر فروش ارسال می‌شود و پروندهٔ مشتری ایجاد نمی‌کند.</small>
            <form id="leadForm" action="{{ route('commercial.satisfaction.leads.store', [], false) }}" autocomplete="off" method="post">
                <div class="sd-questions">
                    <label>نام یا فروشگاه
                        <input name="name" maxlength="100" required autofocus>
                    </label>
                    <label>شماره همراه
                        <input name="phone" type="tel" dir="ltr" inputmode="tel" placeholder="۰۹۱۲۱۲۳۴۵۶۷" maxlength="20" required>
                    </label>
                </div>
                <label class="sd-note">درخواست مشتری
                    <textarea name="note" rows="3" maxlength="2000" placeholder="مثلاً برای خرید عمدهٔ قاب آیفون قیمت می‌خواهد." required></textarea>
                </label>
                <div id="leadError" role="alert" hidden></div>
                <div class="sd-actions">
                    <button class="sd-primary" id="leadSubmit" type="submit">ارسال به مدیر فروش</button>
                    <button type="button" id="cancelLead">انصراف</button>
                </div>
            </form>
        </dialog>
    @endif

    <section id="desk" aria-label="تماس با مشتری">
        <div class="sd-stats" id="planStats">
            <div class="sd-progress">
                <div class="sd-between"><strong>برنامهٔ من</strong><span id="planDone">—</span></div>
                <progress id="progress" value="0" max="1" aria-label="پیشرفت برنامهٔ امروز"></progress>
                <small id="remaining"></small>
            </div>
            <div><span>تماس‌های امروز</span><strong id="calls">—</strong><small id="completed"></small></div>
            <div class="sd-success"><span>علاقه‌مند به خرید</span><strong id="interested">—</strong><small>ثبت‌شده امروز</small></div>
            <div class="sd-warning"><span>پیگیری‌های موعددار</span><strong id="due">—</strong><small id="retry"></small></div>
        </div>

        @if($canRefer)
            <details id="sentReferrals" class="sd-box" data-url="{{ route('commercial.satisfaction.referrals.sent', [], false) }}">
                <summary>پیگیری ارجاع‌های من</summary>
                <div id="sentList" aria-live="polite"></div>
                <div class="sd-pages" id="sentPages" hidden>
                    <button id="sentPrev" type="button">قبلی</button><small id="sentPage"></small><button id="sentNext" type="button">بعدی</button>
                </div>
            </details>
        @endif
        <div class="sd-layout">
            <aside class="sd-box sd-queue">
                <div class="sd-list-head">
                    <div class="sd-between">
                        <h2 id="queueTitle">نوبت تماس</h2>
                        <small id="queueCount" aria-live="polite"></small>
                    </div>
                    <div class="sd-search">
                        <input id="search" type="search" placeholder="نام یا شماره در برنامه" aria-label="جست‌وجو در برنامه" autocomplete="off" maxlength="100">
                        <select id="queueFilter" aria-label="فیلتر برنامه">
                            <option value="">همه</option>
                            <option value="callback">موعددار</option>
                            <option value="repeat">خرید تکراری</option>
                            <option value="first">یک خرید</option>
                            <option value="prospect">بدون خرید</option>
                            <option value="carried">از قبل مانده</option>
                        </select>
                    </div>
                </div>
                <div id="customerList" aria-label="مشتریان"></div>
                <div class="sd-pages" id="queuePages" hidden>
                    <button id="queuePrev">قبلی</button><small id="queuePage"></small><button id="queueNext">بعدی</button>
                </div>
            </aside>

            <div class="sd-box" id="contactPanel">
                <div class="sd-empty" id="panelMessage" role="status">در حال آماده‌سازی برنامهٔ تماس…</div>
                <div id="customerDetails" hidden>
                    <div class="sd-between sd-profile">
                        <div>
                            <h2 id="customerName"></h2>
                            <small id="customerSeller"></small>
                        </div>
                        <a id="customerPhone" class="sd-phone">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h3l2 5-2.5 2a16 16 0 0 0 6.5 6.5l2-2.5 5 2v3a2 2 0 0 1-2 2C10 21 3 14 3 5a2 2 0 0 1 2-2Z"/></svg>
                            <bdi dir="ltr" id="phoneLabel"></bdi>
                        </a>
                    </div>
                    <div class="sd-reason" id="callReason">
                        <strong id="priority"></strong><span id="reason"></span><span id="product"></span>
                    </div>
                    <div class="sd-facts">
                        <div><small>آخرین خرید</small><strong id="lastPurchase"></strong></div>
                        <div><small>تعداد فاکتور</small><strong id="invoiceCount"></strong></div>
                        <div><small>جمع فاکتورها (ریال)</small><strong id="purchaseTotal"></strong></div>
                    </div>
                    <details id="history">
                        <summary>سوابق خرید و تماس</summary>
                        <p id="invoiceHistory"></p>
                        <small id="returns"></small>
                        <p id="contactNotes"></p>
                    </details>

                    <form id="surveyForm" autocomplete="off">
                        <fieldset class="sd-results">
                            <legend>نتیجهٔ تماس</legend>
                            <div id="resultOptions"></div>
                        </fieldset>
                        <fieldset id="surveyArea" hidden disabled>
                            <legend>نظرسنجی کامل</legend>
                            <div class="sd-purchase">
                                <label><input type="radio" name="purchase_status" value="purchased" required> خرید کرده</label>
                                <label><input type="radio" name="purchase_status" value="not_purchased"> خرید نکرده</label>
                            </div>
                            <fieldset class="sd-questions" id="buyerFields">
                                @foreach(\App\Models\CustomerSatisfaction::QUESTIONS as $key => $label)
                                    @if(str_ends_with($key, '_score'))
                                        <fieldset>
                                            <legend>{{ $label }}</legend>
                                            <div class="sd-scores">
                                                @foreach([1 => '۱', 2 => '۲', 3 => '۳', 4 => '۴', 5 => '۵'] as $value => $digit)
                                                    <label><input type="radio" name="{{ $key }}" value="{{ $value }}" required><span>{{ $digit }}</span></label>
                                                @endforeach
                                            </div>
                                            <small>۱ ضعیف تا ۵ عالی</small>
                                        </fieldset>
                                    @else
                                        <label>{{ $label }}
                                            <select name="{{ $key }}" required><option value="">انتخاب پاسخ</option><option value="yes">بله</option><option value="no">خیر</option></select>
                                        </label>
                                    @endif
                                @endforeach
                            </fieldset>
                            <fieldset class="sd-questions" id="nonBuyerFields">
                                <label>دلیل اصلی خرید نکردن
                                    <select name="no_purchase_reason" id="noPurchaseReason" required>
                                        <option value="">انتخاب دلیل</option>
                                        @foreach(\App\Models\CustomerSatisfaction::REASONS as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label>زمان احتمالی خرید
                                    <select name="purchase_timing">
                                        <option value="">نامشخص</option>
                                        <option value="week">این هفته</option><option value="month">این ماه</option>
                                        <option value="later">فعلاً قصد خرید ندارم</option><option value="seller_call">نیاز به تماس فروشنده دارم</option>
                                    </select>
                                </label>
                                <label class="sd-wide">چه چیزی به تصمیم خرید کمک می‌کند؟
                                    <textarea name="purchase_needs" maxlength="2000" rows="2" placeholder="مثلاً دریافت فهرست قیمت"></textarea>
                                </label>
                            </fieldset>
                        </fieldset>
                        <label class="sd-note">یادداشت تماس
                            <textarea name="description" rows="2" maxlength="5000" placeholder="نیاز مشتری، کالای مدنظر یا نتیجهٔ گفت‌وگو"></textarea>
                        </label>
                        @if($canRefer)
                            <div id="referralOptions" hidden>
                                <div class="sd-referral-choices">
                                    <label id="leadChoice">
                                        <input type="checkbox" id="salesLead"> فرصت فروش برای مدیر فروش
                                    </label>
                                    @if($recipients->isNotEmpty())
                                        <label><input type="checkbox" id="referToColleague"> ارجاع به همکار</label>
                                    @endif
                                </div>
                                <small id="leadHint" hidden>درخواست خرید با ثبت تماس برای مدیر فروش ارسال می‌شود.</small>
                                @if($recipients->isNotEmpty())
                                    <fieldset class="sd-questions" id="referralFields" disabled hidden>
                                        @if($suggestions)
                                            <label>موضوع ارجاع
                                                <select name="referral_category">
                                                    <option value="">انتخاب دستی</option>
                                                    @foreach($suggestions as $key => $suggestion)
                                                        <option value="{{ $key }}" data-recipient="{{ $suggestion['id'] }}">{{ $suggestion['label'] }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endif
                                        <label>گیرنده
                                            <select name="referral_to" required>
                                                <option value="">انتخاب همکار</option>
                                                @foreach($recipients as $recipient)
                                                    <option value="{{ $recipient->id }}">{{ $recipient->name }}@if($recipient->department) · {{ $recipient->department }}@endif</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label>مهلت انجام
                                            <input name="referral_due" type="text" data-jdp data-jdp-only-date data-jdp-min-date="today" dir="ltr" inputmode="numeric" placeholder="سال/ماه/روز" maxlength="10" required>
                                        </label>
                                        <label class="sd-wide">متن ارجاع برای همکار
                                            <textarea name="referral_note" rows="2" maxlength="1000" placeholder="مثلاً کد رهگیری سفارش را به مشتری اعلام کنید." required></textarea>
                                        </label>
                                    </fieldset>
                                @endif
                            </div>
                        @endif
                        <div id="followOptions" hidden>
                            <label><input type="checkbox" id="schedule"> تعیین زمان تماس بعدی</label>
                            <small id="followHint"></small>
                            <fieldset class="sd-questions" id="followFields" hidden disabled>
                                <label>تاریخ شمسی
                                    <input type="text" name="due_date" data-jdp data-jdp-only-date dir="ltr" inputmode="numeric" placeholder="۱۴۰۵/۱۰/۰۸" maxlength="10" required>
                                </label>
                                <label>ساعت به وقت تهران
                                    <input type="text" name="due_time" dir="ltr" inputmode="numeric" maxlength="5" placeholder="۱۰:۰۰" required>
                                </label>
                            </fieldset>
                        </div>
                        <div id="formError" role="alert" hidden></div>
                        <div class="sd-actions">
                            <button type="submit" class="sd-primary" id="submit" disabled>ثبت و نفر بعدی</button>
                            <small id="saveHint">نتیجهٔ تماس را انتخاب کنید.</small>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>

    <section id="records" class="sd-box sd-pad" hidden>
        <div class="sd-between">
            <h2>سوابق تماس و نظرسنجی</h2>
            <button class="sd-primary" id="newSurvey">ثبت تماس جدید</button>
        </div>
        <form id="recordFilters" class="sd-filters">
            <input type="search" id="recordSearch" placeholder="نام یا شماره مشتری" maxlength="100" aria-label="جست‌وجوی سوابق">
            <button id="recordSearchBtn">جست‌وجو</button>
            <a href="{{ route('commercial.satisfaction.archive') }}">آرشیو نظرسنجی‌ها</a>
        </form>
        <div class="sd-scroll">
            <table>
                <thead><tr><th>مشتری</th><th>تاریخ</th><th>نتیجهٔ تماس</th><th>وضعیت خرید</th><th>امتیاز</th><th>جزئیات</th></tr></thead>
                <tbody id="recordsBody"></tbody>
            </table>
        </div>
        <div id="recordEmpty" class="sd-empty" hidden>سابقه‌ای پیدا نشد.</div>
        <div class="sd-pages"><button id="recordPrev">قبلی</button><small id="recordPage"></small><button id="recordNext">بعدی</button></div>
    </section>

    <section id="reports" hidden>
        <form id="reportFilters" class="sd-filters sd-box sd-pad">
            <label>بازهٔ گزارش
                <select id="range"><option value="today">امروز</option><option value="month">۳۰ روز اخیر</option></select>
            </label>
            <label>از تاریخ شمسی<input id="reportFrom" data-jdp data-jdp-only-date dir="ltr" placeholder="۱۴۰۵/۰۹/۰۱" inputmode="numeric" maxlength="10"></label>
            <label>تا تاریخ شمسی<input id="reportTo" data-jdp data-jdp-only-date dir="ltr" placeholder="۱۴۰۵/۰۹/۳۰" inputmode="numeric" maxlength="10"></label>
            <button id="applyReport" class="sd-primary">نمایش گزارش</button><small id="reportHint"></small>
        </form>
        <div class="sd-reports">
            <div class="sd-box sd-pad"><h2>نتیجهٔ تماس‌ها</h2><div id="callChart"></div></div>
            <div class="sd-box sd-pad"><h2>دلایل خرید نکردن</h2><div id="reasonChart"></div></div>
            <div class="sd-box sd-pad">
                <h2>رضایت مشتریان خریدار</h2>
                <div class="sd-donut" id="donut"><div><strong id="avg">—</strong><small>میانگین از ۵</small></div></div>
                <p id="scoreCaption"></p>
            </div>
            <div class="sd-box sd-pad">
                <h2>تماس‌ها و نظرسنجی‌ها</h2><div id="funnel"></div>
                <small>نظرسنجی‌ها شامل سوابق منتقل‌شده از سامانهٔ قبلی هم هستند.</small>
            </div>
        </div>
    </section>
    <div id="toast" role="status" hidden></div>
</div>
@endsection

@push('scripts')
    <script src="{{ asset('js/customer-survey-desk.js') }}?v={{ filemtime(public_path('js/customer-survey-desk.js')) }}" defer></script>
@endpush
