<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesQuotaApproval extends Model
{
    protected $table = 'warehouse_sales_limit_approvals';

    protected $guarded = ['id'];

    protected $hidden = [
        'otp_hash', 'otp_challenge_id', 'otp_session_hash', 'otp_recipient_hash',
        'fingerprint', 'document_version', 'request_key', 'submit_version',
    ];

    protected $casts = [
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
        return (int) ($this->executive_id ?: $this->approver_id);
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
