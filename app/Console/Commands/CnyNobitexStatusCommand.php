<?php

namespace App\Console\Commands;

use App\Models\CnyExchangeRate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Read-only: never prints secrets, and never calls an exchange API. */
final class CnyNobitexStatusCommand extends Command
{
    protected $signature = 'cny:nobitex-status';
    protected $description = 'Show the Nobitex CNY proxy configuration and last saved rate';

    public function handle(): int
    {
        $settingsService=app(\App\Services\CnyPricingSettings::class);
        $settings=$settingsService->current();
        $this->line('Settings version: '.$settings['version'].'; formula version: '.$settings['formula_version']);
        $this->line('Nobitex fetch enabled: '.(config('nobitex.enabled') ? 'yes' : 'no'));
        $this->line('Nobitex schedule enabled: '.($settings['auto_fetch'] ? 'yes' : 'no'));
        $this->line('Reprice schedule enabled: '.($settings['auto_apply'] ? 'yes' : 'no'));
        $this->line('USD/CNY reference: automatic Frankfurter daily publication');
        $this->line('FX publication max age: '.$settings['max_fx_age_hours'].' hours');
        $this->line('Daily slots: '.implode(', ',array_map(fn($slot)=>$slot['time'].($slot['enabled']?'':' (disabled)'),$settings['slots'])).' Asia/Tehran');
        $this->line('Next slot: '.($settingsService->next($settings,\Carbon\CarbonImmutable::now('Asia/Tehran'))?->toIso8601String()??'none'));
        $this->warn('Source is USDT/IRT, NOT a direct Chinese yuan market quote.');
        if (!Schema::hasTable('cny_exchange_rates')) {
            $this->warn('CNY rates table does not exist; run approved migrations first.');
            return self::FAILURE;
        }
        $rate = CnyExchangeRate::where('provider', 'nobitex_usdt_proxy')->where('symbol', 'cny')
            ->orderByDesc('quoted_at')->orderByDesc('id')->first();
        if (!$rate) {
            $this->warn('No accepted Nobitex-derived quote.');
        } else {
            $this->line('Last proxy rate: ID '.$rate->id.', '.$rate->rate_rial
                .' IRR/CNY, orderbook updated '.$rate->quoted_at->toIso8601String());
            $this->line('Rate freshness: '.($rate->quoted_at->gte(now()->subMinutes(
                $settings['max_rate_age_minutes'])) ? 'within limit' : 'stale'));
        }
        return self::SUCCESS;
    }
}
