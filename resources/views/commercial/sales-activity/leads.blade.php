@php
    $today = $date(today());
    $leadList = route($pageRoute, ['tab' => 'leads']);
    $leadLabels = ['new' => ['جدید', 'open'], 'assigned' => ['واگذارشده', 'pending'], 'done' => ['انجام‌شده', 'done']];
@endphp
<section class="sf-panel sf-leads" aria-label="فرصت‌های فروش">
    @if(isset($filters['lead']))
        <div class="sf-lead-heading">
            <strong>ارجاع از میز کار</strong>
            <a data-sf-nav href="{{ $leadList }}">همهٔ فرصت‌ها</a>
        </div>
    @else
        @forelse($daily as $report)
            <details class="sf-lead-day">
                <summary>
                    <span class="sf-lead-main">
                        <strong>تماس‌های امروز {{ $report['name'] }}</strong>
                        <small>برنامهٔ امروز {{ $num($report['completed']) }} از {{ $num($report['target']) }} نفر
                            · {{ $num($report['interested']) }} علاقه‌مند
                            · {{ $num($report['leads']) }} فرصت فروش</small>
                    </span>
                    <span class="sf-lead-toggle">گزارش روز</span>
                </summary>
                <div class="sf-lead-breakdown">
                    <strong>{{ $num($report['total']) }} تماس</strong>
                    @foreach($report['outcomes'] as $label => $count)
                        @if($count)<span>{{ $label }} <b>{{ $num($count) }}</b></span>@endif
                    @endforeach
                </div>
                @if(count($report['calls']))
                    <ol class="sf-lead-calls" aria-label="ریز تماس‌های امروز {{ $report['name'] }}">
                        @foreach($report['calls'] as $call)
                            <li>
                                <bdi dir="ltr">{{ $fa($call['time']) }}</bdi>
                                <span><strong>{{ $call['name'] }}</strong> · {{ $call['result'] }}
                                    @if(filled($call['note']))<small>{{ $fa($call['note']) }}</small>@endif
                                </span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </details>
        @empty
            <p class="sf-lead-heading sf-muted">امروز هنوز تماسی ثبت نشده است.</p>
        @endforelse
    @endif

    @forelse($leads as $lead)
        @php
            $new = $lead['status'] === 'new';
            $closedByManager = !empty($lead['closed_by_manager']);
            $rescheduled = $lead['status'] === 'assigned' && !empty($lead['rescheduled']);
            [$label, $tone] = $lead['overdue'] ? ['عقب‌افتاده', 'overdue'] : $leadLabels[$lead['status']];
            if ($closedByManager) $label = 'بسته‌شده توسط مدیر';
            elseif ($rescheduled && !$lead['overdue']) $label = 'تماس مجدد';
        @endphp
        <details class="sf-lead" id="sf-lead-{{ $lead['id'] }}" @if(isset($filters['lead'])) open @endif>
            <summary>
                <span class="sf-lead-main">
                    <strong>{{ $lead['name'] }}</strong>
                    @if(!empty($lead['demo']))<span class="sf-badge sf-lead-demo">دمو</span>@endif
                    <small>{{ \Illuminate\Support\Str::limit($fa($lead['summary']), 105) }}</small>
                </span>
                @unless($new)
                    <span class="sf-lead-assignee">
                        {{ $lead['recipient'] }}
                        @if(!$closedByManager && filled($lead['due']))
                            <small>{{ $rescheduled ? 'تماس بعدی' : 'مهلت' }} <bdi dir="ltr">{{ $fa($lead['due']) }}</bdi></small>
                        @endif
                    </span>
                @endunless
                <span class="sf-badge {{ $tone }}">{{ $label }}</span>
                <span class="sf-lead-toggle">{{ $new ? 'بررسی' : ($lead['status'] === 'done' ? 'نتیجه' : 'پیگیری') }}</span>
            </summary>
            <div class="sf-lead-content">
                <div class="sf-lead-meta">
                    @if(filled($lead['phone']))
                        <a href="tel:{{ \App\Support\PhoneNormalizer::normalize($lead['phone']) }}"><bdi dir="ltr">{{ $fa($lead['phone']) }}</bdi></a>
                    @endif
                    <small>ثبت {{ $lead['originator'] }} · <bdi dir="ltr">{{ $fa($lead['created']) }}</bdi></small>
                </div>
                <p>{{ $fa($lead['summary']) }}</p>
                @if($new)
                    @if($sellers->isNotEmpty())
                        <form class="sf-form sf-lead-assign" data-cf-form method="post" action="{{ route('commercial.satisfaction.leads.assign', ['referral' => $lead['id']]) }}">
                            @csrf
                            <label>مسئول پیگیری
                                <select name="seller_id" required>
                                    <option value="">انتخاب فروشنده</option>
                                    @foreach($sellers as $seller)
                                        <option value="{{ $seller->id }}" @selected((int)$seller->id === (int)$lead['owner_id'])>
                                            {{ $seller->name }}{{ (int)$seller->id === (int)$lead['owner_id'] ? ' · فروشندهٔ مشتری' : '' }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label>مهلت پیگیری
                                <input name="due_date" type="text" required value="{{ $today }}" data-jdp data-jdp-only-date data-jdp-min-date="today" dir="ltr" inputmode="numeric" autocomplete="off" maxlength="10">
                            </label>
                            <button class="sf-button sf-primary" type="submit">واگذاری به فروشنده</button>
                            <p data-cf-message class="sf-message" role="status" aria-live="polite"></p>
                        </form>
                    @else
                        <p class="sf-warning">فروشندهٔ فعالی برای واگذاری در دسترس نیست.</p>
                    @endif
                    <details class="sf-lead-more sf-lead-close">
                        <summary>بستن بدون واگذاری</summary>
                        <form class="sf-form" data-cf-form method="post" action="{{ route('commercial.satisfaction.leads.close', ['referral' => $lead['id']]) }}">
                            @csrf
                            <label>دلیل بستن فرصت
                                <textarea name="result" required maxlength="1500" rows="2" placeholder="نتیجهٔ بررسی را بنویسید"></textarea>
                            </label>
                            <button class="sf-button" type="submit">ثبت دلیل و بستن فرصت</button>
                            <p data-cf-message class="sf-message" role="status" aria-live="polite"></p>
                        </form>
                    </details>
                @elseif($lead['status'] === 'done')
                    <div class="sf-lead-result"><strong>{{ $closedByManager ? 'دلیل بستن فرصت' : 'نتیجهٔ پیگیری' }}</strong><p>{{ $fa($lead['result']) }}</p></div>
                @else
                    <p class="sf-muted">در انتظار ثبت نتیجه از طرف {{ $lead['recipient'] }}</p>
                @endif
                @if(!empty($lead['history']))
                    <details class="sf-lead-more">
                        <summary>سوابق پیگیری ({{ $num(count($lead['history'])) }})</summary>
                        <ol class="sf-lead-history">
                            @foreach($lead['history'] as $entry)
                                <li>
                                    <small><bdi dir="ltr">{{ $fa($entry['date']) }}</bdi>
                                        @if(filled($entry['due'])) · تماس بعدی <bdi dir="ltr">{{ $fa($entry['due']) }}</bdi>@endif
                                    </small>
                                    <p>{{ $fa($entry['note']) }}</p>
                                </li>
                            @endforeach
                        </ol>
                    </details>
                @endif
            </div>
        </details>
    @empty
        <p class="sf-empty">{{ isset($filters['lead']) ? 'این ارجاع در دسترس نیست.' : 'فرصتی برای نمایش وجود ندارد.' }}</p>
    @endforelse
    @if($leads->hasPages())
        <nav class="sf-pagination" aria-label="صفحه‌های فرصت فروش">
            @if(!$leads->onFirstPage())<a data-sf-nav href="{{ $url(['page' => $leads->currentPage()-1]) }}">قبلی</a>@endif
            <span>صفحهٔ {{ $num($leads->currentPage()) }} از {{ $num($leads->lastPage()) }}</span>
            @if($leads->hasMorePages())<a data-sf-nav href="{{ $url(['page' => $leads->currentPage()+1]) }}">بعدی</a>@endif
        </nav>
    @endif
</section>
