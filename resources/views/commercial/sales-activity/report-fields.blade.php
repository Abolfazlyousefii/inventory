{{-- Shared by the existing customer workspace, review revisions, and task completion. --}}
@php
    $existingReport = $existingReport ?? null;
    $actual = $existingReport ? $existingReport->activity_at : now();
    $chosenDocument = $existingReport && $existingReport->sales_document_type && $existingReport->sales_document_id ? $existingReport->sales_document_type.':'.$existingReport->sales_document_id : '';
    if($existingReport && $chosenDocument && isset($resolvedDocument) && $resolvedDocument) $chosenDocument=$resolvedDocument->doc_type.':'.$resolvedDocument->doc_id;
@endphp
<div class="sf-form-pair cf-two"><label>تاریخ واقعی فعالیت<input name="activity_date" value="{{ $actual?\App\Support\JalaliDate::date($actual):'' }}" maxlength="10" data-jdp data-jdp-only-date autocomplete="off" dir="ltr" placeholder="۱۴۰۵/۰۹/۰۱"></label><label>ساعت<input type="time" name="activity_time" value="{{ $actual?->format('H:i')??'' }}" dir="ltr"></label></div>
@if($existingReport && !$actual)<small class="sf-muted">زمان واقعی سابقهٔ قدیمی مشخص نیست؛ فقط در صورت اطلاع تاریخ و ساعت را وارد کنید.</small>@endif
<label>نتیجهٔ ارتباط<select name="outcome" required><option value="">انتخاب نتیجه</option>@foreach(\App\Models\CustomerInteraction::outcomes() as $key=>$definition)@if($key!=='legacy')<option value="{{ $key }}" @selected($existingReport?->outcome===$key)>{{ $definition['label'] }}</option>@endif @endforeach</select></label>
<label>اقدام بعدی<textarea name="next_action" required maxlength="1500" rows="2" placeholder="مثلاً ارسال قیمت، تماس بعدی یا بدون نیاز به پیگیری">{{ $existingReport?->next_action }}</textarea></label>
<label>سند فروش مرتبط <small>(اختیاری)</small><select name="sales_document"><option value="">فاقد پیوند ثبت‌شده</option>@foreach($choices??[] as $doc)<option value="{{ $doc->doc_type }}:{{ $doc->doc_id }}" @selected($chosenDocument===$doc->doc_type.':'.$doc->doc_id)>{{ $documents->label($doc) }}</option>@endforeach</select></label>
<small class="sf-muted cf-hint">فقط سند همین مشتری و فروشندهٔ ثبت‌کننده قابل انتخاب است؛ نتیجهٔ مکالمه به‌تنهایی به معنای فروش قطعی نیست.</small>
