<div class="cf-panel">
    <div class="cf-heading">
        <div><h2>شمارش در جریان است</h2><p>{{ $scopeLabel }}</p></div>
        <button type="button" class="cf-button cf-danger" id="cf-end-open">پایان انبارگردانی</button>
    </div>
    <dl class="cf-metadata">
        <div><dt>مسئول شروع</dt><dd>{{ $changedBy ?? '—' }}</dd></div>
        <div><dt>زمان شروع</dt><dd>{{ \Morilog\Jalali\Jalalian::fromDateTime($state->updated_at)->format('Y/m/d H:i') }}</dd></div>
        @if($affectedCount)
            <div><dt>محدوده در زمان شروع</dt><dd>{{ $fa($affectedCount) }} کالا و بسته</dd></div>
        @endif
    </dl>
    @if($affectedProducts->isNotEmpty())
        <details class="cf-detail"><summary>کالاها و بسته‌های درگیر</summary>
            <ul class="cf-scope-items">
                @foreach($affectedProducts as $product)
                    <li>{{ $product->name }} @if($product->code)<bdi>{{ $product->code }}</bdi>@endif</li>
                @endforeach
            </ul>
            @if($affectedCount > $affectedProducts->count())<p>نمایش {{ $fa($affectedProducts->count()) }} مورد اول</p>@endif
        </details>
    @endif
    <details class="cf-detail">
        <summary>عملیات در زمان شمارش</summary>
        <div class="cf-table-wrap">
            <table class="cf-table">
                <thead><tr><th scope="col">عملیات</th><th scope="col">در محدودهٔ شمارش</th><th scope="col">خارج از محدوده</th></tr></thead>
                <tbody>
                    <tr><th scope="row">رزرو جدید، تأیید مالی و ورود و خروج انبار مرکزی</th><td>متوقف</td><td>روال عادی</td></tr>
                    <tr><th scope="row">جمع‌آوری فاکتور</th><td>متوقف</td><td>روال عادی</td></tr>
                    <tr><th scope="row">ثبت ارسال فاکتور از انبار مرکزی</th><td>متوقف</td><td>روال عادی</td></tr>
                    <tr><th scope="row">ثبت پیش‌نویس بدون رزرو و سند شمارش</th><td colspan="2">طبق مجوز کاربر</td></tr>
                </tbody>
            </table>
        </div>
        <p>محدودیت با پایان انبارگردانی برداشته می‌شود.</p>
    </details>
</div>
<dialog id="cf-end-dialog" class="cf-dialog" aria-labelledby="cf-end-title">
    <h2 id="cf-end-title">انبارگردانی پایان یابد؟</h2>
    <p>محدوده دوباره باز می‌شود. رزروهای آزادشده نیاز به بررسی و ثبت مجدد دارند.</p>
    <div class="cf-actions">
        <form method="dialog"><button class="cf-button cf-quiet" autofocus>انصراف</button></form>
        <form method="POST" action="{{ route('inventory-count-freeze.update') }}">
            @csrf
            <input type="hidden" name="version" value="{{ $state->version }}">
            <input type="hidden" name="enabled" value="0">
            <button class="cf-button cf-danger">پایان و بازکردن محدوده</button>
        </form>
    </div>
</dialog>
