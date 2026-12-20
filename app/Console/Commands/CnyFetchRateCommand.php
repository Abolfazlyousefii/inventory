<?php

namespace App\Console\Commands;

use App\Services\CnyPricingRunner;
use Illuminate\Console\Command;

final class CnyFetchRateCommand extends Command
{
    protected $signature = 'cny:fetch-rate';
    protected $description = 'Import one validated Nobitex-derived CNY estimate (never reprices products)';

    public function handle(CnyPricingRunner $runner): int
    {
        try {
            $result = $runner->manualFetch(null,true);
            $this->info('Nobitex-derived CNY estimate: '.$result['status'].'; ID: '.$result['rate']->id);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            // Errors contain only curated codes, never requests, URLs or secrets.
            $this->error('Nobitex fetch failed; see CNY run history.');
            return self::FAILURE;
        }
    }
}
