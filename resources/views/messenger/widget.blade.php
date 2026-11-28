<div id="erp-messenger" data-sync="{{ route('messenger.sync', [], false) }}" data-people="{{ route('messenger.people', [], false) }}" data-send="{{ route('messenger.send', ['peer' => 0], false) }}" data-read="{{ route('messenger.read', ['peer' => 0], false) }}" dir="rtl">
    <button type="button" class="em-launch" data-em="launch" aria-label="پیام‌رسان" aria-expanded="false" aria-controls="em-panel">
        <svg width="25" height="25" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H4l2-4.5A8.5 8.5 0 1 1 21 11.5Z"/><path d="M8 10h9M8 14h6" stroke-linecap="round"/></svg>
        <span class="em-badge" data-em="badge" hidden></span>
    </button>
    <div class="em-backdrop" data-em="backdrop" hidden></div>
    <section id="em-panel" class="em-panel" data-em="panel" role="dialog" aria-labelledby="em-title" hidden>
        <header class="em-header">
            <button type="button" data-em="back" aria-label="بازگشت به گفتگوها" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h15m-6-6 6 6-6 6"/></svg></button>
            <span class="em-header-symbol" data-em="symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 1-8 8H4l2-4a8 8 0 1 1 14-4Z"/><path d="M9 10h6m-6 4h4"/></svg></span>
            <span class="em-avatar" data-em="avatar" hidden></span>
            <div class="em-heading"><strong id="em-title" data-em="title">پیام‌رسان</strong><small data-em="count" aria-live="polite"></small></div>
            <button type="button" data-em="new" aria-label="گفتگوی جدید" title="گفتگوی جدید" class="em-new"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
            <button type="button" data-em="close" aria-label="بستن پیام‌رسان" title="بستن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="em-feedback" data-em="feedback" role="status" hidden><span data-em="error"></span><button type="button" data-em="retry">تلاش مجدد</button></div>
        <div class="em-list-view" data-em="list-view">
            <div class="em-list-tools">
                <nav class="em-tabs" aria-label="بخش‌های پیام‌رسان">
                    <button type="button" data-em="tab-list" aria-pressed="true">گفتگوها</button>
                    <button type="button" data-em="tab-people" aria-pressed="false">کاربران INV</button>
                </nav>
                <label class="em-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg><input type="search" data-em="search" aria-label="جستجوی اشخاص و گفتگوها" placeholder="جستجوی اشخاص و گفتگوها" maxlength="100" autocomplete="off"></label>
            </div>
            <div class="em-scroll em-list" data-em="list" aria-live="polite"></div>
        </div>
        <div class="em-chat-view" data-em="chat-view" hidden>
            <div class="em-scroll em-messages" data-em="messages" tabindex="0" aria-label="تاریخچه گفتگو">
                <button type="button" data-em="older" hidden>پیام‌های قدیمی‌تر</button>
                <div data-em="message-list"></div>
            </div>
            <div class="em-send-error" data-em="send-error" role="alert" hidden></div>
            <div class="em-attachment-preview" data-em="attachment-preview" hidden>
                <img data-em="attachment-thumbnail" alt="پیش‌نمایش تصویر">
                <div><strong data-em="attachment-name"></strong><small>تصویر آماده ارسال</small></div>
                <button type="button" data-em="remove-image" aria-label="حذف تصویر" title="حذف تصویر">×</button>
            </div>
            <form class="em-compose" data-em="compose">
                <input type="file" data-em="image-input" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
                <button type="button" class="em-attach" data-em="attach" aria-label="افزودن تصویر" title="افزودن تصویر (حداکثر ۸ مگابایت)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m3 17 5-5 4 4 4-6 5 5"/></svg></button>
                <textarea data-em="body" aria-label="متن پیام" placeholder="پیام خود را بنویسید…" rows="2" maxlength="4000"></textarea>
                <button type="submit" data-em="send"><span data-em="send-label">ارسال</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 11 18-8-8 18-3-7-7-3Zm7 3L21 3"/></svg></button>
            </form>
        </div>
    </section>
</div>
