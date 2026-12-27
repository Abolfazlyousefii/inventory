<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Services\ReceivedChequeCollection;
use Illuminate\Http\Request;

final class InvoiceChequeCollectionController extends Controller
{
    public function __invoke(Request $request, string $uuid, Cheque $cheque, ReceivedChequeCollection $service)
    {
        $service->change($request->user(), $cheque, $request->all(), $uuid);

        return redirect()->to(route('invoices.show', $uuid).'#invoice-cheques')
            ->with('cheque_saved', ReceivedChequeCollection::SAVED);
    }
}
