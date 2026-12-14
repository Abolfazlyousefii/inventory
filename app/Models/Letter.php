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
    public const EVENTS = ['sent'=>'ارسال نامه','read'=>'مشاهده نامه','edited'=>'ثبت نسخه جدید','recipients_updated'=>'ویرایش گیرندگان','referred'=>'ارجاع نامه','referral_status'=>'اقدام روی ارجاع','reply'=>'پاسخ متنی','related'=>'نامه مرتبط','status'=>'تغییر وضعیت اقدام','closed'=>'مختومه شدن'];

    protected static function booted(): void
    {
        static::deleting(function (self $letter) {
            abort_if($letter->sent_at !== null, 403);
        });
    }

    public function sender() { return $this->belongsTo(User::class, 'sender_id'); }
    public function recipients() { return $this->hasMany(LetterRecipient::class); }
    public function mailboxes() { return $this->hasMany(LetterMailbox::class); }

    // Read-only projection of all distinct mailbox participants (To, CC and
    // referral-only), excluding the original sender even if referred back.
    // The unique (letter_id, user_id) mailbox key prevents double counting.
    // Historic read events survive unread resets on subsequent referrals.
    public function readReceipts()
    {
        return $this->hasMany(LetterMailbox::class)
            ->select('letter_mailboxes.*')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('letters as receipt_letter')
                    ->whereColumn('receipt_letter.id', 'letter_mailboxes.letter_id')
                    ->whereColumn('receipt_letter.sender_id', 'letter_mailboxes.user_id');
            })
            ->selectRaw('COALESCE(
                (SELECT lr.kind FROM letter_recipients lr
                    WHERE lr.letter_id = letter_mailboxes.letter_id
                    AND lr.user_id = letter_mailboxes.user_id),
                ?
            ) AS kind', ['referral'])
            ->selectRaw('COALESCE(
                (SELECT MIN(le.created_at) FROM letter_events le
                    WHERE le.letter_id = letter_mailboxes.letter_id
                    AND le.user_id = letter_mailboxes.user_id AND le.type = ?),
                letter_mailboxes.read_at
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

    public function recipientVersion(): string
    {
        return hash('sha256', $this->recipients->pluck('kind', 'user_id')->sortKeys()->toJson());
    }
}
