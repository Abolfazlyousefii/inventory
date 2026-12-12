@php $countFreeze=app(\App\Services\InventoryCountFreezeService::class); $countFreezeState=$countFreeze->state(); @endphp
@if($countFreezeState?->enabled)
<div class="alert alert-warning" role="status" dir="rtl" style="border-right:4px solid #c88b35;margin-bottom:16px">
    <strong>انبارگردانی فعال است:</strong>
    {{ $countFreeze->scopeLabel($countFreezeState) }}
    <span>— پیش‌نویس بدون رزرو قابل ثبت است؛ عملیات موجودی این محدوده و تأیید مالی آن تا پایان شمارش بسته است.</span>
    @if(\App\Support\InventoryCountFreezeAccess::allows(auth()->user()))<a href="{{route('inventory-count-freeze.index')}}">مدیریت انبارگردانی</a>@endif
</div>
@endif
