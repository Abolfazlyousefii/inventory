<?php

namespace App\Services\Personnel;

use App\Models\PersonnelEntry;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\Jalalian;

class PersonnelWorkflow
{
    public function __construct(private OrganizationHierarchy $hierarchy, private PersonnelAccess $access) {}

    public function leaveData(User $author, array $data): array
    {
        $start = PersonnelDates::parse($data['start_date'], 'start_date');
        $end = PersonnelDates::parse($data['end_date'], 'end_date');
        $hourly = $data['leave_unit'] === 'ساعتی';
        $from = $hourly ? PersonnelDates::digits($data['start_time'] ?? '') : '00:00';
        $to = $hourly ? PersonnelDates::digits($data['end_time'] ?? '') : '23:59';
        if ($end->lt($start)) {
            $this->invalid('end_date', 'پایان مرخصی نباید قبل از شروع باشد.');
        }
        if ($hourly && (! $start->isSameDay($end) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $from) || ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $to) || $to <= $from)) {
            $this->invalid('end_time', 'مرخصی ساعتی باید در همان روز و با ساعت پایان بعد از شروع باشد.');
        }
        if ($hourly && ! in_array($data['leave_type'], ['اضطراری', 'ماموریت'], true)) {
            $this->invalid('leave_type', 'مرخصی ساعتی فقط از نوع اضطراری است؛ مأموریت جداگانه ثبت می‌شود.');
        }
        if ($data['leave_type'] === 'اضطراری' && ! $hourly) {
            $this->invalid('leave_unit', 'مرخصی اضطراری فقط به صورت ساعتی است.');
        }
        if ($data['leave_type'] === 'استحقاقی' && ! $hourly && $start->lt(now()->startOfDay()->addDays(2))) {
            $this->invalid('start_date', 'مرخصی استحقاقی روزانه باید حداقل دو روز تقویمی زودتر ثبت شود؛ ساعت ثبت ملاک نیست.');
        }
        $substitute = null;
        if (! empty($data['substitute_user_id'])) {
            $substitute = User::find($data['substitute_user_id']);
            if (! $substitute || $substitute->id === $author->id || ! PersonnelAccess::active($substitute) || $substitute->department !== $author->department || ! $this->access->canUse($substitute, 'leave')) {
                $this->invalid('substitute_user_id', 'جایگزین باید فرد دیگری از همین واحد، فعال و دارای دسترسی مرخصی باشد.');
            }
        }
        if (filled($author->department) && ! $substitute) {
            $this->invalid('substitute_user_id', 'انتخاب جایگزین از همین واحد الزامی است.');
        }
        $minutes = $hourly ? (int) $start->copy()->setTimeFromTimeString($from)->diffInMinutes($end->copy()->setTimeFromTimeString($to)) : 0;
        if ($data['leave_type'] === 'اضطراری') {
            $month = Jalalian::fromCarbon($start);
            $monthStart = (new Jalalian($month->getYear(), $month->getMonth(), 1))->toCarbon()->startOfDay();
            $monthEnd = Jalalian::fromCarbon($monthStart)->addMonths(1)->toCarbon()->startOfDay();
            $previous = PersonnelEntry::where('kind', 'leave')->where('user_id', $author->id)->where('status', '!=', 'cancelled')->where('payload->leave_type', 'اضطراری');
            if ((clone $previous)->where('start_date', '>=', $monthStart)->where('start_date', '<', $monthEnd)->count() >= 3) {
                $this->invalid('leave_type', 'سهمیه سه درخواست اضطراری این ماه شمسی تکمیل شده است؛ درخواست ردشده هم شمرده می‌شود.');
            }
            $used = (clone $previous)->whereDate('start_date', $start)->get()->sum(fn ($entry) => (int) ($entry->payload['minutes'] ?? 0));
            if ($minutes > 240 || $used + $minutes > 240) {
                $this->invalid('end_time', 'مجموع مرخصی اضطراری یک روز حداکثر چهار ساعت است.');
            }
        }
        $overlaps = PersonnelEntry::where('kind', 'leave')->where('user_id', $author->id)->whereIn('status', ['pending', 'approved'])->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->get();
        foreach ($overlaps as $entry) {
            $old = $entry->payload;
            if (! $hourly || ($old['leave_unit'] ?? 'روزانه') !== 'ساعتی' || ($from < ($old['end_time'] ?? '23:59') && $to > ($old['start_time'] ?? '00:00'))) {
                $this->invalid('start_date', 'این بازه با یک مرخصی فعال قبلی هم‌پوشانی دارد.');
            }
        }

        return ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'description' => $data['reason'] ?? null, 'title' => $data['leave_type'].' '.$data['leave_unit'], 'payload' => ['leave_type' => $data['leave_type'], 'leave_unit' => $data['leave_unit'], 'start_time' => $from, 'end_time' => $to, 'minutes' => $minutes, 'substitute_user_id' => $substitute?->id, 'days' => $hourly ? 0 : (int) $start->diffInDays($end) + 1, 'mission_destination' => $data['leave_type'] === 'ماموریت' ? trim($data['mission_destination']) : null, 'mission_subject' => $data['leave_type'] === 'ماموریت' ? trim($data['mission_subject']) : null]];
    }

    public function snapshot(PersonnelEntry $entry, User $author): void
    {
        try {
            $chain = isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind])
                ? $this->paymentChain($author)
                : $this->hierarchy->workflowChain($author);
        } catch (\DomainException $e) {
            $this->invalid('organization', $e->getMessage());
        }
        $route = [];
        if ($entry->kind === 'leave' && ! empty($entry->payload['substitute_user_id'])) {
            $substitute = User::find($entry->payload['substitute_user_id']);
            // A substitute who is also the first responsible manager approves once,
            // with manager review permission; never replace that authority with leave-use.
            if (! $substitute || (int) $chain->first()?->id !== (int) $substitute->id) {
                $route[] = ['substitute', $substitute];
            }
        }
        foreach ($chain as $manager) {
            $route[] = [$manager->organization_level ?: 'manager', $manager];
        }
        $offset = (int) $entry->allSteps()->max('sequence');
        $seen = [];
        foreach ($route as $index => [$stage,$manager]) {
            if (! $manager || ! $manager->show_in_organization_chart || $manager->id === $author->id || isset($seen[$manager->id])) {
                $this->invalid('organization', 'مسیر تأیید تکراری یا شامل خود درخواست‌کننده است.');
            }
            $seen[$manager->id] = true;
            $allowed = $stage === 'substitute' ? $this->access->canUse($manager, 'leave') : $this->access->canReview($manager, $entry->kind);
            if (! $allowed) {
                $this->invalid('organization', 'دسترسی لازم برای «'.$manager->name.'» در مرحله «'.$stage.'» تعیین نشده است؛ مدیر سامانه باید آن را تنظیم کند.');
            }
            $entry->steps()->create(['sequence' => $offset + $index + 1, 'stage' => $stage, 'approver_id' => $manager->id, 'approver_name' => $manager->name, 'status' => $entry->kind === 'report' ? 'watching' : ($index === 0 ? 'pending' : 'waiting')]);
        }
    }

    private function paymentChain(User $author): Collection
    {
        if ($author->organization_level !== 'executive_manager') {
            $chain = $this->hierarchy->workflowChain($author);
            if ($author->organization_level === 'staff' && in_array($chain->first()?->organization_level, ['internal_manager','executive_manager'], true)) {
                throw new \DomainException('برای این درخواست ابتدا سرپرست یا مدیر واحد را در چارت مشخص کنید.');
            }

            return $chain;
        }

        $approver = $this->hierarchy->managerChain($author)->firstWhere('organization_level', 'ceo');
        if (! $approver || ! $approver->show_in_organization_chart || ! PersonnelAccess::active($approver)) {
            throw new \DomainException('مسئول فعال تأیید پرداخت در مسیر سازمانی شما مشخص نشده است.');
        }

        return collect([$approver]);
    }

    public function reportSubmit(PersonnelEntry $entry, User $author): void
    {
        if (! $author->hasPermission('personnel.reports.submit_multiple') && PersonnelEntry::where('kind', 'report')->where('user_id', $author->id)->whereKeyNot($entry->id)->whereDate('submitted_at', today())->exists()) {
            $this->invalid('description', 'امکان ارسال بیش از یک گزارش در روز وجود ندارد.');
        }
        if (! $entry->steps()->exists()) {
            $this->snapshot($entry, $author);
        }
        $entry->status = 'submitted';
        $entry->submitted_at ??= now();
    }

    public function event(PersonnelEntry $entry, User $actor, string $action, ?string $body = null, array $meta = []): void
    {
        $entry->events()->create(['actor_id' => $actor->id, 'action' => $action, 'body' => $body, 'meta' => $meta]);
    }

    public function notify(PersonnelEntry $entry, array $recipients): void
    {
        $eventId = $entry->events()->reorder()->max('id');
        foreach (array_unique($recipients) as $id) {
            $title = 'به‌روزرسانی درخواست پرسنلی';
            $message = 'برای مشاهده جزئیات به پرسنل و همکاری مراجعه کنید.';
            if ($entry->kind === 'leave') {
                $authorName = $entry->user?->name ?: 'همکار';
                $step = $entry->steps()->where('status', 'pending')->where('approver_id', $id)->first();
                $title = $step ? ($step->stage === 'substitute' ? 'تأیید جایگزینی برای '.$authorName : 'درخواست تأیید '.$entry->title) : 'وضعیت '.$entry->title;
                $message = $authorName.' · '.PersonnelDates::display($entry->start_date).' تا '.PersonnelDates::display($entry->end_date);
                if (($entry->payload['leave_unit'] ?? '') === 'ساعتی') $message .= ' · '.$entry->payload['start_time'].' تا '.$entry->payload['end_time'];
                $message .= $step ? ' · منتظر تصمیم شما' : ' · '.$entry->label();
            } elseif (isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind])) {
                $title = $entry->title;
                $message = match ($entry->status) {
                    'awaiting_payment' => (int) $id === (int) $entry->steps()->where('stage', 'payout')->value('approver_id')
                        ? 'تأیید نهایی انجام شد. پس از واریز، انجام آن را در کارتابل ثبت کنید.'
                        : 'درخواست شما تأیید نهایی شد و در انتظار واریز است.',
                    'paid' => 'انجام واریز ثبت شد و درخواست به بایگانی رفت.',
                    default => 'وضعیت درخواست '.$entry->label().' است. جزئیات در کارتابل شما قرار دارد.',
                };
            }
            app(NotificationService::class)->notifyUserAfterCommit($id, 'personnel.workflow', $title, $message, route(PersonnelEntry::inboxRoutePrefix($entry->kind).'.show', $entry->id), [
                'notifiable_type' => PersonnelEntry::class, 'notifiable_id' => $entry->id,
                'unique_key' => 'personnel-event:'.$entry->id.':'.$eventId,
            ]);
        }
    }

    /** Called under the entry lock. Keep the executive's approval and its timestamp intact. */
    public function queuePayment(PersonnelEntry $entry): User
    {
        $steps = $entry->allSteps()->whereNull('superseded_at')->get();
        if (! isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind]) || $entry->status !== 'approved'
            || ! in_array($steps->last()?->stage, ['executive_manager', 'ceo'], true)
            || $steps->contains(fn ($step) => $step->status !== 'approved' || ! $step->decided_at)) {
            $this->invalid('organization', 'مراحل تأیید نهایی پرداخت کامل نیست.');
        }

        // Prefer the manager recorded on the request. Management requests can skip that step.
        $assigned = $steps->firstWhere('stage', 'internal_manager');
        $managers = User::query()->where('organization_level', 'internal_manager')
            ->where('show_in_organization_chart', true)->where('is_active', true)->where('can_access_erp', true)
            ->when($assigned, fn ($q) => $q->whereKey($assigned->approver_id))
            ->limit(2)->get();
        if ($managers->count() !== 1 || ! $this->access->canReview($managers->first(), 'payment')) {
            $this->invalid('organization', 'مسئول فعال و مجاز ثبت واریز در چارت مشخص نیست. مسیر مدیر داخلی را بررسی کنید.');
        }
        $payer = $managers->first();
        $entry->allSteps()->create([
            'sequence' => (int) $entry->allSteps()->max('sequence') + 1,
            'stage' => 'payout', 'approver_id' => $payer->id, 'approver_name' => $payer->name, 'status' => 'pending',
        ]);
        $entry->status = 'awaiting_payment';

        return $payer;
    }

    public function decide(PersonnelEntry $entry, User $actor, string $action, int $version, ?string $reason,
        ?int $advanceAccountLinkId = null, ?string $advancePayoutPeriod = null): PersonnelEntry
    {
        return DB::transaction(function () use ($entry, $actor, $action, $version, $reason, $advanceAccountLinkId, $advancePayoutPeriod) {
            $entry = PersonnelEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            abort_if($entry->version !== $version, 409, 'اطلاعات درخواست تغییر کرده است؛ فهرست را تازه کنید.');
            $recipients = [$entry->user_id];
            $meta = [];
            if ($action === 'paid') {
                abort_unless($this->access->canRecordPayment($actor, $entry), 403);
                $step = $entry->steps()->where('stage', 'payout')->where('status', 'pending')
                    ->where('approver_id', $actor->id)->lockForUpdate()->sole();
                $step->update(['status' => 'paid', 'decided_at' => now()]);
                if ($entry->kind === 'advance') {
                    $meta = app(AdvancePosting::class)->record($entry, $step, $actor, $advanceAccountLinkId, $advancePayoutPeriod);
                }
                $entry->status = 'paid';
            } elseif ($action === 'cancel') {
                abort_unless($entry->user_id === $actor->id && $this->access->canUse($actor, $entry->kind) && $entry->status === 'pending', 403);
                $entry->steps()->whereIn('status', ['pending', 'waiting'])->update(['status' => 'cancelled']);
                $entry->status = 'cancelled';
            } else {
                abort_unless(in_array($action, ['approve', 'reject'], true) && $entry->status === 'pending' && $this->access->decide($actor, $entry), 403);
                $legacyPool = $entry->source === PersonnelEntry::SOURCE_CRM && ($entry->payload['crm_approval_route'] ?? null) === 'legacy';
                $step = $entry->steps()->where('status', 'pending')->when($legacyPool, fn ($q) => $q->where('stage', 'legacy_pool')->where('approver_id', $actor->id))->firstOrFail();
                $step->update(['status' => $action === 'approve' ? 'approved' : 'rejected', 'decided_at' => now()]);
                if ($legacyPool) $entry->steps()->where('status', 'pending')->update(['status' => 'cancelled']);
                if ($action === 'reject') {
                    if (! filled($reason)) {
                        $this->invalid('body', 'علت رد درخواست را بنویسید.');
                    }
                    $entry->steps()->where('status', 'waiting')->update(['status' => 'cancelled']);
                    $entry->status = 'rejected';
                } else {
                    $next = $entry->steps()->where('status', 'waiting')->first();
                    if ($next) {
                        $next->update(['status' => 'pending']);
                        $recipients[] = $next->approver_id;
                    } else {
                        $entry->status = 'approved';
                        if (isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind])) {
                            $recipients[] = $this->queuePayment($entry)->id;
                        }
                    }
                }
            }
            $entry->version++;
            $entry->save();
            $this->event($entry, $actor, $action, $reason, $meta);
            $this->notify($entry, $recipients);

            return $entry;
        });
    }

    private function invalid(string $key,string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
