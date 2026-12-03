<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerSatisfaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerSatisfactionImport
{
    public function run(array $snapshot): array
    {
        return DB::transaction(function () use ($snapshot) {
            $names = $snapshot['users'] ?? [];
            $users = User::get()->mapWithKeys(fn ($u) => [(string) ($u->crm_user_id ?: $u->external_crm_id) => $u->id])->all();
            $maps = Schema::hasTable('crm_import_records') ? DB::table('crm_import_records')->where('source', 'ariya-crm')->where('source_table', 'customers')->where('target_table', 'customers')->whereNotNull('target_id')->pluck('target_id', 'source_id')->all() : [];
            $existingCustomers = Customer::withTrashed()->pluck('id')->flip();
            $new = 0;
            $unlinked = 0;
            foreach ($snapshot['rows'] as $row) {
                $legacy = (int) $row['id'];
                if (CustomerSatisfaction::where('legacy_id', $legacy)->exists()) {
                    continue;
                }
                $customerId = $maps[$row['customer_id'] ?? 0] ?? null;
                if (! $customerId || ! $existingCustomers->has($customerId)) {
                    $customerId = null;
                    $unlinked++;
                }
                $answers = $row;
                foreach (['id', 'customer_id', 'created_by_user_id', 'customer_seller_user_id', 'customer_name', 'customer_family', 'customer_phone', 'submitted_at', 'created_at', 'updated_at', 'purchase_status'] as $key) {
                    unset($answers[$key]);
                }
                if (is_string($answers['support_positive_features'] ?? null)) {
                    $answers['support_positive_features'] = json_decode($answers['support_positive_features'], true) ?? [];
                }
                $answers['assigned_name'] = $names[$row['assigned_to_user_id'] ?? 0] ?? null;
                CustomerSatisfaction::create(['legacy_id' => $legacy, 'customer_id' => $customerId, 'created_by' => $users[$row['created_by_user_id'] ?? 0] ?? null, 'customer_name' => trim(($row['customer_name'] ?? '').' '.($row['customer_family'] ?? '')) ?: 'مشتری قدیمی', 'customer_phone' => $row['customer_phone'] ?? null, 'creator_name' => $names[$row['created_by_user_id'] ?? 0] ?? null, 'seller_name' => $names[$row['customer_seller_user_id'] ?? 0] ?? null, 'submitted_at' => $row['submitted_at'] ?: substr($row['created_at'], 0, 10), 'purchase_status' => $row['purchase_status'] ?? null, 'answers' => $answers, 'legacy_payload' => $row, 'created_at' => $row['created_at'], 'updated_at' => $row['updated_at']]);
                $new++;
            }

            return ['imported' => $new, 'unlinked' => $unlinked, 'total' => CustomerSatisfaction::count()];
        });
    }
}
