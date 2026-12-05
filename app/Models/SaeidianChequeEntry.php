<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaeidianChequeEntry extends Model
{
    protected $fillable = ['kind', 'cheque_id', 'amount', 'effective_date', 'cheque_number', 'party', 'notes', 'created_by', 'submission_token', 'category', 'status', 'status_reason', 'status_changed_by', 'status_changed_at'];

    protected $casts = ['version'=>'integer', 'amount' => 'integer', 'effective_date' => 'date', 'status_changed_at' => 'datetime'];
    public function cheque() { return $this->belongsTo(Cheque::class); }

    // Display projection only: never rewrite the original deposit date.
    public function calendarDate(): string
    {
        if ($this->kind !== 'deposit' || ! $this->cheque?->due_date) return $this->effective_date->toDateString();
        $due=$this->cheque->due_date;
        if ($due->year < 1700) {
            try {
                $j=\Morilog\Jalali\Jalalian::fromFormat('Y/m/d',$due->format('Y/m/d'));
                if($j->format('Y/m/d')!==$due->format('Y/m/d')) return $this->effective_date->toDateString();
                return $j->toCarbon()->toDateString();
            } catch(\Throwable) {return $this->effective_date->toDateString();}
        }
        return $due->toDateString();
    }
    public function isBounced(): bool { return $this->status === 'bounced' || ($this->kind === 'deposit' && in_array($this->cheque?->status,['bounced','returned'],true)); }
    public function isClosed(): bool { return in_array($this->status,['settled','cancelled'],true); }
    public function settlementLabel(): string { return ['issued'=>'پرداخت‌شده','deposit'=>'وصول‌شده','promise'=>'انجام‌شده'][$this->kind]; }
    public function statusLabel(): string
    {
        if($this->status==='cancelled')return 'لغوشده';
        if($this->isBounced())return 'برگشتی';
        return $this->status==='settled'?$this->settlementLabel():'باز';
    }
    public function kindLabel(): string { return ['issued'=>'چک صادره','deposit'=>'چک مشتری','promise'=>'تعهد • '.$this->categoryLabel()][$this->kind]; }
    public function categoryLabel(): string {return ['salary'=>'حقوق','insurance'=>'بیمه','supplier'=>'تأمین‌کننده','customer'=>'مشتری','investor'=>'سرمایه‌گذار','construction'=>'ساخت و ساز','other'=>'سایر'][$this->category] ?? 'تعهد';}
}
