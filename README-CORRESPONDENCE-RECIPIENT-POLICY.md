# بسته اعمال محدودیت گیرندگان مکاتبات اداری

این بسته برای اعمال قواعد تأییدشده مکاتبات روی شاخه `main` پروژه INV آماده شده است.

## نکته درباره نسخه سورس

فایل‌های مرجع موجود در این گفتگو از `inv(10).zip` هستند و تاریخ فایل‌های آن تا ۷ دسامبر ۱۴۰۵ است. شاخه `main` شما بعداً تغییرات جدیدتری، از جمله اتصال پیامک مکاتبات، دریافت کرده است. به همین دلیل فایل `LetterService.php` در این بسته جایگزین نشده است؛ فایل `tools/apply-correspondence-recipient-policy.php` فقط دو نقطه لازم را به‌صورت هدفمند اصلاح می‌کند تا تغییرات جدید پیامک حفظ شوند.

## فایل‌ها

- `app/Services/Correspondence/RecipientPolicy.php` — سرویس مرکزی مجاز بودن گیرنده.
- `app/Services/Personnel/OrganizationHierarchy.php` — امکان محاسبه زنجیره مدیران از snapshot برای جلوگیری از Query تکراری.
- `app/Http/Controllers/CorrespondenceController.php` — فیلتر گیرندگان در نامه جدید، پاسخ و ارجاع.
- `resources/views/correspondence/form.blade.php` و `people-picker.blade.php` — نمایش فقط گیرندگان مجاز و هشدار پاسخ به فرستنده‌ای که دیگر مجاز نیست.
- `tools/apply-correspondence-recipient-policy.php` — اصلاح هدفمند `LetterService.php` برای ارسال، CC، ارجاع و پاسخ متنی.
- `tests/Feature/CorrespondenceRecipientPolicyTest.php` — تست ماتریس قوانین جدید.
- تست‌های موجود مکاتبات نیز برای ساختار سازمانی معتبر به‌روزرسانی شده‌اند.
- `docs/CORRESPONDENCE-RECIPIENT-POLICY-FA.md` — ثبت قوانین قطعی و فهرست موضوعات فازهای بعد.

## روش اعمال در لوکال

از پوشه پروژه در PowerShell:

```powershell
git branch --show-current
git status --short
```

شاخه باید `main` باشد. اگر تغییرات محلی دیگری داری، قبل از ادامه از آن‌ها نسخه پشتیبان بگیر و با این بسته مخلوط نکن.

۱. محتوای ZIP را با حفظ مسیرها در ریشه `C:\xampp\htdocs\inventory` استخراج کن.

۲. اسکریپت را از ریشه پروژه اجرا کن:

```powershell
php tools/apply-correspondence-recipient-policy.php
```

اجرای دوباره اسکریپت نباید کد تکراری بسازد؛ اسکریپت idempotent است و کدهای دیگر `LetterService.php` را جایگزین نمی‌کند.

۳. ابتدا تست‌های جدید و سپس رگرسیون مکاتبات را اجرا کن:

```powershell
php artisan test --filter=CorrespondenceRecipientPolicyTest
php artisan test --filter=Correspondence
```

۴. بررسی نهایی:

```powershell
php artisan optimize:clear
git diff --check
git status --short
git diff --stat
```

## محدودیت این بسته

- Migration جدید ندارد.
- هیچ داده‌ای را تغییر نمی‌دهد.
- هیچ تغییری روی هاست اعمال نمی‌کند.
- تا زمانی که تست‌های Laravel روی لوکال اجرا و نتیجه PASS تأیید نشده، روی GitHub یا هاست منتشر نکن.

## وضعیت بررسی در محیط ساخت بسته

- `php -l` برای فایل‌های PHP تغییرکرده: PASS.
- اسکریپت ادغام `LetterService.php`: روی snapshot مرجع اجرا شد، اجرای دوم idempotent بود و یک marker آزمایشیِ کد نامرتبط حفظ شد.
- تست‌های Feature لاراول: در این محیط اجرا نشدند؛ بسته سورس فاقد `vendor/` است. باید در لوکال پروژه اجرا شوند.
