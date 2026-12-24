@php
    $picked = array_map('strval', (array) $selected);
    $collapsed = (bool) ($collapsed ?? false);
    $hasRecipientErrors = $errors->has($name) || $errors->has($name.'.*');
    $shouldOpen = $collapsed
        ? $hasRecipientErrors
        : ($name !== 'cc' || count($picked) || $hasRecipientErrors);
@endphp
<details class="co-picker" data-co-picker @if($shouldOpen) open @endif>
    <summary>
        <span class="co-picker-symbol">@include('correspondence.icon',['icon'=>$name === 'cc' ? 'copy' : 'person'])</span>
        <span class="co-picker-summary"><strong>{{ $label }}</strong><small>{{ $name === 'cc' ? 'دریافت‌کنندگان رونوشت نامه' : 'افرادی که نامه برای آن‌ها ارسال می‌شود' }}</small></span>
        <small class="co-muted" data-co-count aria-live="polite">{{ count($picked) }} نفر انتخاب شده</small>
    </summary>
    <div class="co-picker-inner">
    <div class="co-picker-tools">
        <input type="search" class="co-input" data-co-person-search aria-label="جست‌وجو در {{ $label }}" placeholder="نام، واحد یا سمت…">
        <button type="button" class="co-button co-small" data-co-select-all>انتخاب نتایج</button>
        <button type="button" class="co-button co-small" data-co-clear>لغو انتخاب</button>
    </div>
    <div class="co-people" data-co-people>
        @forelse($people as $person)
            <label class="co-person" data-co-person>
                <input type="checkbox" name="{{ $name }}[]" value="{{ $person->id }}" @checked(in_array((string)$person->id,$picked,true))>
                <span><strong>{{ $person->name }}</strong><small>{{ implode(' · ', array_filter([$person->department,$person->position])) }}</small></span>
            </label>
        @empty
            <p class="co-muted">همکار مجاز دیگری بر اساس چارت سازمانی پیدا نشد.</p>
        @endforelse
    </div>
    </div>
</details>
