<?php

namespace App\Services\Correspondence;

use App\Models\Letter;
use App\Models\LetterReferral;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\ActivityLogger;
use App\Support\JalaliDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class LetterService
{
    public function __construct(private NotificationService $notifications) {}

    public function save(User $actor, array $data, ?Letter $existing = null): Letter
    {
        $files = [];
        try {
            foreach ($data['attachments'] ?? [] as $file) {
                $path = $file->store('correspondence', 'local');
                if (!$path) {
                    throw new RuntimeException('Unable to store correspondence attachment.');
                }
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
                    $to = $this->targetIds($actor, $data['to'] ?? [], 'to');
                    $cc = $this->targetIds($actor, $data['cc'] ?? [], 'cc');
                    if (array_intersect($to, $cc)) {
                        throw ValidationException::withMessages(['cc'=>'گیرنده اصلی نباید هم‌زمان در رونوشت باشد.']);
                    }
                    if ($sending && !$to) {
                        throw ValidationException::withMessages(['to'=>'حداقل یک گیرنده اصلی انتخاب کنید.']);
                    }
                    if (!$letter->exists && !empty($data['related_letter_id'])) {
                        $related = Letter::findOrFail($data['related_letter_id']);
                        Access::authorize($actor, 'view', $related);
                        abort_unless($related->sent_at, 403);
                        $letter->related_letter_id = $related->id;
                        $letter->relation_type = $data['relation_type'];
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
                    DB::afterCommit(fn () => Storage::disk('local')->delete($discarded));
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
                    $this->event($letter, $actor, 'sent');
                    $recipients = array_merge($to, $cc);
                    $this->notify($letter, $recipients, 'sent', $letter->relation_type === 'reply' ? 'نامه پاسخ جدید' : 'نامه جدید', $actor, $letter->body);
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
            Storage::disk('local')->delete(array_column($files, 'path'));
            throw $error;
        }
        // Duplicate submissions may have uploaded a second copy; only keep committed files.
        foreach ($files as $file) {
            if (!$letter->attachments()->where('path', $file['path'])->exists()) {
                Storage::disk('local')->delete($file['path']);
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
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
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

    public function reply(User $actor, Letter $letter, string $body): void
    {
        DB::transaction(function () use ($actor, $letter, $body) {
            $letter = $this->locked($letter);
            Access::authorize($actor, 'participate', $letter);
            $event = $this->event($letter, $actor, 'reply', ['body'=>$body]);
            if ((int) $letter->sender_id !== (int) $actor->id) {
                $letter->mailboxes()->where('user_id', $actor->id)->update(['status'=>'answered']);
            }
            $this->notify($letter, $this->participantIds($letter, $actor), 'reply-'.$event, 'پاسخ جدید', $actor, $body);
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

    private function targetIds(User $actor, array $values, string $field): array
    {
        $ids = array_values(array_unique(array_map('intval', $values)));
        if (in_array((int) $actor->id, $ids, true) || Eligibility::users()->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages([$field=>'فقط کاربران فعال دارای دسترسی به نرم‌افزار داخلی (به‌جز خودتان) قابل انتخاب هستند.']);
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

    public function notify(Letter $letter, array $ids, string $key, string $title, ?User $actor = null, ?string $preview = null): void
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
        foreach ($targets->pluck('id') as $id) {
            $this->notifications->notifyUser((int) $id, [
                'type'=>'correspondence','title'=>$title,'message'=>$message,
                'priority'=>$letter->priority,'url'=>route('correspondence.show', $letter, false),
                'notifiable_type'=>Letter::class,'notifiable_id'=>$letter->id,
                'unique_key'=>"letter:{$letter->id}:{$key}:{$id}",
            ]);
        }
    }
}
