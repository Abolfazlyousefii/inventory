@if($kind === 'report' && $reportMissing)
    @php
        $missingPeople = $reportMissing['missing'];
        $missingCount = $missingPeople->count();
    @endphp
    <section @class(['hr-missing', 'hr-missing-clear' => $missingCount === 0]) data-hr-report-missing aria-labelledby="hrMissingTitle">
        <div class="hr-missing-top">
            <h2 id="hrMissingTitle">گزارش‌های ارسال‌نشده روز قبل</h2>
            <span class="hr-missing-count">{{ $missingCount }} نفر</span>
        </div>
        @if($missingCount === 0)
            <p class="hr-missing-complete">
                @if($reportMissing['total'] === 0 || $reportMissing['on_leave']->count() === $reportMissing['total'])
                    هیچ‌یک از پرسنل روز قبل موظف به ارسال گزارش نبوده‌اند.
                @else
                    همه پرسنل موظف، گزارش روز قبل را ارسال کرده‌اند.
                @endif
            </p>
        @else
            <ul class="hr-missing-names" aria-label="گزارش‌های ارسال‌نشده">
                @foreach($missingPeople->take(2) as $person)
                    <li>{{ $person['name'] }}</li>
                @endforeach
            </ul>
            @if($missingCount > 2)
                <details class="hr-missing-details">
                    <summary><span class="hr-missing-show">مشاهده همه ({{ $missingCount }} نفر)</span><span class="hr-missing-hide">بستن فهرست</span></summary>
                    <ul class="hr-missing-names" aria-label="ادامه فهرست گزارش‌های ارسال‌نشده">
                        @foreach($missingPeople->slice(2) as $person)
                            <li>{{ $person['name'] }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif
    </section>
@endif
