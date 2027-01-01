<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesQuotaApproval extends Model
{
    protected $table = 'warehouse_sales_limit_approvals';

    protected $guarded = ['id'];

    protected $hidden = [
        'otp_hash', 'otp_challenge_id', 'otp_session_hash', 'otp_recipient_hash', 'delegate_otp',
        'fingerprint', 'document_version', 'request_key', 'submit_version', 'emergency_reason',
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

    public function isEmergencyDecision(): bool
    {
        return $this->emergency_reason !== null;
    }

    /** A recorded decision remains valid after an access rotation. Never count a referral as approval. */
    public function hasVerifiedDecision(): bool
    {
        if ($this->isEmergencyDecision()) {
            $actor = (int) $this->approved_by;
            return $this->requiresExecutive() && $this->executive_id && $this->forwarded_at
                && (int) $this->forwarded_by === $this->managerReviewerId()
                && $actor > 0 && $actor === (int) $this->decided_by
                && !in_array($actor, [(int) $this->executive_id, (int) $this->approver_id,
                    (int) $this->requester_id, (int) $this->seller_id], true)
                && $this->otp_verified_at === null && $this->system_approved_at && $this->decided_at
                && $this->system_approved_at->equalTo($this->decided_at)
                && $this->forwarded_at->lte($this->decided_at)
                && mb_strlen(trim($this->emergency_reason)) >= 5 && mb_strlen($this->emergency_reason) <= 1500;
        }
        if ($this->system_approved_at === null) return $this->otp_verified_at !== null;

        $actor = (int) $this->approved_by;
        if ($this->otp_verified_at !== null || !$this->decided_at || !$this->system_approved_at->equalTo($this->decided_at)
            || $actor <= 0 || $actor !== (int) $this->decided_by || $actor !== $this->currentReviewerId()
            || in_array($actor, [(int) $this->requester_id, (int) $this->seller_id], true)
            || $this->requiresExecutive() !== (bool) $this->executive_id) return false;

        if (!$this->executive_id) {
            return !$this->forwarded_at && !$this->forwarded_by
                && (!$this->manager_delegate_id || $actor !== (int) $this->approver_id);
        }

        return $this->forwarded_at && $this->forwarded_at->lte($this->decided_at)
            && (int) $this->forwarded_by === $this->managerReviewerId()
            && !in_array($actor, [(int) $this->approver_id, $this->managerReviewerId()], true);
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
