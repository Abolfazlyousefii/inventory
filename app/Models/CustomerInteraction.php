<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerInteraction extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['request_hash', 'request_key'];

    protected $casts = ['customer_id' => 'integer', 'author_id' => 'integer', 'activity_at'=>'datetime', 'revision_recorded_at'=>'datetime', 'report_version'=>'integer', 'reviewed_by'=>'integer', 'reviewed_at'=>'datetime', 'sales_document_id'=>'integer'];

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function followup()
    {
        return $this->hasOne(CustomerFollowup::class, 'interaction_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function versions() { return $this->hasMany(CustomerInteractionVersion::class, 'interaction_id')->orderByDesc('version'); }

    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }

    public static function outcomes(): array
    {
        return [
            'negotiation'=>['label'=>'مذاکره','color'=>'#4278df','description'=>'گفت‌وگو در جریان است؛ تصمیم نهایی ثبت نشده است.'],
            'agreed'=>['label'=>'توافق سفارش','color'=>'#239e88','description'=>'توافق با مشتری؛ به‌تنهایی نشان‌دهندهٔ صدور فاکتور یا وصول وجه نیست.'],
            'quote'=>['label'=>'درخواست قیمت','color'=>'#e5aa43','description'=>'مشتری قیمت یا پیش‌فاکتور خواسته است؛ صدور سند جداگانه بررسی می‌شود.'],
            'declined'=>['label'=>'عدم خرید','color'=>'#d46b8b','description'=>'مشتری اعلام کرده قصد خرید در این مورد ندارد.'],
            'no_answer'=>['label'=>'پاسخ نداد','color'=>'#9da9b8','description'=>'اقدام برای ارتباط انجام شده، اما پاسخی دریافت نشده است.'],
            'legacy'=>['label'=>'فاقد نتیجه ساختاریافته','color'=>'#75808d','description'=>'نتیجهٔ دسته‌بندی‌شده ثبت نشده است؛ نتیجه حدس زده نمی‌شود.'],
        ];
    }

    public static function reviews(): array
    {
        return ['pending'=>'منتظر تأیید','clarification'=>'نیازمند توضیح','approved'=>'تأییدشده','legacy'=>'بدون سابقه تأیید'];
    }

    public function getActivityDateAttribute() { return $this->activity_at ?? $this->created_at; }
    public function getRecordedDateAttribute() { return $this->revision_recorded_at ?? $this->created_at; }
    public function getOutcomeLabelAttribute(): string { return self::outcomes()[$this->outcome ?? 'legacy']['label'] ?? self::outcomes()['legacy']['label']; }
    public function getReviewLabelAttribute(): string { return self::reviews()[$this->review_status ?? 'legacy'] ?? self::reviews()['legacy']; }

    public static function kinds(): array
    {
        return ['call' => 'تماس', 'message' => 'پیام', 'visit' => 'مراجعه', 'note' => 'یادداشت'];
    }
}
