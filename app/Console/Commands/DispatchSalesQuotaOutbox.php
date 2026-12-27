<?php

namespace App\Console\Commands;

use App\Services\SalesQuotaOutboxService;
use Illuminate\Console\Command;

class DispatchSalesQuotaOutbox extends Command
{
    protected $signature = 'sales-quota:dispatch-outbox {--limit=50}';
    protected $description = 'Dispatch pending sales quota SMS outbox messages.';

    public function handle(SalesQuotaOutboxService $service): int
    {
        $result = $service->dispatch(max(1, (int) $this->option('limit')));
        $this->info(sprintf('Sales quota outbox: claimed %d, sent %d, failed %d.', $result['claimed'], $result['sent'], $result['failed']));
        return self::SUCCESS;
    }
}
