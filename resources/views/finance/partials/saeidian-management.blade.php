<details class="scq-panel scq-export"><summary>چاپ و خروجی بازه‌ای <small>CSV قابل بازکردن در اکسل</small></summary>
<form method="get" action="{{ route('finance.saeidian-cheques.export') }}" class="scq-form-grid">
<label>از تاریخ شمسی<input name="from" data-cheque-date readonly required dir="ltr" value="{{ $start->format('Y/m/d') }}"></label>
<label>تا تاریخ شمسی<input name="to" data-cheque-date readonly required dir="ltr" value="{{ $end->subDays(1)->format('Y/m/d') }}"></label>
<label>نوع<select name="kind"><option value="">همه موارد</option><option value="issued">چک صادره</option><option value="deposit">چک مشتری</option><option value="promise">تعهد</option></select></label>
<label>وضعیت<select name="status"><option value="">همه وضعیت‌ها</option><option value="active">باز</option><option value="settled">پرداخت / وصول / انجام‌شده</option><option value="bounced">برگشتی</option><option value="cancelled">لغوشده</option></select></label>
<div class="scq-full scq-actions"><button class="btn btn-primary" name="format" value="print" formtarget="_blank">چاپ / PDF</button><button class="btn btn-outline-primary" name="format" value="csv">خروجی اکسل (CSV)</button></div>
</form></details>
<dialog id="entryManageDialog" data-manage-base="{{ url('/finance/saeidian-cheques') }}" aria-labelledby="entryManageTitle">
<header class="scq-modal-head"><h5 id="entryManageTitle">مدیریت مورد</h5><button type="button" class="btn btn-outline-secondary" data-close="entryManageDialog">بستن</button></header>
<div class="scq-modal-body"><p id="entryManageCaption" class="scq-note"></p>
<form id="entryEditForm" method="post" hidden>@csrf @method('PUT')<input type="hidden" name="expected_version">
<div class="scq-form-grid">
<label data-edit-core>طرف حساب<input name="party" maxlength="255" required></label><label data-edit-core>مبلغ (ریال)<input name="amount" type="text" inputmode="numeric" dir="ltr" data-cheque-money required></label>
<label data-edit-core>موعد شمسی<input name="effective_date" data-cheque-date readonly required dir="ltr"></label>
<label data-edit-number>شماره چک<input name="cheque_number" maxlength="255" required></label>
<label data-edit-category>دسته تعهد<select name="category"><option value="supplier">تأمین‌کننده</option><option value="customer">مشتری</option><option value="salary">حقوق</option><option value="insurance">بیمه</option><option value="investor">سرمایه‌گذار</option><option value="construction">ساخت و ساز</option><option value="other">سایر</option></select></label>
<label class="scq-full">توضیحات<textarea name="notes" rows="2" maxlength="2000"></textarea></label>
<label class="scq-full">دلیل اصلاح<input name="reason" required minlength="3" maxlength="2000" placeholder="مثلاً اصلاح مبلغ ثبت‌شده"></label>
</div><p class="scq-note">اصلاح با نام شما و مقدار قبل و بعد در سابقه ثبت می‌شود.</p><button class="btn btn-primary">ذخیره اصلاح</button></form>
<form id="entryStatusForm" method="post" hidden>@csrf @method('PATCH')<input type="hidden" name="expected_version"><input type="hidden" name="expected_status">
<div class="scq-form-grid"><label class="scq-full">وضعیت جدید<select name="status" required></select></label>
<label class="scq-full">دلیل / مرجع پیگیری<input name="reason" required minlength="3" maxlength="2000" placeholder="شماره پیگیری یا علت تغییر"></label></div>
<p class="scq-note">فقط وضعیت این تقویم ثبت می‌شود؛ چک اصلی، حساب مشتری و بانک تغییر نمی‌کنند. پس از انجام یا لغو، این مورد قفل می‌شود.</p><button class="btn btn-success" id="entryStatusSubmit">ثبت وضعیت</button></form>
<div id="entryHistory" hidden role="status" aria-live="polite"></div>
</div></dialog>
