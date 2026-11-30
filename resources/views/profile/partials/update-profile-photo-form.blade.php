<div id="profile-photo" class="flex-shrink-0" dir="rtl" data-state="idle">
    <div id="profile-photo-current" class="pp-picture" aria-hidden="true">
        @if($profilePhoto?->image_key)
            <img src="{{ route('messenger.profile.image', ['user' => $user->id, 'v' => hash('sha256', $profilePhoto->image_key)]) }}" alt="">
        @else
            <span>{{ mb_substr($user->name,0,1) }}</span>
        @endif
    </div>
    <img id="profile-photo-preview" class="pp-picture" alt="پیش‌نمایش تصویر پروفایل" hidden>
    <button id="profile-photo-trigger" type="button" aria-label="تصویر پروفایل؛ تغییر یا حذف تصویر" aria-expanded="false" aria-controls="profile-photo-actions">
        <span class="pp-camera" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="15" rx="2"/><path d="M7 6l2-3h6l2 3"/><circle cx="12" cy="13" r="3"/></svg></span>
    </button>
    <div id="profile-photo-actions" class="pp-layer pp-shade" role="group" aria-label="عملیات تصویر پروفایل" hidden>
        <button id="profile-photo-menu-cancel" class="pp-btn pp-top" type="button" aria-label="انصراف" title="انصراف"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <button id="profile-photo-change" class="pp-btn pp-left" type="button" aria-label="تغییر تصویر پروفایل" title="تغییر تصویر پروفایل"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></button>
        <button id="profile-photo-remove" class="pp-btn pp-right pp-danger" type="button" aria-label="حذف تصویر پروفایل" title="حذف تصویر پروفایل" @disabled(!$profilePhoto?->image_key)><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V3h8v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></button>
    </div>
    <form id="profile-photo-upload" class="pp-layer" method="POST" action="{{ route('messenger.profile.update') }}" enctype="multipart/form-data" hidden>
        @csrf
        <input id="profile-photo-file" name="image" type="file" class="visually-hidden" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="انتخاب تصویر جدید" tabindex="-1" required>
        <span id="profile-photo-file-name" class="visually-hidden" aria-live="polite"></span>
        <span id="profile-photo-error" role="alert" hidden></span>
        <button id="profile-photo-cancel" class="pp-btn pp-top" type="button" aria-label="انصراف" title="انصراف"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <button id="profile-photo-choose" class="pp-btn pp-left" type="button" aria-label="انتخاب تصویر دیگر" title="انتخاب تصویر دیگر"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></button>
        <button id="profile-photo-save" class="pp-btn pp-right pp-success" type="submit" aria-label="ذخیره تصویر" title="ذخیره تصویر" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 12 5 5L20 6"/></svg></button>
    </form>
    <form id="profile-photo-delete" class="pp-layer pp-shade" method="POST" action="{{ route('messenger.profile.update') }}" aria-label="تأیید حذف تصویر پروفایل" hidden>
        @csrf
        <input type="hidden" name="remove_image" value="1">
        <span class="pp-question">حذف شود؟</span>
        <button id="profile-photo-delete-cancel" class="pp-btn pp-left" type="button" aria-label="انصراف از حذف" title="انصراف"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        <button id="profile-photo-delete-confirm" class="pp-btn pp-right pp-danger" type="submit" aria-label="تأیید حذف تصویر" title="تأیید حذف تصویر"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 12 5 5L20 6"/></svg></button>
    </form>
</div>
<style>
    #profile-photo { position:relative; width:116px; height:116px; overflow:hidden; border-radius:50%; background:rgba(255,255,255,.24); isolation:isolate; scroll-margin-top:100px; }
    #profile-photo [hidden] { display:none !important; }
    #profile-photo .pp-picture { position:absolute; inset:0; width:100%; height:100%; display:flex; align-items:center; justify-content:center; font-size:38px; font-weight:800; object-fit:cover; }
    #profile-photo .pp-picture img { width:100%; height:100%; object-fit:cover; }
    #profile-photo-trigger { position:absolute; inset:0; background:transparent; border:0; border-radius:50%; padding:0; cursor:pointer; color:#16354f; }
    #profile-photo .pp-camera { position:absolute; bottom:5px; left:50%; transform:translateX(-50%); width:27px; height:27px; display:grid; place-items:center; border-radius:50%; background:#fff; }
    #profile-photo .pp-layer { position:absolute; inset:0; margin:0; padding:0; border:0; }
    #profile-photo .pp-shade { background:rgba(12,28,42,.70); }
    #profile-photo .pp-btn { position:absolute; width:40px; height:40px; display:grid; place-items:center; border:1px solid rgba(255,255,255,.8); border-radius:50%; padding:0; color:#fff; background:#16354f; cursor:pointer; box-shadow:0 1px 4px rgba(0,0,0,.25); }
    #profile-photo .pp-top { top:8px; left:38px; }
    #profile-photo .pp-left { left:15px; bottom:13px; }
    #profile-photo .pp-right { right:15px; bottom:13px; }
    #profile-photo .pp-danger { background:#a92f3b; }
    #profile-photo .pp-success { background:#187347; }
    #profile-photo .pp-btn:disabled { opacity:.55; cursor:not-allowed; }
    #profile-photo .pp-btn:not(:disabled):hover { filter:brightness(1.2); }
    #profile-photo button:focus-visible { outline:2px solid #fff; outline-offset:-4px; }
    #profile-photo svg { width:20px; height:20px; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
    #profile-photo .pp-camera svg { width:16px; height:16px; }
    #profile-photo .pp-question { position:absolute; top:22px; inset-inline:0; text-align:center; font-size:12px; font-weight:700; color:#fff; }
    #profile-photo-error { position:absolute; top:49px; left:7px; right:7px; text-align:center; color:#fff; background:#a92f3b; border-radius:6px; font-size:10px; line-height:1.25; }
</style>
@verbatim
<script>
(() => {
    const get = id => document.getElementById('profile-photo-' + id);
    const root = document.getElementById('profile-photo');
    const trigger = get('trigger'), actions = get('actions'), form = get('upload'), deletion = get('delete');
    const input = get('file'), preview = get('preview'), current = get('current');
    const save = get('save'), choose = get('choose'), cancel = get('cancel'), error = get('error'), filename = get('file-name');
    const confirm = get('delete-confirm'), deleteCancel = get('delete-cancel');
    let objectUrl = null, selected = null, submitting = false;
    function state(next) {
        root.dataset.state = next;
        trigger.hidden = next !== 'idle';
        trigger.setAttribute('aria-expanded', String(next !== 'idle'));
        actions.hidden = next !== 'menu';
        form.hidden = next !== 'preview';
        deletion.hidden = next !== 'delete';
    }
    function clearPreview() {
        selected = null;
        save.disabled = true;
        preview.hidden = true;
        preview.removeAttribute('src');
        current.hidden = false;
        filename.textContent = '';
        error.hidden = true;
        error.textContent = '';
        error.removeAttribute('title');
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    }
    function reset() {
        clearPreview();
        input.value = '';
        submitting = false;
        choose.disabled = cancel.disabled = confirm.disabled = deleteCancel.disabled = false;
        state('idle');
    }
    function close() {
        if (submitting) return;
        reset();
        trigger.focus();
    }
    function invalid(short, message) {
        clearPreview();
        input.value = '';
        error.textContent = short;
        error.title = message;
        error.setAttribute('aria-label', message);
        error.hidden = false;
    }
    trigger.addEventListener('click', () => { state('menu'); get('change').focus(); });
    get('menu-cancel').addEventListener('click', close);
    get('change').addEventListener('click', () => { state('preview'); choose.focus(); input.click(); });
    choose.addEventListener('click', () => input.click());
    cancel.addEventListener('click', close);
    input.addEventListener('change', async () => {
        clearPreview();
        const file = input.files[0];
        if (!file) return;
        if (file.size > 2 * 1024 * 1024) return invalid('حداکثر ۲ مگابایت', 'حجم تصویر نباید بیش از ۲ مگابایت باشد.');
        if (file.type && !['image/jpeg','image/png','image/webp','image/gif'].includes(file.type)) return invalid('فرمت نامعتبر', 'فرمت تصویر انتخاب‌شده مجاز نیست.');
        const url = objectUrl = URL.createObjectURL(file);
        const image = new Image();
        image.src = url;
        try { await image.decode(); }
        catch {
            if (objectUrl === url) invalid('تصویر نامعتبر', 'تصویر انتخاب‌شده قابل نمایش نیست. تصویر دیگری انتخاب کنید.');
            return;
        }
        if (objectUrl !== url || root.dataset.state !== 'preview' || input.files[0] !== file) return;
        selected = file;
        preview.src = url;
        preview.hidden = false;
        current.hidden = true;
        filename.textContent = file.name;
        save.disabled = false;
    });
    form.addEventListener('submit', event => {
        if (submitting || !selected || input.files[0] !== selected) { event.preventDefault(); return; }
        submitting = true;
        save.disabled = choose.disabled = cancel.disabled = true;
    });
    get('remove').addEventListener('click', () => { state('delete'); deleteCancel.focus(); });
    deleteCancel.addEventListener('click', close);
    deletion.addEventListener('submit', event => {
        if (submitting) { event.preventDefault(); return; }
        submitting = true;
        confirm.disabled = deleteCancel.disabled = true;
    });
    root.addEventListener('keydown', event => {
        if (event.key === 'Escape' && root.dataset.state !== 'idle') { event.preventDefault(); close(); }
    });
    document.addEventListener('click', event => {
        if (root.dataset.state === 'menu' && !root.contains(event.target)) close();
    });
    window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
})();
</script>
@endverbatim
