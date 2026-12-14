@extends('layouts.app')

@section('title', 'پروفایل کاربری')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/self-service-profile.css') }}">
@endpush

@section('content')
<section class="account-profile" aria-label="پروفایل کاربری">
    <div class="account-profile__identity">
        <div class="account-profile__identity-main">
            <div class="account-profile__avatar" aria-hidden="true">
                @if($profilePhoto?->image_key)
                    <img src="{{ route('profile.photo.image', ['user' => $user->id, 'v' => hash('sha256', $profilePhoto->image_key)]) }}" alt="" width="84" height="84">
                @else
                    <span>{{ mb_substr($user->name, 0, 1) }}</span>
                @endif
            </div>
            <div>
                <h2>{{ $user->name }}</h2>
                @if($user->position || $user->department)<p>{{ implode(' · ', array_filter([$user->position, $user->department])) }}</p>@endif
                <dl><dt>شماره تماس</dt><dd><bdi dir="ltr">{{ $user->profileContactPhone() ? \Morilog\Jalali\CalendarUtils::convertNumbers($user->profileContactPhone()) : 'ثبت نشده' }}</bdi></dd></dl>
            </div>
        </div>
        @if($user->canUseSellerBusinessCard())
            <a class="account-profile__card-link" href="{{ route('seller-card.show') }}">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3" stroke="currentColor" stroke-width="1.7"/><path d="M13 10h4m-4 4h4m-7 0H7m1.5-3v.1" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                کارت ویزیت من
            </a>
        @endif
    </div>

    <div class="account-profile__grid">
        <section class="account-profile__panel" aria-labelledby="account-details-title">
            <h2 id="account-details-title">مشخصات شخصی</h2>
            <form method="POST" action="{{ route('profile.update') }}" class="account-profile__form">
                @csrf
                @method('patch')
                @php
                    $digits = fn ($value) => \Morilog\Jalali\CalendarUtils::convertNumbers((string) $value);
                    $birthDate = $user->profile_birth_date ? $digits(\App\Services\Personnel\PersonnelDates::display($user->profile_birth_date)) : '';
                    $oldText = fn ($field, $default) => is_string(old($field, $default)) ? old($field, $default) : '';
                @endphp
                <div class="account-profile__fields">
                    <label class="account-profile__field account-profile__field--contact" for="account-contact-phone"><span>شماره تماس</span>
                        <input id="account-contact-phone" name="contact_phone" type="tel" inputmode="tel" dir="ltr" maxlength="24" autocomplete="tel" value="{{ $oldText('contact_phone', $digits($user->profileContactPhone())) }}" placeholder="۰۹…" aria-describedby="contact-phone-hint @if($errors->has('contact_phone')) contact-phone-error @endif" @if($errors->has('contact_phone')) aria-invalid="true" @endif>
                        <small id="contact-phone-hint">برای تماس و کارت ویزیت. ورود به سامانه همچنان با شماره ورود حساب انجام می‌شود.</small>
                        @error('contact_phone')<span class="account-profile__error" id="contact-phone-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="account-profile__field" for="account-national-code"><span>کد ملی <small>اختیاری</small></span>
                        <input id="account-national-code" name="national_code" inputmode="numeric" dir="ltr" maxlength="10" autocomplete="off" value="{{ $digits($user->profile_national_code) }}" placeholder="۱۰ رقم" @if($errors->has('national_code')) aria-invalid="true" aria-describedby="national-code-error" @endif>
                        @error('national_code')<span class="account-profile__error" id="national-code-error">{{ $message }}</span>@enderror
                    </label>
                    <label class="account-profile__field" for="account-birth-date"><span>تاریخ تولد شمسی <small>اختیاری</small></span>
                        <input id="account-birth-date" name="birth_date" maxlength="10" dir="ltr" autocomplete="off" data-jdp data-jdp-only-date value="{{ $oldText('birth_date', $birthDate) }}" placeholder="۱۳۷۵/۰۱/۳۱" @if($errors->has('birth_date')) aria-invalid="true" aria-describedby="birth-date-error" @endif>
                        @error('birth_date')<span class="account-profile__error" id="birth-date-error">{{ $message }}</span>@enderror
                    </label>
                </div>
                <p class="account-profile__privacy"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.7"/><path d="M8 10V7a4 4 0 018 0v3" stroke="currentColor" stroke-width="1.7"/></svg> کد ملی و تاریخ تولد خصوصی‌اند.</p>
                <button class="account-profile__button" type="submit">ذخیره مشخصات</button>
            </form>
        </section>
        @if($canManageProfilePhoto)
            <section id="profile-photo" class="account-profile__panel" aria-labelledby="account-photo-title">
                <h2 id="account-photo-title">تصویر پروفایل</h2>
                <p class="account-profile__intro">یک تصویر واضح با حجم حداکثر ۲ مگابایت انتخاب کن.</p>
                @if(session('status') === 'profile-photo-updated')<p class="account-profile__saved" role="status">تصویر پروفایل به‌روزرسانی شد.</p>@endif
                @foreach($errors->profilePhoto->all() as $error)<p class="account-profile__error" role="alert">{{ $error }}</p>@endforeach
                <form method="POST" action="{{ route('profile.photo.update') }}" enctype="multipart/form-data" class="account-profile__form">
                    @csrf
                    <label class="account-profile__file" for="account-photo-file">انتخاب تصویر جدید
                        <input id="account-photo-file" type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif" required>
                    </label>
                    <span id="account-photo-filename" class="account-profile__file-name" aria-live="polite" hidden></span>
                    <img id="account-photo-preview" class="account-profile__preview" alt="پیش‌نمایش تصویر انتخاب‌شده" height="84" width="84" hidden>
                    <button class="account-profile__button" type="submit">ذخیره تصویر</button>
                </form>
                @if($profilePhoto?->image_key)
                    <form method="POST" action="{{ route('profile.photo.update') }}" class="account-profile__remove">
                        @csrf
                        <button class="account-profile__secondary" type="submit" name="remove_image" value="1">برداشتن تصویر فعلی</button>
                    </form>
                @endif
            </section>
        @endif
    </div>
</section>
<script defer src="{{ asset('js/self-service-profile.js') }}"></script>
@endsection
