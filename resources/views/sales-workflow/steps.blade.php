<ol class="sw-stages" aria-label="مراحل فروش">
    @foreach(['ثبت پیش‌فاکتور', 'مدیر فروش', 'امور مالی', 'جمع‌آوری و ارسال'] as $i => $label)
        <li @class(['is-done' => $i < $current, 'is-current' => $i === $current]) @if($i === $current) aria-current="step" @endif>
            <span aria-hidden="true">@if($i < $current)<svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 8l3 3 7-7"/></svg>@else{{ ['۱','۲','۳','۴'][$i] }}@endif</span>
            {{ $label }}
        </li>
    @endforeach
</ol>
