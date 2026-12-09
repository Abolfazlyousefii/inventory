{{-- Shared receipt presentation; no database calls in this view. --}}
@php
    $receipts = $letter->getRelation('readReceipts');
    $total = $receipts->count();
    $opened = $receipts->whereNotNull('opened_at')->count();
    $state = !$total ? 'empty' : ($opened === 0 ? 'none' : ($opened === $total ? 'all' : 'some'));
    $symbol = $state === 'all' ? 'check-double' : ($state === 'some' ? 'check' : 'near');
    $fa = fn ($value) => strtr((string) $value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $countLabel = $fa($opened).' از '.$fa($total).' نفر';
@endphp
@if($expanded)
    <section class="co-receipt-panel co-no-print" aria-labelledby="co-receipt-title" data-read-receipts data-opened="{{ $opened }}" data-total="{{ $total }}">
        <div class="co-receipt-heading">
            <div><h3 id="co-receipt-title">وضعیت مشاهده نامه</h3><p>{{ $total ? $countLabel.' نامه را مشاهده کرده‌اند' : 'گیرنده‌ای ثبت نشده است.' }}</p></div>
            <span @class(['co-receipt-symbol','co-receipt-'.$state])>@include('correspondence.icon',['icon'=>$symbol])</span>
        </div>
        @if($total)
            <progress class="co-receipt-progress" value="{{ $opened }}" max="{{ $total }}" aria-label="{{ $countLabel }} نامه را مشاهده کرده‌اند">{{ $countLabel }}</progress>
            <ul class="co-receipt-list" tabindex="0" aria-label="گیرندگان و زمان مشاهده نامه">
                @foreach($receipts->sortBy(fn($receipt)=>match($receipt->kind) { 'to'=>0, 'cc'=>1, default=>2 }) as $receipt)
                    <li class="co-receipt-person" data-recipient="{{ $receipt->user_id }}" data-recipient-kind="{{ $receipt->kind }}">
                        <span class="co-receipt-avatar">@include('correspondence.icon',['icon'=>'person'])</span>
                        <div class="co-receipt-name"><strong>{{ $receipt->user?->name ?? 'کاربر' }}</strong><small>{{ match($receipt->kind) { 'to'=>'گیرنده اصلی', 'cc'=>'رونوشت', default=>'ارجاع‌شده' } }}</small></div>
                        <div @class(['co-receipt-person-status','co-receipt-all'=>$receipt->opened_at,'co-receipt-none'=>!$receipt->opened_at])>
                            <span>@include('correspondence.icon',['icon'=>$receipt->opened_at?'check-double':'near']) {{ $receipt->opened_at ? 'مشاهده کرده' : 'هنوز مشاهده نکرده' }}</span>
                            @if($receipt->opened_at)<small><bdi>{{ $fa(\App\Support\JalaliDate::dateTime($receipt->opened_at)) }}</bdi></small>@endif
                        </div>
                    </li>
                @endforeach
            </ul>
            <p class="co-receipt-note">زمان اولین مشاهده گیرندگان اصلی، رونوشت و افراد ارجاع‌شده؛ مشاهده نامه به معنای انجام اقدام نیست.</p>
        @endif
    </section>
@else
    <span class="co-receipt-inline co-receipt-{{ $state }}" data-read-receipts data-opened="{{ $opened }}" data-total="{{ $total }}" title="{{ $total ? $countLabel.' نامه را مشاهده کرده‌اند' : 'بدون گیرنده' }}">
        @include('correspondence.icon',['icon'=>$symbol])
        <span>{{ match($state) { 'all'=>'مشاهده همه · '.$fa($total).' نفر', 'some'=>$countLabel.' مشاهده کرده‌اند', 'none'=>'مشاهده نشده · '.$fa($total).' نفر', default=>'بدون گیرنده' } }}</span>
    </span>
@endif
