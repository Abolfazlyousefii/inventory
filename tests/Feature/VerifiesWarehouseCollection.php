<?php

namespace Tests\Feature;

use App\Models\Invoice;

trait VerifiesWarehouseCollection
{
    private function collectionConfirmation(Invoice $invoice): array
    {
        $page = $this->get(route('vouchers.sales.queue.collect', $invoice->uuid))->assertOk();

        return [
            'version' => $page->viewData('version'),
            'quantities_json' => json_encode(
                $invoice->items()->pluck('quantity', 'id')->map(fn ($qty) => (int) $qty),
                JSON_THROW_ON_ERROR
            ),
        ];
    }

    private function performCollectionStep(Invoice $invoice, string $action): void
    {
        $fields = $action === 'complete-collection'
            ? $this->collectionConfirmation($invoice) + ['collection_note' => 'مطابق سند']
            : [];
        $redirect = $action === 'start-collection'
            ? route('vouchers.sales.queue.collect', $invoice->uuid)
            : route('vouchers.sales.queue');
        $this->post(route('vouchers.sales.queue.'.$action, $invoice->uuid), $fields)
            ->assertRedirect($redirect)->assertSessionHasNoErrors();
    }
}
