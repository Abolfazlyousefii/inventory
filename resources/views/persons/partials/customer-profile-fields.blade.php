@php
    $prefix = $prefix ?? 'person';
    $editing = $editing ?? false;
    $visible = $visible ?? false;
    $additionalPhones = $editing ? [] : old('additional_phones', []);
@endphp

<div class="col-12" id="{{ $prefix }}_customer_fields" @if(!$visible) hidden @endif>
    @if($editing)
        <input type="hidden" name="customer_city" id="{{ $prefix }}_legacy_city" value="">
    @endif
    <section class="person-customer-profile">
        <div class="person-customer-profile-heading">
            <div>
                <strong>اطلاعات تکمیلی مشتری</strong>
                <small>شماره اصلی در بخش اطلاعات پایه ثبت می‌شود. در صورت نیاز، شماره‌های دیگر را اضافه کنید.</small>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="{{ $prefix }}_company_name">نام فروشگاه / شرکت</label>
                <input name="company_name" id="{{ $prefix }}_company_name" class="form-control" maxlength="255" @if(!$editing) value="{{ old('company_name') }}" @endif>
            </div>

            <div class="col-12">
                <div class="person-phone-fields" data-phone-fields>
                    <div class="person-phone-fields-heading">
                        <div>
                            <label class="form-label mb-1">شماره‌های تماس دیگر</label>
                            <small>شماره اول، شماره اصلی مشتری است.</small>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-add-phone>
                            <span aria-hidden="true">＋</span> افزودن شماره تماس
                        </button>
                    </div>

                    <div id="{{ $prefix }}_additional_phones" class="person-extra-phone-list" data-phone-list>
                        @unless($editing)
                            @foreach($additionalPhones as $phone)
                                <div class="person-extra-phone-row">
                                    <input type="tel" name="additional_phones[]" class="form-control" maxlength="20" inputmode="tel" dir="ltr" value="{{ $phone }}" placeholder="شماره تماس دیگر">
                                    <button type="button" class="btn btn-outline-danger btn-sm" data-remove-phone aria-label="حذف شماره تماس">حذف</button>
                                </div>
                            @endforeach
                        @endunless
                    </div>
                    @error('additional_phones')
                        <div class="text-danger small mt-2">{{ $message }}</div>
                    @enderror
                </div>
            </div>

            <div class="col-12">
                <label class="form-label" for="{{ $prefix }}_notes">یادداشت داخلی مشتری</label>
                <textarea name="notes" id="{{ $prefix }}_notes" rows="2" class="form-control" maxlength="10000">@if(!$editing){{ old('notes') }}@endif</textarea>
            </div>
        </div>
    </section>
</div>
