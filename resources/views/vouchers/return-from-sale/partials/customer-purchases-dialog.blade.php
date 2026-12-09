@unless($document)
<link rel="stylesheet" href="{{ asset('css/customer-purchase-return.css') }}?v=1">
<dialog id="customerPurchasesDialog" class="cpr" aria-labelledby="cprTitle" data-url="{{ url('/sales-return-purchases') }}" data-categories="{{ route('vouchers.return-from-sale.categories.index') }}" data-warehouses="{{ $warehouses->map(fn($w)=>['id'=>$w->id,'name'=>$w->name,'type'=>$w->type])->toJson() }}">
 <div class="cpr-layout"><header class="cpr-head"><div><small id="cprCustomer"></small><h2 id="cprTitle">انتخاب از خریدهای مشتری</h2><p>کالا و تعداد برگشتی را انتخاب کنید؛ فاکتور مرجع خودکار مشخص می‌شود.</p></div><button type="button" id="cprClose" aria-label="بستن">×</button></header>
 <div class="cpr-filters" id="cprFilters"><label>جستجوی زنده<input type="search" id="cprSearch" placeholder="نام، مدل، کد یا بارکد"></label><label>دسته‌بندی<select id="cprCategory"><option value="">همهٔ دسته‌ها</option></select></label><label>زیر‌دسته‌بندی<select id="cprSubcategory"><option value="">همهٔ زیر‌دسته‌ها</option></select></label></div>
 <div id="cprMessage" class="cpr-message" role="status" aria-live="polite"></div><div class="cpr-scroll" id="cprResults"></div>
 <footer class="cpr-foot"><div><strong id="cprCount">۰ قلم</strong><small id="cprAmount"></small></div><div class="cpr-actions"><button type="button" id="cprBack" hidden>بازگشت به انتخاب</button><button type="button" id="cprPreview" class="cpr-primary" disabled>بررسی اقلام انتخاب‌شده</button><button type="button" id="cprDraft" hidden>ذخیره پیش‌نویس</button><button type="button" id="cprSave" class="cpr-primary" hidden>ثبت نهایی برگشت</button></div></footer></div>
</dialog><script src="{{ asset('js/customer-purchase-return.js') }}?v=20261205b" defer></script>
@endunless
