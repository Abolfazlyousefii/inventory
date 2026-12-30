<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Fluent;

class SalesQuotaApproval extends Model
{
    protected $table = 'warehouse_sales_limit_approvals';

    protected $guarded = ['id'];

    protected $hidden = [
        'otp_hash', 'otp_challenge_id', 'otp_session_hash', 'otp_recipient_hash', 'delegate_otp',
        'fingerprint', 'document_version', 'request_key', 'submit_version',
    ];

    protected $casts = [
        'delegate_otp' => 'array',
        'items_snapshot' => 'array',
        'approved_items_snapshot' => 'array',
        'document_snapshot' => 'array',
        'requested_at' => 'datetime',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
        'approval_expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'forwarded_at' => 'datetime',
        'auto_submitted_at' => 'datetime',
        'otp_expires_at' => 'datetime',
        'otp_sent_at' => 'datetime',
        'otp_verified_at' => 'datetime',
        'system_approved_at' => 'datetime',
        'otp_last_sent_at' => 'datetime',
        'rule_version' => 'integer',
        'version' => 'integer',
        'otp_attempts' => 'integer',
        'otp_send_count' => 'integer',
    ];

    public function requiresExecutive(): bool
    {
        return in_array('absolute_limit', array_column($this->items_snapshot ?? [], 'result'), true);
    }

    public function currentReviewerId(): int
    {
        return (int) ($this->executive_id ?: $this->managerReviewerId());
    }

    public function managerReviewerId(): int
    {
        return (int) ($this->manager_delegate_id ?? $this->approver_id);
    }

    /** A recorded decision remains valid after an access rotation. Never count a referral as approval. */
    public function hasVerifiedDecision(): bool
    {
        if ($this->system_approved_at === null) return $this->otp_verified_at !== null;

        return $this->otp_verified_at === null && !$this->executive_id && !$this->requiresExecutive()
            && (int) $this->manager_delegate_id > 0
            && (int) $this->approved_by === (int) $this->manager_delegate_id
            && !in_array((int) $this->manager_delegate_id, [
                (int) $this->approver_id, (int) $this->requester_id, (int) $this->seller_id,
            ], true)
            && $this->decided_at !== null && $this->system_approved_at->equalTo($this->decided_at);
    }

    /** Existing manager and executive codes keep their original columns and expiry. */
    public function otpFor(int $userId): self|Fluent
    {
        if ($userId === (int) ($this->executive_id ?: $this->approver_id)) return $this;

        $data = $this->delegate_otp ?? [];
        if (($data['user_id'] ?? null) !== $userId) return new Fluent();
        foreach (['otp_last_sent_at', 'otp_expires_at', 'otp_sent_at'] as $field) {
            if (isset($data[$field])) $data[$field] = $this->asDateTime($data[$field]);
        }
        return new Fluent($data);
    }

    /** Only called under this request's row lock. Neither reviewer replaces the other's code. */
    public function saveOtpFor(int $userId, array $fields): void
    {
        if ($userId === (int) ($this->executive_id ?: $this->approver_id)) {
            $this->update($fields);
            return;
        }
        $data = $this->delegate_otp ?? [];
        if (($data['user_id'] ?? null) !== $userId) $data = ['user_id' => $userId];
        foreach ($fields as $key => $value) {
            $data[$key] = $value instanceof \DateTimeInterface ? $value->getTimestamp() : $value;
        }
        $this->update(['delegate_otp' => $data]);
    }

    public function forwardedBy()
    {
        return $this->belongsTo(User::class, 'forwarded_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function order()
    {
        return $this->belongsTo(PreinvoiceOrder::class, 'preinvoice_order_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
