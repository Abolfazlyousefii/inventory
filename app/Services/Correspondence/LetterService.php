<?php

namespace App\Services\Correspondence;

use App\Events\CorrespondenceMessageSent;
use App\Models\Letter;
use App\Models\LetterReferral;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\ActivityLogger;
use App\Support\JalaliDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class LetterService
{
    private ?RecipientPolicy $recipientPolicy = null;

    public function __construct(private NotificationService $notifications) {}

    public function save(User $actor, array $data, ?Letter $existing = null): Letter
    {
        $files = [];
        try {
            foreach ($data['attachments'] ?? [] as $file) {
                $path = AttachmentStorage::store($file);
                $files[] = ['path'=>$path, 'name'=>mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'attachment', 0, 255), 'size'=>$file->getSize()];
            }
            $letter = DB::transaction(function () use ($actor, $data, $existing, $files) {
                if ($existing) {
                    $letter = $this->locked($existing);
                    Access::authorize($actor, 'update', $letter);
                } else {
                    Access::authorize($actor, 'create');
                    User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                    $duplicate = Letter::where('sender_id', $actor->id)->where('submission_key', $data['submission_key'])->first();
                    if ($duplicate) {
                        return $duplicate;
                    }
                    $letter = new Letter(['sender_id'=>$actor->id,'submission_key'=>$data['submission_key']]);
                }

                // The same server-side rule covers drafts, sends, linked replies and edits.
                if ($data['priority'] === Letter::PRIORITY_DIRECTIVE
                    && ! ($this->recipientPolicy ??= app(RecipientPolicy::class))->canIssueDirective($actor)) {
                    throw ValidationException::withMessages([
                        'priority' => 'صدور نامه ابلاغی فقط برای ادمین‌های فعال دارای دسترسی ERP و مدیران و سرپرستان مجاز در چارت سازمانی امکان‌پذیر است.',
                    ]);
                }

                $sent = $letter->sent_at !== null;
                $sending = !$sent && $data['intent'] === 'send';
                if ($sent) {
                    if ($data['intent'] !== 'update') {
                        throw ValidationException::withMessages(['intent'=>'این نامه قبلاً ارسال شده است؛ صفحه را دوباره باز کنید.']);
                    }
                    // A crafted edit must never alter the recipient list or the relationship.
                    foreach (['to','cc','related_letter_id','relation_type'] as $key) {
                        if (array_key_exists($key, $data)) {
                            throw ValidationException::withMessages([$key=>'مشخصات ثابت نامه قابل تغییر نیست.']);
                        }
                    }
                } else {
                    if (!$letter->exists && !empty($data['related_letter_id'])) {
                        $related = Letter::findOrFail($data['related_letter_id']);
                        Access::authorize($actor, 'view', $related);
                        abort_unless($related->sent_at, 403);
                        $letter->related_letter_id = $related->id;
                        $letter->relation_type = $data['relation_type'];
                    } elseif ($letter->exists) {
                        // A saved draft cannot be moved to another parent or relationship.
                        foreach (['related_letter_id','relation_type'] as $key) {
                            if (array_key_exists($key, $data) && (string) $data[$key] !== (string) $letter->{$key}) {
                                throw ValidationException::withMessages([$key=>'نامه مبنا و نوع ارتباط پیش‌نویس قابل تغییر نیست.']);
                            }
                        }
                    }

                    $to = $letter->relation_type === 'reply'
                        ? $this->fixedReplyRecipient($actor, $letter, $data)
                        : $this->targetIds($actor, $data['to'] ?? [], 'to');
                    $cc = $this->targetIds($actor, $data['cc'] ?? [], 'cc');
                    if (array_intersect($to, $cc)) {
                        throw ValidationException::withMessages(['cc'=>'گیرنده اصلی نباید هم‌زمان در رونوشت باشد.']);
                    }
                    if ($sending && !$to) {
                        throw ValidationException::withMessages(['to'=>'حداقل یک گیرنده اصلی انتخاب کنید.']);
                    }
                }

                if (($sent || $sending) && (blank($data['subject'] ?? null) || blank($data['body'] ?? null))) {
                    throw ValidationException::withMessages(['subject'=>'موضوع و متن نامه برای ارسال الزامی است.']);
                }
                $letter->fill(['subject'=>$data['subject'] ?? '', 'body'=>$data['body'] ?? null, 'priority'=>$data['priority'], 'due_at'=>$data['due_at'] ?? null]);
                if ($sending) {
                    if ($letter->related_letter_id) Access::authorize($actor, 'view', $letter->related);
                    $letter->sent_at = now();
                    $letter->number = $this->nextNumber($letter);
                }
                $letter->save();
                if (!$sent) {
                    $letter->recipients()->delete();
                    foreach (['to'=>$to, 'cc'=>$cc] as $kind=>$ids) {
                        foreach ($ids as $id) {
                            $letter->recipients()->create(['user_id'=>$id, 'kind'=>$kind]);
                        }
                    }
                }
                $remove = $data['remove_attachments'] ?? [];
                if ($sent) {
                    $letter->attachments()->whereIn('id', $remove)->whereNull('removed_at')->update(['removed_at'=>now()]);
                } else {
                    // Draft removals do not need historical retention.
                    $discarded = $letter->attachments()->whereIn('id', $remove)->pluck('path')->all();
                    $letter->attachments()->whereIn('id', $remove)->delete();
                    DB::afterCommit(fn () => AttachmentStorage::discard($discarded));
                }
                foreach ($files as $file) {
                    $letter->attachments()->create($file);
                }
                if ($letter->attachments()->whereNull('removed_at')->count() > 10) {
                    throw ValidationException::withMessages(['attachments'=>'حداکثر ۱۰ پیوست برای هر نامه مجاز است.']);
                }
                if ($sending) {
                    $letter->mailboxes()->create(['user_id'=>$actor->id,'read_at'=>now(),'status'=>'sent']);
                    foreach ($to as $id) {
                        $letter->mailboxes()->create(['user_id'=>$id,'status'=>'pending']);
                    }
                    foreach ($cc as $id) {
                        $letter->mailboxes()->create(['user_id'=>$id,'status'=>'sent']);
                    }
                    $this->version($letter, $actor);
                    $eventId = $this->event($letter, $actor, 'sent');
                    $recipients = array_merge($to, $cc);
                    $title = $letter->relation_type === 'reply' ? 'نامه پاسخ جدید' : 'نامه جدید';
                    if ($letter->priority === Letter::PRIORITY_DIRECTIVE) {
                        $title = $letter->relation_type === 'reply' ? 'پاسخ ابلاغی جدید' : 'نامه ابلاغی جدید';
                    }
                    $notified = $this->notify($letter, $recipients, 'sent', $title, $actor, $letter->body);
                    if ($notified !== []) {
                        event(new CorrespondenceMessageSent(
                            (int) $letter->id, $eventId, (int) $actor->id, (string) $actor->name,
                            $letter->relation_type === 'reply' ? CorrespondenceMessageSent::REPLY : CorrespondenceMessageSent::LETTER,
                            $notified,
                        ));
                    }
                    if ($letter->related_letter_id) {
                        $original = $letter->related;
                        $this->event($original, $actor, 'related', ['related_letter_id'=>$letter->id, 'relation_type'=>$letter->relation_type]);
                        // Direct recipients already received a notification linking to the new letter.
                        // Other participants may only see the original letter, not the new letter's content.
                        $this->notify($original, array_diff($this->participantIds($original, $actor), $recipients),
                            'related-'.$letter->id, 'نامه مرتبط جدید', $actor);
                    }
                } elseif ($sent) {
                    $version = $this->version($letter, $actor);
                    $this->event($letter, $actor, 'edited', ['version'=>$version]);
                    $this->notify($letter, $this->participantIds($letter, $actor), 'version-'.$version, 'نسخه جدید نامه');
                }
                return $letter;
            }, 3);
        } catch (Throwable $error) {
            AttachmentStorage::discard(array_column($files, 'path'));
            throw $error;
        }
        // Duplicate submissions may have uploaded a second copy; only keep committed files.
        foreach ($files as $file) {
            if (!$letter->attachments()->where('path', $file['path'])->exists()) {
                AttachmentStorage::discard([$file['path']]);
            }
        }
        return $letter;
    }

    private function nextNumber(Letter $letter): string
    {
        $year = (int) JalaliDate::format($letter->sent_at, 'Y');
        if ($year < 1300) {
            throw new RuntimeException('Unable to resolve correspondence numbering year.');
        }
        DB::table('letter_sequences')->insertOrIgnore(['year'=>$year,'last_number'=>0]);
        DB::table('letter_sequences')->where('year', $year)->increment('last_number');
        $number = DB::table('letter_sequences')->where('year', $year)->value('last_number');
        return sprintf('%04d-M-%06d', $year, $number);
    }

    public function deleteDraft(User $actor, Letter $letter): void
    {
        DB::transaction(function () use ($actor, $letter) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'delete', $letter);
            $paths = $letter->attachments()->pluck('path')->all();
            $letter->delete();
            DB::afterCommit(fn () => AttachmentStorage::discard($paths));
        });
    }

    public function read(User $actor, Letter $letter): void
    {
        DB::transaction(function () use ($actor, $letter) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'view', $letter);
            if ($letter->mailboxes()->where('user_id', $actor->id)->whereNull('read_at')->update(['read_at'=>now()])) {
                $this->event($letter, $actor, 'read');
            }
            // Opening the letter acknowledges its existing personal alerts as well.
            SystemNotification::markAllAsReadFor($actor, $letter);
        }, 3);
    }

    public function archive(User $actor, Letter $letter, bool $archive): void
    {
        DB::transaction(function () use ($actor, $letter, $archive) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'view', $letter);
            abort_unless($letter->sent_at, 403);
            $letter->mailboxes()->where('user_id', $actor->id)->update(['archived_at'=>$archive ? now() : null]);
            ActivityLogger::logForActor($actor->id, $archive ? 'letter.archived' : 'letter.unarchived', $letter, 'بایگانی شخصی مکاتبه');
        }, 3);
    }

    public function refer(User $actor, Letter $letter, array $data): void
    {
        DB::transaction(function () use ($actor, $letter, $data) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'participate', $letter);
            abort_if((int) $letter->sender_id === (int) $actor->id && !$letter->referrals()->where('to_user_id', $actor->id)->exists(), 403);
            $targets = $this->targetIds($actor, $data['targets'], 'targets');
            $incoming = $letter->referrals()->where('to_user_id', $actor->id)->whereIn('status', ['pending','reviewing']);
            $parent = !empty($data['parent_referral_id']) ? (clone $incoming)->whereKey($data['parent_referral_id'])->firstOrFail() : $incoming->latest('id')->first();
            foreach ($targets as $id) {
                $referral = $letter->referrals()->create(['parent_referral_id'=>$parent?->id,'from_user_id'=>$actor->id,'to_user_id'=>$id,'note'=>$data['note'],'due_at'=>$data['due_at'] ?? null,'status'=>'pending']);
                $mailbox = $letter->mailboxes()->firstOrCreate(['user_id'=>$id], ['status'=>'pending']);
                // Preserve genuine legacy mailbox timestamps before resetting unread
                // for a new assignment; do not invent a read event for the sender.
                if ((int) $id !== (int) $letter->sender_id && $mailbox->read_at
                    && !$letter->events()->where('user_id', $id)->where('type', 'read')->exists()) {
                    $letter->events()->create([
                        'user_id'=>$id, 'type'=>'read',
                        'data'=>['source'=>'legacy_mailbox'], 'created_at'=>$mailbox->read_at,
                    ]);
                }
                $mailbox->update(['read_at'=>null,'archived_at'=>null,'status'=>'pending']);
                $this->event($letter, $actor, 'referred', ['referral_id'=>$referral->id,'target_id'=>$id,'note'=>$data['note'],'parent_referral_id'=>$parent?->id]);
                $this->notify($letter, [$id], 'referral-'.$referral->id, 'ارجاع جدید');
            }
        }, 3);
    }

    public function referralStatus(User $actor, Letter $letter, int $referralId, array $data): void
    {
        DB::transaction(function () use ($actor, $letter, $referralId, $data) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'participate', $letter);
            $referral = $letter->referrals()->whereKey($referralId)->firstOrFail();
            $status = $data['status'];
            $isTarget = (int) $referral->to_user_id === (int) $actor->id;
            $isSource = (int) $referral->from_user_id === (int) $actor->id;
            abort_unless(($isTarget && in_array($status, ['reviewing','answered'], true)) || ($isSource && $status === 'completed'), 403);
            $allowed = ['pending'=>['reviewing','answered'], 'reviewing'=>['answered'], 'answered'=>['completed'], 'completed'=>[]];
            if (!in_array($status, $allowed[$referral->status], true)) {
                throw ValidationException::withMessages(['status'=>'این تغییر وضعیت مجاز نیست.']);
            }
            if ($status === 'answered' && $letter->referrals()->where('parent_referral_id', $referral->id)->whereIn('status', ['pending','reviewing'])->exists()) {
                throw ValidationException::withMessages(['status'=>'ابتدا نتیجه ارجاع‌های زیرمجموعه را دریافت کنید.']);
            }
            $referral->update(['status'=>$status, 'result'=>$status === 'answered' ? $data['result'] : $referral->result]);
            // Referral-only participants should not remain in the action queue
            // once all of their assigned referrals have been answered.
            if (!$letter->recipients()->where('user_id',$referral->to_user_id)->where('kind','to')->exists()
                && (int) $letter->sender_id !== (int) $referral->to_user_id) {
                $assigned = $letter->referrals()->where('to_user_id',$referral->to_user_id);
                $mailStatus = (clone $assigned)->where('status','pending')->exists() ? 'pending'
                    : ((clone $assigned)->where('status','reviewing')->exists() ? 'reviewing'
                    : ((clone $assigned)->where('status','answered')->exists() ? 'answered' : 'completed'));
                $letter->mailboxes()->where('user_id',$referral->to_user_id)->update(['status'=>$mailStatus]);
            }
            $this->event($letter, $actor, 'referral_status', ['referral_id'=>$referral->id,'status'=>$status,'result'=>$status === 'answered' ? $data['result'] : null]);
            $this->notify($letter, [$isTarget ? $referral->from_user_id : $referral->to_user_id], 'referral-'.$referral->id.'-'.$status, $status === 'completed' ? 'تکمیل ارجاع' : 'به‌روزرسانی ارجاع');
        }, 3);
    }

    public function updateRecipients(User $actor, Letter $letter, array $to, array $cc, string $version): void
    {
        DB::transaction(function () use ($actor, $letter, $to, $cc, $version) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'updateRecipients', $letter);
            $letter->load('recipients');
            abort_unless(hash_equals($letter->recipientVersion(), $version), 409, 'گیرندگان تغییر کرده‌اند؛ نامه را دوباره باز کنید.');

            $to = array_map('intval', $to);
            $cc = array_map('intval', $cc);
            if (array_intersect($to, $cc)) {
                throw ValidationException::withMessages(['cc' => 'گیرنده اصلی نباید هم‌زمان در رونوشت باشد.']);
            }
            $before = $letter->recipients->pluck('kind', 'user_id')->all();
            $after = array_fill_keys($to, 'to') + array_fill_keys($cc, 'cc');
            $changes = array_diff_assoc($after, $before);
            $removed = array_keys(array_diff_key($before, $after));
            if ($changes === [] && $removed === []) {
                return;
            }

            $addedOrPromoted = array_filter($changes, fn ($kind, $id) => !isset($before[$id]) || $kind === 'to', ARRAY_FILTER_USE_BOTH);
            foreach (['to', 'cc'] as $kind) {
                $this->targetIds($actor, array_keys(array_filter($addedOrPromoted, fn ($value) => $value === $kind)), $kind);
            }

            $removedMailboxes = $letter->mailboxes()->whereIn('user_id', $removed)->get(['user_id','status','read_at','archived_at'])->toArray();
            $letter->recipients()->whereIn('user_id', $removed)->delete();
            $letter->mailboxes()->whereIn('user_id', $removed)->delete();

            foreach ($changes as $id => $kind) {
                $letter->recipients()->updateOrCreate(['user_id' => $id], ['kind' => $kind]);
                $mailbox = $letter->mailboxes()->firstOrNew(['user_id' => $id]);
                if (!$mailbox->exists || ($kind === 'to' && $mailbox->status === 'sent')) {
                    $mailbox->status = $kind === 'to' && !$letter->closed_at ? 'pending' : 'sent';
                } elseif ($kind === 'cc' && isset($before[$id]) && $mailbox->status === 'pending'
                    && !$letter->referrals()->where('to_user_id', $id)->whereIn('status', ['pending','reviewing'])->exists()) {
                    $mailbox->status = 'sent';
                }
                $mailbox->save();
            }

            $event = $this->event($letter, $actor, 'recipients_updated', ['before' => $before, 'after' => $after, 'removed_mailboxes' => $removedMailboxes]);
            $letter->touch();
            $this->notify($letter, array_keys($changes), 'recipients-'.$event, 'به‌روزرسانی گیرندگان نامه', $actor);
        }, 3);
    }

    public function reply(User $actor, Letter $letter, string $body, bool $shared = false): void
    {
        DB::transaction(function () use ($actor, $letter, $body, $shared) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'participate', $letter);
            abort_if($shared && $letter->related_letter_id !== null, 403);
            // BEGIN_CORRESPONDENCE_RECIPIENT_POLICY_REPLY
            $participants = $this->participantIds($letter, $actor);
            $policy = $this->recipientPolicy ??= app(RecipientPolicy::class);
            $invalid = $shared ? [] : $policy->invalidRecipientNames($actor, $participants);
            if ($invalid) {
                $names = implode('، ', array_slice($invalid, 0, 5));
                $more = count($invalid) > 5 ? ' و سایر افراد' : '';
                throw ValidationException::withMessages([
                    'body' => 'با توجه به چارت سازمانی فعلی، ارسال پاسخ برای همه مشارکت‌کنندگان این نامه مجاز نیست: '.$names.$more,
                ]);
            }
            // END_CORRESPONDENCE_RECIPIENT_POLICY_REPLY
            $event = $this->event($letter, $actor, 'reply', ['body'=>$body, 'shared'=>$shared]);
            if ((int) $letter->sender_id !== (int) $actor->id) {
                $letter->mailboxes()->where('user_id', $actor->id)->update(['status'=>'answered']);
            }
            $notified = $this->notify($letter, $this->participantIds($letter, $actor), 'reply-'.$event, 'پاسخ جدید', $actor, $body);
            if ($notified !== []) {
                event(new CorrespondenceMessageSent(
                    (int) $letter->id, $event, (int) $actor->id, (string) $actor->name,
                    CorrespondenceMessageSent::REPLY, $notified,
                ));
            }
        }, 3);
    }

    public function status(User $actor, Letter $letter, string $status): void
    {
        DB::transaction(function () use ($actor, $letter, $status) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'participate', $letter);
            abort_if((int) $letter->sender_id === (int) $actor->id, 403);
            $mailbox = $letter->mailboxes()->where('user_id', $actor->id)->firstOrFail();
            if ($mailbox->status !== $status) {
                $previous = $mailbox->status;
                $mailbox->update(['status'=>$status]);
                $this->event($letter, $actor, 'status', ['status'=>$status, 'previous'=>$previous]);
            }
        }, 3);
    }

    public function close(User $actor, Letter $letter): void
    {
        DB::transaction(function () use ($actor, $letter) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'close', $letter);
            if ($letter->referrals()->whereIn('status', ['pending','reviewing','answered'])->exists()) {
                throw ValidationException::withMessages(['status'=>'ابتدا تمام ارجاع‌ها را تکمیل کنید.']);
            }
            $letter->update(['closed_at'=>now()]);
            $this->event($letter, $actor, 'closed');
        }, 3);
    }

    private function locked(Letter $letter): Letter { return Letter::whereKey($letter->id)->lockForUpdate()->firstOrFail(); }

    /** Resolve the destination from the persisted parent, never from a browser selection. */
    private function fixedReplyRecipient(User $actor, Letter $letter, array $data): array
    {
        $parent = Letter::findOrFail($letter->related_letter_id);
        Access::authorize($actor, 'view', $parent);
        abort_unless($parent->sent_at, 403);

        $senderId = (int) $parent->sender_id;
        if ($senderId === (int) $actor->id) {
            throw ValidationException::withMessages(['to'=>'پاسخ به نامه خودتان مجاز نیست؛ از نامه تکمیلی یا اصلاحیه استفاده کنید.']);
        }

        // Accept an omitted To or the matching value from the fixed field; reject all substitutions.
        if (array_key_exists('to', $data) && array_values(array_map('intval', $data['to'])) !== [$senderId]) {
            throw ValidationException::withMessages(['to'=>'گیرنده اصلی پاسخ فقط فرستنده نامه مبنا است و قابل تغییر نیست.']);
        }

        return $this->targetIds($actor, [$senderId], 'to');
    }

    private function targetIds(User $actor, array $values, string $field): array
    {
        $ids = array_values(array_unique(array_map('intval', $values)));
        $policy = $this->recipientPolicy ??= app(RecipientPolicy::class);
        $invalid = $policy->invalidRecipientNames($actor, $ids);
        if ($invalid) {
            $names = implode('، ', array_slice($invalid, 0, 5));
            $more = count($invalid) > 5 ? ' و سایر افراد' : '';
            throw ValidationException::withMessages([
                $field => 'گیرنده انتخاب‌شده با جایگاه یا واحد سازمانی شما در چارت مطابقت ندارد: '.$names.$more,
            ]);
        }
        return $ids;
    }

    private function version(Letter $letter, User $actor): int
    {
        $version = ((int) $letter->versions()->max('version')) + 1;
        $snapshot = $letter->only(['subject','body','priority','due_at']);
        $snapshot['attachments'] = $letter->attachments()->whereNull('removed_at')->get(['id','name','size'])->toArray();
        $letter->versions()->create(['user_id'=>$actor->id,'version'=>$version,'snapshot'=>$snapshot,'created_at'=>now()]);
        return $version;
    }

    private function event(Letter $letter, User $actor, string $type, array $data = []): int
    {
        $event = $letter->events()->create(['user_id'=>$actor->id,'type'=>$type,'data'=>$data,'created_at'=>now()]);
        ActivityLogger::logForActor($actor->id, 'letter.'.$type, $letter, Letter::EVENTS[$type], ['event_id'=>$event->id]);
        return $event->id;
    }

    private function participantIds(Letter $letter, User $except): array
    {
        return $letter->mailboxes()->where('user_id','!=',$except->id)->pluck('user_id')->all();
    }

    /** @return list<int> Recipients whose native notification was newly created. */
    public function notify(Letter $letter, array $ids, string $key, string $title, ?User $actor = null, ?string $preview = null): array
    {
        // Keep one native notification path for letters, replies, referrals and reminders.
        // Only actual mailbox participants with current ERP access may receive private content.
        $targets = Eligibility::users()->whereIn('id', $ids)
            ->whereIn('id', $letter->mailboxes()->select('user_id'));
        $message = (string) $letter->number;
        if ($actor !== null) {
            $targets->where('id', '!=', $actor->id);
            $title .= ' از '.Str::limit(Str::squish((string) $actor->name), 100, '…');
            $subject = Str::limit(Str::squish((string) $letter->subject), 75, '…');
            $excerpt = Str::limit(Str::squish((string) $preview), 50, '…');
            $message = implode(' | ', array_filter([$message, $subject, $excerpt], fn ($part) => $part !== ''));
        }
        // Insert inside the letter transaction: a failed send/reply must not leave an alert.
        $notified = [];
        foreach ($targets->pluck('id') as $id) {
            $notification = $this->notifications->notifyUser((int) $id, [
                'type'=>'correspondence','title'=>$title,'message'=>$message,
                'priority'=>$letter->priority,'url'=>route('correspondence.show', $letter, false),
                'notifiable_type'=>Letter::class,'notifiable_id'=>$letter->id,
                'unique_key'=>"letter:{$letter->id}:{$key}:{$id}",
            ]);
            if ($notification?->wasRecentlyCreated) {
                $notified[] = (int) $id;
            }
        }
        return $notified;
    }
}
