<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Services\SalesWorkflow\DispatchGuard;

trait VerifiesWarehouseDispatch
{
    private function dispatchVersion(Invoice $invoice): string
    {
        return app(DispatchGuard::class)->version($invoice->fresh());
    }

    /** Valid hand-off details, so stock and payment tests reach their own guards. */
    private function dispatchDetails(Invoice $invoice): array
    {
        return [
            'version' => $this->dispatchVersion($invoice),
            'packages' => 1,
            'address' => 'گرگان، خیابان نمونه، پلاک ۱۲',
            'address_confirmed' => '1',
        ];
    }
}
