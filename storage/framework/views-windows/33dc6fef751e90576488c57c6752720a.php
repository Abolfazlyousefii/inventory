
<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\App\Support\OtpPasswordSetup::requiresSetup(request())): ?>
    <dialog open id="otp-password-setup-dialog" class="erp-auth-ui erp-auth-dialog" dir="rtl"
            aria-labelledby="otp-password-setup-title" data-erp-auth-dialog>
        <div class="erp-auth-dialog-top">
            <form method="POST" action="<?php echo e(route('password.otp-setup')); ?>" class="erp-auth-dialog-close-form"
                  data-erp-auth-form data-erp-auth-dismiss>
                <?php echo csrf_field(); ?>
                <?php echo method_field('PUT'); ?>
                <input type="hidden" name="skip" value="1">
                <button type="submit" class="erp-auth-dialog-close" aria-label="بستن" data-erp-auth-submit>
                    <?php if (isset($component)) { $__componentOriginald4ae1d13a8f132d58e00c5b16ab7d956 = $component; } ?>
<?php if (isset($attributes)) { $__attributesOriginald4ae1d13a8f132d58e00c5b16ab7d956 = $attributes; } ?>
<?php $component = Illuminate\View\AnonymousComponent::resolve(['view' => 'components.erp-auth-icon','data' => ['name' => 'close']] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? $attributes->all() : [])); ?>
<?php $component->withName('erp-auth-icon'); ?>
<?php if ($component->shouldRender()): ?>
<?php $__env->startComponent($component->resolveView(), $component->data()); ?>
<?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag): ?>
<?php $attributes = $attributes->except(\Illuminate\View\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php $component->withAttributes(['name' => 'close']); ?>
<?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::processComponentKey($component); ?>

<?php echo $__env->renderComponent(); ?>
<?php endif; ?>
<?php if (isset($__attributesOriginald4ae1d13a8f132d58e00c5b16ab7d956)): ?>
<?php $attributes = $__attributesOriginald4ae1d13a8f132d58e00c5b16ab7d956; ?>
<?php unset($__attributesOriginald4ae1d13a8f132d58e00c5b16ab7d956); ?>
<?php endif; ?>
<?php if (isset($__componentOriginald4ae1d13a8f132d58e00c5b16ab7d956)): ?>
<?php $component = $__componentOriginald4ae1d13a8f132d58e00c5b16ab7d956; ?>
<?php unset($__componentOriginald4ae1d13a8f132d58e00c5b16ab7d956); ?>
<?php endif; ?>
                </button>
            </form>
        </div>

        <h2 id="otp-password-setup-title">تنظیم رمز عبور</h2>
        <form method="POST" action="<?php echo e(route('password.otp-setup')); ?>" class="erp-auth-form" data-erp-auth-form>
            <?php echo csrf_field(); ?>
            <?php echo method_field('PUT'); ?>
            <?php if (isset($component)) { $__componentOriginal082da6601ea386f053b45aaacc49479f = $component; } ?>
<?php if (isset($attributes)) { $__attributesOriginal082da6601ea386f053b45aaacc49479f = $attributes; } ?>
<?php $component = Illuminate\View\AnonymousComponent::resolve(['view' => 'components.erp-auth-field','data' => ['name' => 'password','id' => 'otp-setup-password','label' => 'رمز جدید','type' => 'password','icon' => 'lock','autocomplete' => 'new-password','bag' => 'otpPasswordSetup','required' => true,'autofocus' => true]] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? $attributes->all() : [])); ?>
<?php $component->withName('erp-auth-field'); ?>
<?php if ($component->shouldRender()): ?>
<?php $__env->startComponent($component->resolveView(), $component->data()); ?>
<?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag): ?>
<?php $attributes = $attributes->except(\Illuminate\View\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php $component->withAttributes(['name' => 'password','id' => 'otp-setup-password','label' => 'رمز جدید','type' => 'password','icon' => 'lock','autocomplete' => 'new-password','bag' => 'otpPasswordSetup','required' => true,'autofocus' => true]); ?>
<?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::processComponentKey($component); ?>

<?php echo $__env->renderComponent(); ?>
<?php endif; ?>
<?php if (isset($__attributesOriginal082da6601ea386f053b45aaacc49479f)): ?>
<?php $attributes = $__attributesOriginal082da6601ea386f053b45aaacc49479f; ?>
<?php unset($__attributesOriginal082da6601ea386f053b45aaacc49479f); ?>
<?php endif; ?>
<?php if (isset($__componentOriginal082da6601ea386f053b45aaacc49479f)): ?>
<?php $component = $__componentOriginal082da6601ea386f053b45aaacc49479f; ?>
<?php unset($__componentOriginal082da6601ea386f053b45aaacc49479f); ?>
<?php endif; ?>
            <?php if (isset($component)) { $__componentOriginal082da6601ea386f053b45aaacc49479f = $component; } ?>
<?php if (isset($attributes)) { $__attributesOriginal082da6601ea386f053b45aaacc49479f = $attributes; } ?>
<?php $component = Illuminate\View\AnonymousComponent::resolve(['view' => 'components.erp-auth-field','data' => ['name' => 'password_confirmation','id' => 'otp-setup-password-confirmation','label' => 'تکرار رمز جدید','type' => 'password','icon' => 'lock','autocomplete' => 'new-password','bag' => 'otpPasswordSetup','required' => true]] + (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag ? $attributes->all() : [])); ?>
<?php $component->withName('erp-auth-field'); ?>
<?php if ($component->shouldRender()): ?>
<?php $__env->startComponent($component->resolveView(), $component->data()); ?>
<?php if (isset($attributes) && $attributes instanceof Illuminate\View\ComponentAttributeBag): ?>
<?php $attributes = $attributes->except(\Illuminate\View\AnonymousComponent::ignoredParameterNames()); ?>
<?php endif; ?>
<?php $component->withAttributes(['name' => 'password_confirmation','id' => 'otp-setup-password-confirmation','label' => 'تکرار رمز جدید','type' => 'password','icon' => 'lock','autocomplete' => 'new-password','bag' => 'otpPasswordSetup','required' => true]); ?>
<?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::processComponentKey($component); ?>

<?php echo $__env->renderComponent(); ?>
<?php endif; ?>
<?php if (isset($__attributesOriginal082da6601ea386f053b45aaacc49479f)): ?>
<?php $attributes = $__attributesOriginal082da6601ea386f053b45aaacc49479f; ?>
<?php unset($__attributesOriginal082da6601ea386f053b45aaacc49479f); ?>
<?php endif; ?>
<?php if (isset($__componentOriginal082da6601ea386f053b45aaacc49479f)): ?>
<?php $component = $__componentOriginal082da6601ea386f053b45aaacc49479f; ?>
<?php unset($__componentOriginal082da6601ea386f053b45aaacc49479f); ?>
<?php endif; ?>
            <button type="submit" class="erp-auth-primary" data-erp-auth-submit>ذخیره رمز</button>
        </form>
    </dialog>
    <script src="<?php echo e(asset('js/erp-auth.js')); ?>?v=<?php echo e(filemtime(public_path('js/erp-auth.js'))); ?>"></script>
<?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
<?php /**PATH F:\aria\inv\resources\views/auth/partials/otp-password-setup.blade.php ENDPATH**/ ?>