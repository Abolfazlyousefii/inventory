<?php

namespace App\Console\Commands;

use App\Services\SalesQuotaApprovalService;
use Illuminate\Console\Command;

class ExpireSalesQuotaRequests extends Command
{
    protected $signature = 'sales-quota:expire-requests';
    protected $description = 'Expire and reconcile stale weekly sales quota approval requests.';

    public function handle(SalesQuotaApprovalService $service): int
    {
        $count = $service->expire();
        $this->info("Sales quota requests reconciled: {$count}");
        return self::SUCCESS;
    }
}
