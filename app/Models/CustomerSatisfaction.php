<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerSatisfaction extends Model
{
    protected $guarded = ['id'];

    public function getCreatorNameAttribute(?string $value): ?string
    {
        return \App\Support\ArchivedUsers::display($this->attributes['created_by'] ?? null, $value);
    }

    public function followup()
    {
        return $this->belongsTo(CustomerFollowup::class);
    }

    protected function casts(): array
    {
        return ['answers' => 'array', 'legacy_payload' => 'array', 'submitted_at' => 'date'];
    }

    public const QUESTIONS = [
        'product_quality_score' => 'کیفیت کالا', 'sales_response_score' => 'امتیاز پاسخ‌گویی فروشنده', 'shipping_time_score' => 'امتیاز زمان ارسال', 'packaging_quality_score' => 'امتیاز بسته‌بندی',
        'warranty_explained' => 'شرایط گارانتی توضیح داده شد؟', 'warranty_meets_needs' => 'گارانتی پاسخ‌گوی نیاز مشتری است؟',
        'product_value_satisfied' => 'رضایت از ارزش کالا نسبت به قیمت', 'would_recommend' => 'ما را به دیگران پیشنهاد می‌کند؟', 'would_choose_again' => 'دوباره از ما خرید می‌کند؟'];

    public const REASONS = ['price' => 'قیمت', 'quality' => 'کیفیت محصول', 'communication' => 'ارتباط و پاسخ‌گویی', 'product_range' => 'تنوع کالا', 'shipping_timing' => 'ارسال و زمان‌بندی', 'not_needed' => 'فعلاً نیاز ندارد'];

    public const FEATURES = ['communication' => 'نحوه ارتباط', 'follow_up' => 'پیگیری مناسب', 'knowledge' => 'دانش و تسلط کارشناس'];

    public const LEGACY_LABELS = ['shipment_sent_at' => 'تاریخ ارسال', 'shipping_method' => 'روش ارسال', 'satisfaction_status' => 'وضعیت رضایت', 'operator_communication_score' => 'امتیاز ارتباط کارشناس', 'shipment_score' => 'امتیاز ارسال', 'product_quality_score' => 'امتیاز کیفیت کالا', 'needs_consultation' => 'نیاز به مشاوره', 'wants_in_person_purchase' => 'تمایل به خرید حضوری', 'referral_note' => 'یادداشت ارجاع', 'description' => 'توضیحات', 'purchase_timing' => 'زمان احتمالی خرید', 'purchase_needs' => 'نیاز مشتری برای خرید', 'result' => 'نتیجه بررسی', 'result_filled_at' => 'تاریخ ثبت نتیجه', 'referral_seen_at' => 'تاریخ مشاهده ارجاع', 'assigned_name' => 'ارجاع به', 'no_purchase_reason' => 'علت عدم خرید', 'support_positive_features' => 'ویژگی مثبت پشتیبانی'];

    public static function labelValue($value): string
    {
        if (is_array($value)) {
            return implode('، ', array_map(fn ($v) => self::FEATURES[$v] ?? $v, $value));
        }

        return ['yes' => 'بله', 'no' => 'خیر', 'price' => 'قیمت', 'quality' => 'کیفیت محصول', 'communication' => 'ارتباط و پاسخ‌گویی', 'product_range' => 'تنوع کالا', 'shipping_timing' => 'ارسال و زمان‌بندی', 'satisfied' => 'راضی', 'unsatisfied' => 'ناراضی', 'neutral' => 'متوسط'][$value ?? ''] ?? (string) $value;
    }
}
