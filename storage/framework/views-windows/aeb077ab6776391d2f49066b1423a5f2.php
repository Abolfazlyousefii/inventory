<?php $countFreeze=app(\App\Services\InventoryCountFreezeService::class); $countFreezeState=$countFreeze->state(); ?>
<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($countFreezeState?->enabled): ?>
<div class="alert alert-warning" role="status" dir="rtl" style="border-right:4px solid #c88b35;margin-bottom:16px">
    <strong>انبارگردانی فعال است:</strong>
    <?php echo e($countFreeze->scopeLabel($countFreezeState)); ?>

    <span>— پیش‌نویس بدون رزرو قابل ثبت است؛ عملیات موجودی این محدوده و تأیید مالی آن تا پایان شمارش بسته است.</span>
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\App\Support\InventoryCountFreezeAccess::allows(auth()->user())): ?><a href="<?php echo e(route('inventory-count-freeze.index')); ?>">مدیریت انبارگردانی</a><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
</div>
<?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
<?php /**PATH F:\aria\inv\resources\views/inventory-count-freeze/banner.blade.php ENDPATH**/ ?>