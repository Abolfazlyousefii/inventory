<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class StocktakeCatalogWarnings
{
    /**
     * Current catalog and purchasing information. These flags never affect
     * stock calculations or the decision to apply a physical count.
     */
    public function forVariants(array $ids): array
    {
        $warnings = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $bought = DB::table('purchase_items as i')->join('purchases as p', 'p.id', '=', 'i.purchase_id')
                ->whereIn('i.product_variant_id', $chunk)->where('i.quantity', '>', 0)
                ->distinct()->pluck('i.product_variant_id')->flip();
            $statusDocuments = DB::table('product_deactivation_document_items as i')
                ->join('product_deactivation_documents as d', 'd.id', '=', 'i.document_id')
                ->whereIn('i.variant_id', $chunk)->orderByDesc('i.id')
                ->get(['i.variant_id', 'i.action_type', 'd.document_number', 'd.reason_type', 'd.reason_text'])
                ->unique('variant_id')->keyBy('variant_id');
            $variants = DB::table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->whereIn('v.id', $chunk)
                ->get(['v.id', 'v.sell_price', 'v.is_active', 'v.sales_enabled', 'p.is_sellable', 'p.bundle_archived_at']);

            foreach ($variants as $variant) {
                $labels = [];
                if (! $bought->has($variant->id)) {
                    $labels[] = 'بدون خرید ثبت‌شده';
                }
                if ((int) $variant->sell_price <= 0) {
                    $labels[] = 'قیمت فروش صفر';
                }
                if (! $variant->is_active || ! $variant->sales_enabled || ! $variant->is_sellable || $variant->bundle_archived_at) {
                    $status = $statusDocuments->get($variant->id);
                    $message = 'فروش غیرفعال';
                    if ($status?->action_type === 'deactivate') {
                        $reason = $status->reason_text ?: match ($status->reason_type) {
                            'sales_stopped' => 'توقف فروش',
                            'supplier_ended' => 'پایان تأمین',
                            default => '',
                        };
                        $message .= ' · '.$status->document_number.($reason !== '' ? ' · '.$reason : '');
                    }
                    $labels[] = $message;
                }
                $warnings[$variant->id] = $labels;
            }
        }

        return $warnings;
    }
}
