@php
    $coEmojiPanelId = $panelId ?? 'co-emoji-panel';
    $coEmojiLabel = $emojiLabel ?? 'متن نامه';
    $coEmojis = [
        ['😊', 'لبخند خوشحال شادی خنده smile happy'],
        ['🙂', 'لبخند ساده آرام'],
        ['🙏', 'تشکر سپاس قدردانی خواهش thanks gratitude'],
        ['🤝', 'همکاری توافق همراهی دست دادن'],
        ['❤️', 'قلب محبت عشق علاقه'],
        ['👍', 'تایید موافق قبول پسندیده عالی like'],
        ['✨', 'درخشان ویژه جذاب'],
        ['🎉', 'تبریک جشن موفقیت شادی'],
        ['📌', 'سنجاق یادداشت مهم'],
        ['📎', 'پیوست فایل ضمیمه'],
        ['📝', 'یادداشت نوشتن متن'],
        ['📄', 'سند نامه مدرک'],
        ['📅', 'تقویم تاریخ برنامه'],
        ['⏰', 'ساعت زمان مهلت یادآوری'],
        ['⚠️', 'هشدار اخطار توجه خطر'],
        ['✅', 'تایید انجام شد موفق تکمیل'],
        ['❌', 'رد لغو خطا ناموفق'],
        ['💡', 'ایده پیشنهاد راهکار'],
        ['📦', 'بسته کالا محصول'],
        ['🚚', 'ارسال حمل نقل پست'],
        ['💰', 'پول هزینه مالی پرداخت'],
        ['🔔', 'اعلان اطلاع رسانی'],
        ['📍', 'موقعیت محل نشانی'],
        ['🌹', 'گل احترام سپاس محبت'],
    ];
@endphp
<div class="co-emoji-control" data-co-emoji-picker>
    <button class="co-emoji-toggle" type="button" data-co-emoji-toggle aria-expanded="false" aria-controls="{{ $coEmojiPanelId }}" aria-haspopup="true">
        @include('correspondence.icon',['icon'=>'smile'])
        <span>افزودن ایموجی</span>
    </button>
    <div class="co-emoji-panel" id="{{ $coEmojiPanelId }}" data-co-emoji-panel hidden role="group" aria-label="انتخاب ایموجی برای {{ $coEmojiLabel }}">
        <div class="co-emoji-panel-head">
            <div>
                <strong>ایموجی‌های پرکاربرد</strong>
                <small>در محل نشانگر تایپ درج می‌شوند.</small>
            </div>
            <button class="co-emoji-close" type="button" data-co-emoji-close aria-label="بستن پنل ایموجی">×</button>
        </div>
        <input class="co-emoji-search" type="search" data-co-emoji-search placeholder="جست‌وجو؛ مثل تشکر، تأیید یا هشدار" aria-label="جست‌وجوی ایموجی" autocomplete="off" spellcheck="false">
        <div class="co-emoji-grid">
            @foreach($coEmojis as [$emoji, $keywords])
                <button class="co-emoji-option" type="button" data-co-emoji="{{ $emoji }}" data-co-emoji-keywords="{{ $keywords }}" aria-label="درج ایموجی {{ $emoji }}، {{ $keywords }}" title="{{ $emoji }}">{{ $emoji }}</button>
            @endforeach
        </div>
        <p class="co-emoji-empty" data-co-emoji-empty hidden>ایموجی متناسب با جست‌وجوی شما پیدا نشد.</p>
    </div>
</div>