@php
    $canChangeChannel = auth()->user()?->hasPermission('products.change_status');
    $managed = $product?->isManagedBundle();
    $channels = \App\Support\BundlePublication::CHANNELS;
    $savedChannel = !$product ? 'erp' : (!$managed ? '' : (!$product->bundle_site_auto_publish ? 'erp'
        : (($product->bundle_erp_sales_enabled ?? true) ? 'both' : 'site')));
    $start = $managed ? $product->bundlePublicationTime()?->setTimezone(\App\Support\BundlePublication::TIMEZONE) : null;
    $mode = $start ? 'scheduled' : (in_array($savedChannel, ['both', 'site']) ? 'immediate' : '');
    $nowTehran = now(\App\Support\BundlePublication::TIMEZONE);
    $today = array_map('intval', explode('/', \App\Support\JalaliDate::date($nowTehran)));
    $oldText = static fn ($field, $default) => is_string(old($field, $default)) ? old($field, $default) : '';
    if ($managed) {
        try {
            $synced = app(\App\Services\Sync\SyncProductsToSite::class)
                ->bundlePublicationMatches($product, $bundleVariant, $automaticAvailable);
        } catch (\Throwable) {
            $synced = false;
        }
    }
@endphp
<section class="rounded border p-3 mt-3" id="bundlePublication" aria-label="کانال فروش و انتشار">
    @if($managed)
        <p class="small mb-2">
            تنظیم فعلی · {{ $channels[$savedChannel] }}
            @if(!$product->is_sellable) · فروش متوقف است @endif
            @if($start)
                · شروع سایت <bdi dir="ltr">{{ \App\Support\SalesActivityFormat::dateTime($start) }}</bdi> به وقت تهران
            @elseif($product->bundle_site_auto_publish)
                · انتشار فوری
            @endif
            <span class="badge {{ $synced ? 'bg-success' : 'bg-warning text-dark' }}">
                {{ $synced ? 'همگام با سایت' : 'در انتظار همگام‌سازی سایت' }}
            </span>
        </p>
    @elseif($product)
        <p class="small text-muted">انتشار این بسته قدیمی در اختیار سایت است. با انتخاب و ذخیره کانال، کنترل آن به ERP منتقل می‌شود.</p>
    @endif
    @if($canChangeChannel)
        @if($product)
            <form method="POST" action="{{ route('products.bundle.site-publication', $product) }}">
                @csrf
        @endif
        <div class="row g-2">
            <label class="col-md-3">کانال فروش
                <select class="form-select mt-1" name="bundle_channel" required>
                    @if($product && !$managed)<option value="">انتخاب کانال</option>@endif
                    @foreach($channels as $key => $label)
                        <option value="{{ $key }}" @selected(old('bundle_channel', $savedChannel) === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="col-md-3" hidden>شروع انتشار سایت
                <select class="form-select mt-1" name="bundle_publish_mode" required disabled>
                    <option value="">انتخاب زمان انتشار</option>
                    <option value="immediate" @selected(old('bundle_publish_mode', $mode) === 'immediate')>انتشار فوری</option>
                    <option value="scheduled" @selected(old('bundle_publish_mode', $mode) === 'scheduled')>تاریخ و ساعت انتشار</option>
                </select>
            </label>
            <label class="col-md-3" hidden>تاریخ شمسی
                <input class="form-control mt-1" name="bundle_publish_date" type="text" data-jdp-only-date dir="ltr"
                       autocomplete="off" placeholder="۱۴۰۵/۰۹/۲۹" maxlength="10" required disabled
                       value="{{ $oldText('bundle_publish_date', $start ? \App\Support\SalesActivityFormat::date($start) : '') }}">
            </label>
            <label class="col-md-3" hidden>ساعت تهران (۲۴ ساعته)
                <input class="form-control mt-1" name="bundle_publish_time" type="text" data-jdp-only-time dir="ltr"
                       autocomplete="off" placeholder="۲۱:۰۰" maxlength="5" required disabled
                       value="{{ $oldText('bundle_publish_time', $start ? \App\Support\SalesActivityFormat::fa($start->format('H:i')) : '') }}">
            </label>
        </div>
        <div class="form-text" data-channel-summary aria-live="polite"></div>
        @if($product)
                <button class="btn btn-primary btn-sm mt-2" type="submit">ذخیره کانال و زمان انتشار</button>
            </form>
        @endif
        <script>
        document.addEventListener('DOMContentLoaded', () => {
            const panel = document.getElementById('bundlePublication');
            const channel = panel.querySelector('[name="bundle_channel"]');
            const mode = panel.querySelector('[name="bundle_publish_mode"]');
            const [date, time] = panel.querySelectorAll('input[type="text"]');
            const enabled = document.getElementById('isSellable');
            const fa = text => RialInput.raw(text).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
            function update() {
                const site = ['site','both'].includes(channel.value);
                for (const field of [mode, date, time]) {
                    field.closest('label').hidden = field.disabled = !site || (field !== mode && mode.value !== 'scheduled');
                }
                const summary = [channel.selectedOptions[0].textContent];
                if (site) summary.push(mode.value === 'scheduled'
                    ? (fa(date.value) || 'تاریخ') + ' ساعت ' + (fa(time.value) || 'ساعت') + ' به وقت تهران'
                    : mode.selectedOptions[0].textContent);
                if (enabled && !enabled.checked) summary.push('فروش متوقف است و تنظیمات حفظ می‌شود');
                panel.querySelector('[data-channel-summary]').textContent = summary.join(' · ');
            }
            for (const field of [date, time]) {
                // The bundled picker parses ASCII. Only convert digits, never construct a browser date.
                field.addEventListener('focus', () => {
                    if (!window.jalaliDatepicker) return;
                    const [year, month, day] = @json($today);
                    jalaliDatepicker.updateOptions({today:{year,month,day}, hasSecond:false, persianDigits:true,
                        initTime:{hour:{{ $nowTehran->hour }},minute:{{ $nowTehran->minute }},second:0},
                        autoReadOnlyInput:false, showCloseBtn:true});
                    field.value = RialInput.raw(field.value);
                    jalaliDatepicker.show(field);
                    field.value = fa(field.value);
                });
                field.addEventListener('jdp:change', () => queueMicrotask(() => {field.value = fa(field.value); update();}));
                field.addEventListener('blur', () => {field.value = fa(field.value);});
                field.value = fa(field.value);
            }
            panel.addEventListener('input', update);
            panel.addEventListener('change', update);
            enabled?.addEventListener('change', update);
            update();
        });
        </script>
    @elseif(!$product)
        <div class="small">فروش فقط در ERP فعال می‌شود. برای انتشار سایت، مجوز تغییر وضعیت کالا لازم است.</div>
    @endif
</section>
