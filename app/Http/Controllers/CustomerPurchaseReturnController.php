<?php
namespace App\Http\Controllers;
use App\Models\{Customer, SalesReturnDocument};
use App\Services\{CustomerPurchaseReturnService, SalesReturnService, SimpleSalesReturnEditService};
use App\Support\{InboundReviewVersion, SalesReturnVoidAccess};
use App\Support\{PageAccessCatalog,PermissionCatalog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerPurchaseReturnController extends Controller
{
    private function authorizeAccess(Request $r,bool $write=false): void
    {
        abort_unless(PageAccessCatalog::userCanRoute($r->user(),'vouchers.return-from-sale.create') && PermissionCatalog::userHasPermission($r->user(),$write?'sales_returns.create':'sales_returns.view'),403);
    }
    private function selections(Request $r): array
    {
        return $r->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.invoice_item_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1|max:1000000',
            'items.*.condition' => 'required|in:healthy,damaged',
            'items.*.warehouse_id' => 'required|integer|exists:warehouses,id',
        ], ['items.*.invoice_item_id.required' => 'فاکتور مرجع هر قلم را انتخاب کنید. اگر فرم از قبل باز بوده، صفحه را تازه کنید.']);
    }
    public function index(Customer $customer,Request $r,CustomerPurchaseReturnService $service)
    {
        $this->authorizeAccess($r);$filters=$r->validate(['q'=>'nullable|string|max:100','category_id'=>'nullable|integer|exists:categories,id','page'=>'nullable|integer|min:1']);return response()->json($service->catalogue($customer->id,$filters));
    }
    public function preview(Customer $customer,Request $r,CustomerPurchaseReturnService $service)
    {
        $this->authorizeAccess($r);$data=$this->selections($r);return response()->json($service->allocate($customer->id,$data['items']));
    }
    public function store(Customer $customer,Request $r,CustomerPurchaseReturnService $service)
    {
        $this->authorizeAccess($r,true);$data=$this->selections($r)+$r->validate(['request_key'=>'required|uuid','version'=>'required|string|size:64','action'=>'required|in:draft,apply']);
        if($data['action']==='apply')abort_unless(PermissionCatalog::userHasPermission($r->user(),'sales_returns.apply'),403);
        return response()->json(['documents'=>$service->save($customer->id,$data,$r->user()->id)]);
    }

    public function update(Customer $customer, SalesReturnDocument $document, Request $request, CustomerPurchaseReturnService $purchases, SalesReturnService $returns)
    {
        $this->authorizeAccess($request, true);
        $user = $request->user();
        abort_unless($document->hasMultipleSourceInvoices() && (int) $document->customer_id === (int) $customer->id, 404);
        $draft = $document->isDraft();
        $route = $document->isApplied() ? 'vouchers.return-from-sale.applied.update' : 'vouchers.return-from-sale.update';
        abort_unless(PageAccessCatalog::userCanRoute($user, $route)
            && ($draft || ($document->isPendingWarehouse() && PageAccessCatalog::userCanRoute($user, 'vouchers.return-from-sale.cancel'))
                || ($document->isApplied() && SalesReturnVoidAccess::allowed($user, false))), 403);
        $inputs = $this->selections($request) + $request->validate([
            'document_version' => 'required|string|size:64',
            'adjustment_reason' => $draft ? 'nullable|string|max:1000' : 'required|string|min:3|max:1000',
        ]);
        $saved = DB::transaction(function () use ($document, $customer, $inputs, $user, $draft, $purchases, $returns) {
            $locked = SalesReturnDocument::lockForUpdate()->findOrFail($document->id);
            if (! hash_equals(InboundReviewVersion::token($locked), $inputs['document_version'])) {
                throw ValidationException::withMessages(['document_version' => 'سند تغییر کرده است. صفحه را تازه کنید.']);
            }
            Customer::lockForUpdate()->findOrFail($customer->id);
            $allocation = $purchases->allocate($customer->id, $inputs['items'], $locked->id);
            $data = $purchases->draftData($customer->id, $allocation['groups']);

            return $draft
                ? $returns->updateDraft($locked, $data + ['return_flow' => $locked->return_flow], $user->id)
                : app(SimpleSalesReturnEditService::class)->replace($locked, $data, $user->id, $inputs['adjustment_reason'], $inputs['document_version']);
        }, 3);

        return redirect()->route('vouchers.return-from-sale.show', $saved)->with('success', 'تغییرات سند برگشت ذخیره شد.');
    }
}
