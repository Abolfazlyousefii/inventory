@php
    $initialItems = app(\App\Services\ProductBundleService::class)->componentRows(collect(), (array) old('components', []));
@endphp
<link rel="stylesheet" href="{{ asset('css/bundle-management.css') }}?v=20261220">
<div class="col-12" dir="rtl">
  <div class="card-soft bundle-shell">
    <div class="section-head bundle-topbar">
      <div>
        <div class="section-title">نوع کالا</div>
        <div class="muted">همین‌جا مشخص کنید این کالا عادی است یا یک بسته چندمحصولی.</div>
      </div>
    </div>
    <div class="p-3 pt-0">
      <div class="bundle-helper-grid bundle-helper-grid-2">
        <label class="kit-choice bundle-choice-card">
          <input name="product_type" type="radio" value="regular" @checked(old('product_type','regular') === 'regular')>
          <span class="bundle-choice-copy">
            <strong>کالای عادی</strong>
            <small>بدون مراحل بسته‌سازی</small>
          </span>
        </label>
        <label class="kit-choice bundle-choice-card">
          <input name="product_type" type="radio" value="bundle" @checked(old('product_type') === 'bundle')>
          <span class="bundle-choice-copy">
            <strong>بسته ترکیبی</strong>
            <small>چند قطعه با یک قیمت نهایی</small>
          </span>
        </label>
      </div>
    </div>
  </div>
</div>
<fieldset class="col-12" id="bundleCreateSection" dir="rtl" style="display:none" disabled>
  <div class="card-soft bundle-shell">
    <div class="section-head bundle-topbar">
      <div>
        <div class="section-title">ساخت بسته ترکیبی</div>
        <div class="muted">۴ مرحله کوتاه برای ساخت، قیمت‌گذاری و تعیین سهمیه.</div>
      </div>
      <span class="chip">یک بسته = یک کالا در سبد خرید</span>
    </div>
    <div class="p-3 pt-0">
      <input type="hidden" id="bundleStep" name="bundle_step" value="{{ max(0, min(3, (int) old('bundle_step', 0))) }}">
      <input type="hidden" name="bundle_stock_mode" value="automatic">
      <input type="hidden" name="bundle_quantity_mode" value="shared">

      <nav class="kit-steps bundle-step-grid mb-3" aria-label="مراحل ایجاد بسته">
        <button type="button" class="btn btn-outline-primary btn-sm" data-kit-go="0"><span>۱</span> اطلاعات</button>
        <button type="button" class="btn btn-outline-primary btn-sm" data-kit-go="1"><span>۲</span> اقلام</button>
        <button type="button" class="btn btn-outline-primary btn-sm" data-kit-go="2"><span>۳</span> قیمت</button>
        <button type="button" class="btn btn-outline-primary btn-sm" data-kit-go="3"><span>۴</span> موجودی و انتشار</button>
      </nav>

      <div id="bundleStickySummary" class="kit-preview kit-sticky mb-3 small" role="status" aria-live="polite"></div>

      <div data-kit-step="0" class="kit-step bundle-stage-card">
        <div class="bundle-stage-head mb-2">
          <h5 class="mb-0">اطلاعات بسته</h5>
        </div>
        <div id="bundleBaseFieldsMount"></div>
        <div class="form-text">توقف کلی، فروش در هر دو کانال را می‌بندد و تنظیمات و زمان انتشار را نگه می‌دارد. کانال فروش را در مرحله آخر انتخاب کنید.</div>
      </div>

      <div data-kit-step="1" class="kit-step bundle-stage-card" hidden>
        @include('products.partials.bundle-items')
      </div>

      <div data-kit-step="2" class="kit-step bundle-stage-card" hidden>
        <div class="bundle-stage-head d-flex justify-content-between flex-wrap gap-2 align-items-start">
          <div>
            <h5 class="mb-1">قیمت‌گذاری و تخفیف بسته</h5>
            <p class="small text-muted mb-0">قیمت‌ها به‌صورت زنده محاسبه می‌شوند و قیمت نهایی برای سایت هم استفاده می‌شود.</p>
          </div>
        </div>
        <div class="bundle-summary-grid mb-3">
          <div class="bundle-mini-card accent"><small>قیمت عادی مجموع اقلام</small><strong id="bundleOriginalPrice" class="fs-5">۰</strong><span class="text-muted small">ریال</span></div>
          <div class="bundle-mini-card accent"><small>پس از تخفیف قطعات</small><strong id="bundleComponentNetPrice" class="fs-5">۰</strong><span class="text-muted small">ریال</span></div>
          <div class="bundle-mini-card accent success"><small>قیمت نهایی بسته</small><strong id="bundleFinalPrice" class="fs-4 text-success">۰</strong><span class="text-muted small">ریال</span><div class="text-muted small mt-1">صرفه‌جویی: <strong id="bundleSavings">۰</strong> <span id="bundlePercentPreview"></span></div></div>
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label fw-bold" for="bundleDiscountType">روش تعیین تخفیف کلی بسته</label>
            <select id="bundleDiscountType" class="form-select" name="bundle_discount_type">
              <option value="percent" @selected(old('bundle_discount_type','percent') === 'percent')>درصد تخفیف</option>
              <option value="final" @selected(old('bundle_discount_type') === 'final')>قیمت نهایی بسته</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label fw-semibold" for="bundleDiscountValue" id="bundleDiscountValueLabel">درصد تخفیف (۰ تا ۹۹)</label>
            <div class="input-group" dir="ltr"><input data-rial data-rial-kind-source="#bundleDiscountType" id="bundleDiscountValue" type="text" class="form-control" inputmode="numeric" autocomplete="off" value="{{ old('bundle_discount_value', 0) }}" aria-describedby="bundleDiscountHelp bundleDiscountCheck"><span class="input-group-text" id="bundleDiscountUnit">٪</span></div>
            <input type="hidden" name="bundle_discount_value" id="bundleDiscountValueRaw" value="{{ old('bundle_discount_value', 0) }}">
            <div id="bundleDiscountCheck" class="small mt-1" role="status" aria-live="polite"></div>
            <div id="bundleDiscountHelp" class="form-text">مقدار معتبر را وارد کنید؛ پیش‌نمایش بالا فوراً به‌روزرسانی می‌شود.</div>
          </div>
        </div>
        <input id="bundleSellPrice" type="hidden" name="sell_price" value="{{ old('sell_price') }}">
      </div>

      <div data-kit-step="3" class="kit-step bundle-stage-card" hidden>
        <div class="bundle-stage-head d-flex justify-content-between flex-wrap gap-2 align-items-start">
          <div>
            <h5 class="mb-1">موجودی و تأیید نهایی</h5>
            <p class="small text-muted mb-0">تعداد بسته قابل فروش را مشخص کنید و خلاصه نهایی را قبل از ثبت بررسی کنید.</p>
          </div>
        </div>
        <div class="bundle-helper-grid bundle-helper-grid-2 align-items-start">
          <div class="rounded border p-3" style="background:#f8fafc">
            <label for="bundleSharedQuantity" class="form-label fw-bold">تعداد بسته قابل عرضه</label>
            <input id="bundleSharedQuantity" class="form-control" style="max-width:220px" type="text" inputmode="numeric" pattern="[0-9۰-۹٠-٩]+" required name="bundle_shared_quantity" value="{{ old('bundle_shared_quantity',0) }}">
            <div class="form-text">این سهمیه از موجودی آزاد انبار مرکزی کنار گذاشته می‌شود. برای ۱۰ بسته با ۲ عدد از یک تنوع و ۱ عدد از تنوع دیگر، به‌ترتیب ۲۰ و ۱۰ قطعه اختصاص می‌یابد.</div>
            <div id="bundleShortage" class="small mt-2" role="status"></div>
          </div>
          <div class="kit-preview h-100">
            <strong>خلاصه نهایی</strong>
            <div id="bundleCreateReview" class="small text-muted mt-2"></div>
          </div>
        </div>
        @include('products.partials.bundle-publication', ['product' => null])
        <div id="bundleCreateActionsMount" class="mt-3"></div>
      </div>

      <div class="d-flex justify-content-between gap-2 mt-3 kit-step-actions">
        <button type="button" class="btn btn-outline-secondary" id="bundleStepBack">مرحله قبل</button>
        <button type="button" class="btn btn-primary" id="bundleStepNext">مرحله بعد</button>
      </div>
    </div>
  </div>
</fieldset>
@once
<script src="{{ asset('js/bundle-form-payload.js') }}?v=20261220"></script>
<script src="{{ asset('js/bundle-items.js') }}?v=20261220"></script>
@endonce
<script>
document.addEventListener('DOMContentLoaded', () => {
  const form=document.getElementById('productCreateForm'), section=document.getElementById('bundleCreateSection');
  if(!form || !section) return;
  const structure=document.getElementById('variantStructureCard');
  const baseFields=document.getElementById('productBaseInfoCard'), actions=document.getElementById('productCreateActions');
  const baseMount=document.getElementById('bundleBaseFieldsMount'), actionsMount=document.getElementById('bundleCreateActionsMount');
  const regularHint=document.getElementById('productCreateRegularHint');
  const review=document.getElementById('bundleCreateReview'),stepField=document.getElementById('bundleStep');
  const shared=document.getElementById('bundleSharedQuantity'),type=document.getElementById('bundleDiscountType');
  const value=document.getElementById('bundleDiscountValue'),rawValue=document.getElementById('bundleDiscountValueRaw'),sell=document.getElementById('bundleSellPrice');
  const checker=document.getElementById('bundleDiscountCheck'),unit=document.getElementById('bundleDiscountUnit');
  const submit=form.querySelector('button[type="submit"]'),nameInput=form.querySelector('input[name="name"]');
  let step=Number(stepField.value);
  const initial = {{ \Illuminate\Support\Js::from($initialItems) }};
  const editor=BundleItems.mount(form,initial,updateTotals);
  const {selected}=editor;
  const money=n=>Math.round(n).toLocaleString('fa-IR');
  const on=()=>form.querySelector('input[name="product_type"]:checked')?.value==='bundle';
  function normalizeDiscount(){
    const d=RialInput.raw(value.value);
    rawValue.value=d;
    value.value=RialInput.format(d,type.value==='percent'?'percent':'amount');
  }
  function quote({regular,base}){
    const finalPrice=BundleItems.finalPrice(base,type.value,rawValue.value);
    const ok=Number.isSafeInteger(finalPrice)&&finalPrice>0;
    document.getElementById('bundleOriginalPrice').textContent=Number.isSafeInteger(regular)?money(regular):'—';
    document.getElementById('bundleComponentNetPrice').textContent=Number.isSafeInteger(base)?money(base):'—';
    document.getElementById('bundleFinalPrice').textContent=ok?money(finalPrice):'—';
    document.getElementById('bundleSavings').textContent=ok?money(regular-finalPrice):'—';
    document.getElementById('bundlePercentPreview').textContent=ok?'('+Math.round((regular-finalPrice)/regular*100)+'٪)':'';
    checker.textContent=ok?'✓ مقدار معتبر است.':'تخفیف هر قطعه را بررسی کنید؛ قیمت نهایی باید بین ۱ و '+money(Number.isFinite(base)?base:0)+' ریال باشد.';
    checker.className=ok?'small mt-1 text-success':'small mt-1 text-danger';
    value.setAttribute('aria-invalid',ok?'false':'true');
    sell.value=ok?finalPrice:'';
    return ok;
  }
  function updateDiscountMode(reset=true){
    const pct=type.value==='percent';
    document.getElementById('bundleDiscountValueLabel').textContent=pct?'درصد تخفیف (۰ تا ۹۹)':'قیمت نهایی بسته (ریال)';
    document.getElementById('bundleDiscountHelp').textContent=pct?'قیمت بسته به صورت خودکار با این درصد محاسبه می‌شود.':'قیمت نهایی را وارد کنید؛ میزان صرفه‌جویی به صورت خودکار نمایش داده می‌شود.';
    unit.textContent=pct?'٪':'ریال';
    if(reset)value.value=pct?'0':String(BundleItems.totals(selected.values()).base || 0);
    normalizeDiscount();editor.updateTotals();
  }
  let hasShortage=false;
  function updateTotals(totals){
    const good=quote(totals),qty=Number(shared.value),counts=document.getElementById('bundleCreateCount').textContent;
    const summary=`${nameInput?.value?.trim()||'نام بسته هنوز وارد نشده'} · ${counts} · ${Number.isInteger(qty)&&qty>=0?money(qty):'—'} بسته قابل عرضه · قیمت نهایی: ${good?money(Number(sell.value)):'نامعتبر'} ریال`;
    review.textContent=summary;
    document.getElementById('bundleStickySummary').textContent=summary;
    if(step!==3)return;
    const shortages=[...selected.values()].filter(i=>qty>0 && Number(i.stock)<qty*Number(i.quantity));
    hasShortage=shortages.length>0;
    const warn=document.getElementById('bundleShortage');
    warn.className=shortages.length?'small mt-2 text-danger':'small mt-2 text-muted';
    if(!/^\d+$/.test(shared.value)) {warn.textContent='تعداد بسته باید عدد صحیح و غیرمنفی باشد.';return;}
    warn.textContent=shortages.length?'کسری موجودی هر تنوع':(qty===0?'برای سهمیه صفر قطعه‌ای کسر نمی‌شود.':'موجودی آزاد برای این سهمیه کافی است.');
    for(const i of shortages){
      const line=document.createElement('div'),needed=qty*Number(i.quantity);
      line.textContent=`${i.name} / ${i.variant} (${i.code}): نیاز ${money(needed)}، آزاد ${money(i.stock)}، کمبود ${money(needed-Number(i.stock))}`;
      warn.append(line);
    }
  }
  function showStep(next) {
    step=Math.min(3,Math.max(0,next));stepField.value=step;
    section.querySelectorAll('[data-kit-step]').forEach(el=>{el.hidden=Number(el.dataset.kitStep)!==step;});
    section.querySelectorAll('[data-kit-go]').forEach(el=>{el.classList.toggle('btn-primary',Number(el.dataset.kitGo)===step);el.setAttribute('aria-current',Number(el.dataset.kitGo)===step?'step':'false');});
    document.getElementById('bundleStepBack').disabled=step===0;
    document.getElementById('bundleStepNext').hidden=step===3;
    if(step===3)editor.updateTotals();
  }
  section.querySelectorAll('[data-kit-go]').forEach(el=>el.addEventListener('click',()=>showStep(Number(el.dataset.kitGo))));
  document.getElementById('bundleStepBack').addEventListener('click',()=>showStep(step-1));
  document.getElementById('bundleStepNext').addEventListener('click',()=>showStep(step+1));
  function syncType(){
    const active=on();
    // Move existing form elements, never clone them: IDs, values and listeners stay intact.
    if(active){
      if(baseFields && baseMount && baseFields.parentElement!==baseMount)baseMount.append(baseFields);
      if(actions && actionsMount && actions.parentElement!==actionsMount)actionsMount.append(actions);
    }else{
      if(baseFields && structure && baseFields.parentElement!==form)structure.before(baseFields);
      if(actions && structure && actions.parentElement!==form)structure.after(actions);
    }
    section.style.display=active?'':'none';if(structure)structure.style.display=active?'none':'';
    if(regularHint)regularHint.hidden=active;
    section.disabled=!active;
    if(submit)submit.textContent=active?'تأیید و ایجاد بسته':'ثبت کالا';
    if(active){for(const id of ['useModels','useDesigns']){const el=document.getElementById(id);if(el?.checked){el.checked=false;el.dispatchEvent(new Event('change'));}}}
    editor.refresh();
  }
  for(const el of form.querySelectorAll('input[name="product_type"]'))el.addEventListener('change',syncType);
  type.addEventListener('change',()=>updateDiscountMode(true));value.addEventListener('input',()=>{normalizeDiscount();editor.updateTotals();});
  shared.addEventListener('input',()=>{shared.value=RialInput.raw(shared.value);editor.updateTotals();});
  nameInput?.addEventListener('input',editor.updateTotals);
  form.addEventListener('invalid',e=>{if(on()&&section.contains(e.target)){const pane=e.target.closest('[data-kit-step]');if(pane)showStep(Number(pane.dataset.kitStep));}},true);
  form.addEventListener('submit',e=>{
    if(!on() || e.defaultPrevented)return;
    if(!/^\d+$/.test(shared.value)||Number(shared.value)>1000000){e.preventDefault();showStep(3);alert('تعداد بسته باید عدد صحیح بین صفر و ۱۰۰۰۰۰۰ باشد.');return;}
    if([...selected.values()].some(i=>Number(i.quantity)*Number(shared.value)>1000000)){e.preventDefault();showStep(3);alert('تعداد تخصیصی یکی از قطعات از حد مجاز بیشتر است.');return;}
    if(!quote(BundleItems.totals(selected.values()))){e.preventDefault();showStep(2);alert('تخفیف یا قیمت نهایی معتبر نیست.');value.focus();return;}
    if(step!==3){e.preventDefault();showStep(step+1);return;}
    if(hasShortage){e.preventDefault();alert('کسری موجودی را در فهرست بررسی کنید.');return;}
    if(!confirm('بسته با ترکیب و تخفیف نشان داده‌شده ثبت شود؟ موجودی تخصیص‌یافته از موجودی آزاد قطعات کم خواهد شد.'))e.preventDefault();
  });
  updateDiscountMode(false);syncType();showStep(step);
});
</script>
