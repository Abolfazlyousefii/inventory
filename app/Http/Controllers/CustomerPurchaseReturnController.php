<?php
namespace App\Http\Controllers;
use App\Models\Customer;
use App\Services\CustomerPurchaseReturnService;
use App\Support\{PageAccessCatalog,PermissionCatalog};
use Illuminate\Http\Request;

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
}
