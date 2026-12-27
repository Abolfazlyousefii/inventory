<?php

namespace App\Http\Controllers;

use App\Models\PreinvoiceOrder;
use App\Services\SalesDocumentAccessService;
use App\Services\SalesPrintDocumentService;
use Illuminate\Http\Request;

class ArchiveController extends Controller
{
    public function showPreinvoice(string $uuid, Request $request, SalesPrintDocumentService $printService)
    {
        $order = PreinvoiceOrder::query()
            ->with([
                'items.product',
                'items.variant.modelList',
                'items.variant.color',
                'creator:id,name',
                'warehouseReviewer:id,name',
                'shippingMethod:id,name,price',
                'reviews.user:id,name',
                'activityLogs.user:id,name',
                'invoice:id,uuid,preinvoice_order_id,status,created_at,document_date',
            ])
            ->where('uuid', $uuid)
            ->firstOrFail();

        if ($request->routeIs('preinvoice.print') || $request->has('print') || $request->has('mode')) {
            // This route is also linked from warehouse review. Its pick slip never carries ledger or banking data.
            $access = app(SalesDocumentAccessService::class);
            $user = $request->user();
            $customerCopy = $request->query('mode', $request->query('print')) !== 'warehouse'
                && ($access->isPreinvoiceOwner($order, $user) || $access->isManager($user) || $access->isFinance($user));
            $printData = $printService->preinvoiceData($order, $customerCopy ? 'customer' : 'warehouse');

            return view('prints.invoice', compact('printData'));
        }

        if ($order->invoice?->uuid) {
            return redirect()
                ->route('invoices.show', $order->invoice->uuid)
                ->with('warning', 'صفحه آرشیو پیش‌فاکتور در نسخه جدید حذف شده است. اطلاعات این سند از صفحه فاکتور قابل مشاهده است.');
        }

        return redirect()
            ->route('preinvoice.my.index')
            ->with('warning', 'صفحه آرشیو پیش‌فاکتور در نسخه جدید غیرفعال است.');
    }

    /** Keep old bookmarks, but use the same access checks and templates as the invoice list. */
    public function showInvoice(string $uuid, Request $request)
    {
        if ($request->has('print') || $request->has('mode')) {
            return redirect()->route('invoices.print', [
                'uuid' => $uuid,
                'mode' => $request->query('mode', $request->query('print')) === 'customer' ? 'customer' : 'warehouse',
            ]);
        }

        return redirect()->route('invoices.show', $uuid);
    }
}
