<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Services\ReceivedChequeCollection;
use Illuminate\Http\Request;

final class ReceivedChequeCollectionController extends Controller
{
    public function __invoke(Request $request, Cheque $cheque, ReceivedChequeCollection $service)
    {
        $service->change($request->user(), $cheque, $request->all());

        return $request->expectsJson()
            ? response()->json(['message' => ReceivedChequeCollection::SAVED])
            : back()->with('cheque_saved', ReceivedChequeCollection::SAVED);
    }
}
