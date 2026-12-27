<dialog class="sw-history" id="{{ $dialogId }}" aria-labelledby="{{ $dialogId }}-title">
    <header class="sw-bar">
        <h3 id="{{ $dialogId }}-title">تاریخچهٔ پیش‌فاکتور <bdi>{{ $fa($order->uuid) }}</bdi></h3>
        <button type="button" class="sw-link" data-history-close @if($dialogId === 'sw-history') id="sw-close-history" @endif>بستن</button>
    </header>
    <div class="sw-history-body">
        @forelse($history as $event)
            <article>
                <div class="sw-check-title"><h4>{{ $fa($event['action'] ?? 'ثبت تغییر') }}</h4><bdi dir="ltr">{{ $fa($event['at'] ?? '—') }}</bdi></div>
                <strong>{{ $fa($event['actor'] ?? 'سیستم') }}</strong>
                <p>{{ $fa($event['note'] ?? '') }}</p>
                @if(filled($event['changes'] ?? null))<small>{{ $fa($event['changes']) }}</small>@endif
            </article>
        @empty
            <p>هنوز تصمیمی برای این پیش‌فاکتور ثبت نشده است.</p>
        @endforelse
    </div>
</dialog>
