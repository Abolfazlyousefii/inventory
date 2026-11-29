<section id="profile-photo" dir="rtl" class="border-top mt-4 pt-4" style="scroll-margin-top:100px">
    <h3 class="h5 fw-bold mb-2">تصویر پروفایل</h3>
    <p class="text-muted mb-3">تصویر حساب شما در گفتگوهای خصوصی و گروهی پیام‌رسان نیز نمایش داده می‌شود.</p>
    @if(session('status') === 'profile-photo-updated')
        <div class="alert alert-success py-2" role="status">تصویر پروفایل به‌روزرسانی شد.</div>
    @endif
    @if($errors->profilePhoto->any())
        <div class="alert alert-danger py-2" role="alert">
            @foreach($errors->profilePhoto->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif
    <form method="POST" action="{{ route('messenger.profile.update') }}" enctype="multipart/form-data">
        @csrf
        <label for="profile-photo-file" class="form-label fw-semibold">انتخاب تصویر جدید</label>
        <input id="profile-photo-file" name="image" type="file" class="form-control rounded-3" accept="image/jpeg,image/png,image/webp,image/gif" aria-describedby="profile-photo-help" required>
        <div id="profile-photo-help" class="form-text">JPG، PNG، WebP یا GIF؛ حداکثر ۲ مگابایت</div>
        <button type="submit" class="btn btn-primary rounded-3 mt-3">ذخیره تصویر</button>
    </form>
    @if($profilePhoto?->image_key)
        <form method="POST" action="{{ route('messenger.profile.update') }}" class="mt-2">
            @csrf
            <input type="hidden" name="remove_image" value="1">
            <button type="submit" class="btn btn-outline-danger rounded-3">حذف تصویر پروفایل</button>
        </form>
    @endif
</section>
