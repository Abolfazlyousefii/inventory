<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Letter extends Model
{
    protected $fillable = ['sender_id','submission_key','number','subject','body','priority','due_at','sent_at','closed_at','related_letter_id','relation_type'];
    protected $casts = ['due_at'=>'datetime','sent_at'=>'datetime','closed_at'=>'datetime'];

    public const PRIORITY_DIRECTIVE = 'directive';

    public const PRIORITIES = ['normal'=>'عادی','important'=>'مهم','urgent'=>'فوری',self::PRIORITY_DIRECTIVE=>'ابلاغی'];
    public const STATUSES = ['pending'=>'در انتظار اقدام','reviewing'=>'در حال بررسی','answered'=>'پاسخ داده شده','completed'=>'تکمیل شده','sent'=>'ارسال شده','closed'=>'مختومه'];
    public const EVENTS = ['sent'=>'ارسال نامه','read'=>'مشاهده نامه','edited'=>'ثبت نسخه جدید','referred'=>'ارجاع نامه','referral_status'=>'اقدام روی ارجاع','reply'=>'پاسخ متنی','related'=>'نامه مرتبط','status'=>'تغییر وضعیت اقدام','closed'=>'مختومه شدن'];

    protected static function booted(): void
    {
        static::deleting(function (self $letter) {
            abort_if($letter->sent_at !== null, 403);
        });
    }

    public function sender() { return $this->belongsTo(User::class, 'sender_id'); }
    public function recipients() { return $this->hasMany(LetterRecipient::class); }
    public function mailboxes() { return $this->hasMany(LetterMailbox::class); }

    // Read-only projection of original recipients (To and CC). A referral may
    // reset the mailbox read flag, but it must not erase an earlier opening.
    // Keep the historic read event as the source of the first opening, with
    // the mailbox timestamp as a fallback for older records without an event.
    public function readReceipts()
    {
        return $this->hasMany(LetterRecipient::class)
            ->select('letter_recipients.*')
            ->selectRaw('COALESCE(
                (SELECT MIN(le.created_at) FROM letter_events le
                    WHERE le.letter_id = letter_recipients.letter_id
                    AND le.user_id = letter_recipients.user_id AND le.type = ?),
                (SELECT lm.read_at FROM letter_mailboxes lm
                    WHERE lm.letter_id = letter_recipients.letter_id
                    AND lm.user_id = letter_recipients.user_id)
            ) AS opened_at', ['read'])
            ->withCasts(['opened_at' => 'datetime']);
    }
    public function referrals() { return $this->hasMany(LetterReferral::class); }
    public function attachments() { return $this->hasMany(LetterAttachment::class); }
    public function versions() { return $this->hasMany(LetterVersion::class); }
    public function events() { return $this->hasMany(LetterEvent::class); }
    public function related() { return $this->belongsTo(self::class, 'related_letter_id'); }
    public function relatedLetters() { return $this->hasMany(self::class, 'related_letter_id'); }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn ($q) => $q->where('sender_id', $user->id)
            ->orWhere(fn ($q) => $q->whereNotNull('sent_at')->whereHas('mailboxes', fn ($m) => $m->where('user_id', $user->id))));
    }

    public function editableBy(User $user): bool
    {
        return (int) $this->sender_id === (int) $user->id && (!$this->sent_at || now()->lt($this->sent_at->copy()->addMinutes(15)));
    }
}
