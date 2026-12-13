{{-- Existing OTP password setup flow: mandatory until the new local password is saved. --}}
@if(\App\Support\OtpPasswordSetup::requiresSetup(request()))
    <dialog open id="otp-password-setup-dialog" class="erp-auth-ui erp-auth-dialog" dir="rtl"
            aria-labelledby="otp-password-setup-title" aria-describedby="otp-password-setup-description"
            data-erp-auth-dialog data-erp-auth-required>
        <div class="erp-auth-dialog-top">
            <span class="erp-auth-symbol erp-auth-symbol--success"><x-erp-auth-icon name="shield" /></span>
            <span class="erp-auth-required-label"><x-erp-auth-icon name="lock" /> اقدام لازم</span>
        </div>
        <p class="erp-auth-verified"><x-erp-auth-icon name="check" /> ورود پیامکی تأیید شد</p>
        <h2 id="otp-password-setup-title">برای ادامه، رمز عبور جدید تنظیم کنید</h2>
        <p class="erp-auth-description" id="otp-password-setup-description">
            برای حفظ امنیت حساب، پیش از استفاده از سامانه یک رمز عبور جدید انتخاب کنید. پس از ذخیره، وارد فضای کاری خود می‌شوید.
        </p>
        <form method="POST" action="{{ route('password.otp-setup') }}" class="erp-auth-form" data-erp-auth-form>
            @csrf
            @method('PUT')
            <x-erp-auth-field name="password" id="otp-setup-password" label="رمز جدید" type="password"
                icon="lock" autocomplete="new-password" bag="otpPasswordSetup"
                hint="از رمز قوی و منحصربه‌فرد استفاده کنید؛ سیاست رمز سامانه در زمان ذخیره بررسی می‌شود."
                required autofocus />
            <div class="erp-auth-strength" data-erp-auth-strength hidden>
                <div class="erp-auth-strength-track" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                <p class="erp-auth-hint" aria-live="polite" data-erp-auth-strength-label>برآورد قدرت رمز</p>
            </div>
            <x-erp-auth-field name="password_confirmation" id="otp-setup-password-confirmation" label="تکرار رمز جدید"
                type="password" icon="lock" autocomplete="new-password" bag="otpPasswordSetup" required />
            <button type="submit" class="erp-auth-primary" data-erp-auth-submit>
                ذخیره رمز و ادامه <x-erp-auth-icon name="check" />
            </button>
        </form>
        <form method="POST" action="{{ route('logout') }}" class="erp-auth-dialog-logout" data-erp-auth-form>
            @csrf
            <button type="submit" class="erp-auth-link" data-erp-auth-submit>خروج از حساب</button>
        </form>
        <p class="erp-auth-security erp-auth-dialog-foot">
            <x-erp-auth-icon name="lock" /> تنظیم رمز عبور برای ادامه استفاده از سامانه الزامی است.
        </p>
    </dialog>
    <script src="{{ asset('js/erp-auth.js') }}?v={{ filemtime(public_path('js/erp-auth.js')) }}"></script>
@endif
