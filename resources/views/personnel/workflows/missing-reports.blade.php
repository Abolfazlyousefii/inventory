@if($kind==='report' && $reportMissing)
<section class="hr-missing" data-hr-report-missing aria-labelledby="hrMissingTitle">
    <div class="hr-missing-top">
        <div class="hr-missing-heading"><span class="hr-missing-icon" aria-hidden="true">@include('personnel.workflows.icon',['name'=>'team'])</span><div>
            <h2 id="hrMissingTitle">گزارش‌های ارسال‌نشده @if($reportMissing['date']->isYesterday()) روز قبل @endif <span class="hr-missing-count">{{ $reportMissing['missing']->count() }} نفر</span></h2>
            <p>{{ \App\Services\Personnel\PersonnelDates::display($reportMissing['date']) }} · تمام زیرمجموعه‌های شما تا آخرین سطح</p>
        </div></div>
        <form method="get" action="{{ route('personnel.reports.index') }}" data-hr-missing-form class="hr-missing-date">
            @foreach(request()->except(['report_day','page']) as $key=>$value)@if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif @endforeach
            <label for="hrMissingDate">تاریخ بررسی</label><div class="hr-date-field"><input id="hrMissingDate" name="report_day" value="{{ \App\Services\Personnel\PersonnelDates::display($reportMissing['date']) }}" data-hr-date dir="ltr" maxlength="10" required><button type="button" data-hr-calendar aria-label="انتخاب تاریخ بررسی">@include('personnel.workflows.icon',['name'=>'calendar'])</button></div>
            <button type="submit" class="hr-button hr-secondary hr-small">بررسی</button>
        </form>
    </div>
    @if($reportMissing['missing']->isEmpty())<p class="hr-missing-complete">گزارش ارسال‌نشده‌ای برای این تاریخ باقی نمانده است.</p>
    @else
    <div class="hr-missing-preview">@foreach($reportMissing['missing']->take(4) as $person)<span>{{ $person['name'] }}</span>@endforeach @if($reportMissing['missing']->count()>4)<span class="hr-missing-more">و {{ $reportMissing['missing']->count()-4 }} نفر دیگر</span>@endif</div>
    <details class="hr-missing-details"><summary>مشاهده فهرست به تفکیک مسئول مستقیم</summary><div class="hr-missing-groups">
        @foreach($reportMissing['groups'] as $manager=>$people)<div class="hr-missing-group"><h3>زیرمجموعه {{ $manager }} <span>{{ $people->count() }} نفر</span></h3><ul>@foreach($people as $person)<li><span>{{ $person['name'] }}</span>@if($person['department'])<small>{{ $person['department'] }}</small>@endif</li>@endforeach</ul></div>@endforeach
    </div></details>
    @endif
    <div class="hr-missing-foot"><span>{{ $reportMissing['submitted_count'] }} نفر ارسال کرده‌اند</span>@if($reportMissing['on_leave']->isNotEmpty())<details><summary>{{ $reportMissing['on_leave']->count() }} نفر مرخصی روزانه تأییدشده</summary><p>{{ $reportMissing['on_leave']->pluck('name')->join('، ') }}</p></details>@endif<span>پیش‌نویس، ارسال‌شده محسوب نمی‌شود.</span></div>
</section>
@endif
