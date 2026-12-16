{{-- Optional password setup offer after a successful OTP login. --}}
@if(\App\Support\OtpPasswordSetup::requiresSetup(request()))
    <dialog open id="otp-password-setup-dialog" class="erp-auth-ui erp-auth-dialog" dir="rtl"
            aria-labelledby="otp-password-setup-title" data-erp-auth-dialog>
        <div class="erp-auth-dialog-top">
            <form method="POST" action="{{ route('password.otp-setup') }}" class="erp-auth-dialog-close-form"
                  data-erp-auth-form data-erp-auth-dismiss>
                @csrf
                @method('PUT')
                <input type="hidden" name="skip" value="1">
                <button type="submit" class="erp-auth-dialog-close" aria-label="بستن" data-erp-auth-submit>
                    <x-erp-auth-icon name="close" />
                </button>
            </form>
        </div>

        <h2 id="otp-password-setup-title">تنظیم رمز عبور</h2>
        <form method="POST" action="{{ route('password.otp-setup') }}" class="erp-auth-form" data-erp-auth-form>
            @csrf
            @method('PUT')
            <x-erp-auth-field name="password" id="otp-setup-password" label="رمز جدید" type="password"
                icon="lock" autocomplete="new-password" bag="otpPasswordSetup" required autofocus />
            <x-erp-auth-field name="password_confirmation" id="otp-setup-password-confirmation" label="تکرار رمز جدید"
                type="password" icon="lock" autocomplete="new-password" bag="otpPasswordSetup" required />
            <button type="submit" class="erp-auth-primary" data-erp-auth-submit>ذخیره رمز</button>
        </form>
    </dialog>
    <script src="{{ asset('js/erp-auth.js') }}?v={{ filemtime(public_path('js/erp-auth.js')) }}"></script>
@endif
