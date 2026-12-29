<?php

namespace App\Models;

use App\Support\ArchivedUsers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PersonnelEntry extends Model
{
    public const SOURCE_CRM = 'ariya-crm';

    public const PAYMENT_REQUESTS = ['advance' => 'مساعده پرسنل', 'expense' => 'درخواست هزینه'];
    public const PAYMENT_ARCHIVE = ['approved', 'paid'];

    public static function routePrefix(string $kind): string
    {
        return 'personnel.'.match ($kind) {
            'leave' => 'leaves',
            'report' => 'reports',
            'payment' => 'payments',
            'advance' => 'advances',
            'expense' => 'expenses',
        };
    }

    public static function inboxRoutePrefix(string $kind): string
    {
        return match ($kind) {
            'advance' => 'correspondence.advances',
            'expense' => 'correspondence.expenses',
            default => self::routePrefix($kind),
        };
    }

    protected $guarded = ['id'];

    protected $casts = ['payload' => 'array', 'start_date' => 'date', 'end_date' => 'date', 'submitted_at' => 'datetime', 'version' => 'integer'];

    public const STATUSES = ['draft' => 'پیش‌نویس', 'pending' => 'در انتظار بررسی', 'submitted' => 'ارسال‌شده', 'read' => 'بررسی‌شده', 'needs_revision' => 'نیازمند اصلاح', 'approved' => 'تأیید نهایی', 'awaiting_payment' => 'در انتظار واریز', 'paid' => 'واریز انجام شد', 'rejected' => 'ردشده', 'cancelled' => 'لغوشده'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Advances copy the employee's name into the payload. Expense payees are independent.
    public function displayBeneficiary(): ?string
    {
        $name = $this->payload['beneficiary'] ?? null;

        return $this->kind === 'advance' ? ArchivedUsers::display($this->user_id, $name) : $name;
    }

    public function scopeWhereBeneficiaryLike(Builder $query, string $term): Builder
    {
        return $query->where('payload->beneficiary', 'like', $term)
            ->where(fn (Builder $q) => $q->where('kind', '!=', 'advance')
                ->orWhereNotIn('user_id', ArchivedUsers::ids()));
    }

    public function advanceDocument(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PersonnelAccountDocument::class);
    }

    public function steps()
    {
        return $this->allSteps()->whereNull('personnel_steps.superseded_at')->whereNotIn('personnel_steps.stage',['migration_observer','rehearsal_viewer'])->whereHas('approver',fn($q)=>$q->where('show_in_organization_chart',true));
    }

    public function allSteps()
    {
        return $this->hasMany(PersonnelStep::class)->orderBy('sequence');
    }

    public function events()
    {
        return $this->hasMany(PersonnelEvent::class)->orderBy('id');
    }

    public function attachments()
    {
        return $this->hasMany(PersonnelAttachment::class);
    }

    public function label(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
