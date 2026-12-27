@extends('sales-credit.base')
@php
    use App\Support\SalesActivityFormat as Fmt;

    $isMember = (bool) $permission?->allowed;
    $formTitle = $isMember ? 'ویرایش مشتری دایموند' : 'افزودن مشتری دایموند';
    // Flashed form input is shared between tabs. Never reuse another customer's terms.
    $restore = $errors->any() && !$errors->hasAny(['version', 'revision', 'group_revision'])
        && old('_diamond_customer') === (string) $customer->id
        && old('version') === (string) ($permission->id ?? 0)
        && old('revision') === (string) ($policy->revision ?? 0);
    $field = static function ($key, $default = null) use ($restore) {
        $value = $restore ? old($key, $default) : $default;
        return is_scalar($value) || $value === null ? $value : $default;
    };
    $terms = $isMember ? $policy : null;
    $currentGroup = $groups->get($terms?->group_id);
    $selected = (string) $field('group_id', $terms?->group_id);
    $target = $groups->get($selected);
    $changing = $target && $field('change_group', false) && old('group_revision') === (string) $target->revision;
    $locked = $target && !$changing;
    $limit = $target?->limit_rial ?? $terms?->limit_rial;
    $pending = $target?->include_pending_cheques ?? $terms?->include_pending_cheques;
    $mode = $field('fee_mode', $terms?->fee_mode ?? 'simple');
    $showMore = $errors->hasAny(['group_id', 'group_name', 'group_revision', 'change_group', 'fee_mode', 'include_pending_cheques'])
        || $changing || $selected === 'new';
@endphp
@section('title', $formTitle)
@push('styles')
<style>
.credit-admin .diamond-form{max-width:880px;margin-inline:auto}
.diamond-form .dc-customer{background:color-mix(in srgb,#147b79 7%,var(--cc-surface))}
.diamond-form .dc-name{display:flex;align-items:center;gap:12px;min-width:0;overflow-wrap:anywhere}
.diamond-form .dc-name svg{color:#16817a;flex:none}
.diamond-form .dc-grid{display:grid;grid-template-columns:1.55fr 1fr 1fr;gap:16px}
.diamond-form .dc-grid label{min-width:0}
.diamond-form textarea{resize:vertical;line-height:1.85}
.diamond-form .cc-note:empty{display:none}
.diamond-form .dc-advanced summary{font-size:.87rem;font-weight:600;cursor:pointer}
.diamond-form .dc-advanced[open] summary{margin-bottom:16px}
.diamond-form .dc-actions{display:flex;align-items:center;gap:10px}
.diamond-form .dc-actions .cc-main{min-width:144px}
.diamond-form #credit-fee-preview{color:var(--bs-success-text-emphasis,#116754)}
@media(max-width:600px){
    .diamond-form .dc-grid{grid-template-columns:1fr 1fr;gap:14px}
    .diamond-form .dc-grid label:first-child{grid-column:1/-1}
    .diamond-form .dc-actions{width:100%}
    .diamond-form .dc-actions .cc-main{flex:1}
    .credit-admin .diamond-form h1{font-size:1.16rem}
}
</style>
@endpush
@section('credit-body')
<div class="diamond-form">
    <header class="cc-head">
        <h1>{{ $formTitle }}</h1>
        <a class="btn btn-link px-0" href="{{ route('sales-credit.index') }}">بازگشت به فهرست</a>
    </header>
    <form id="credit-policy" method="POST" action="{{ route('sales-credit.update', $customer) }}" class="cc-panel" autocomplete="off">
        @csrf
        @method('PUT')
        <input type="hidden" name="_diamond_customer" value="{{ $customer->id }}">
        <input type="hidden" name="version" value="{{ $permission->id ?? 0 }}">
        <input type="hidden" name="revision" value="{{ $policy->revision ?? 0 }}">
        <input type="hidden" name="group_revision" value="{{ $target?->revision }}">
        <input type="hidden" name="allowed" value="1">
        <div class="cc-block cc-row dc-customer">
            <div class="dc-name">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 9l5-6h10l5 6-10 12zM2 9h20M12 21 8 9l4-6 4 6-4 12"/>
                </svg>
                <div>
                    <h2>{{ Fmt::fa($customer->display_name ?: $customer->company_name ?: 'بدون نام') }}</h2>
                    <p class="cc-note">کد {{ Fmt::fa($customer->id) }}
                        @if($customer->mobile) · <bdi dir="ltr">{{ Fmt::fa($customer->mobile) }}</bdi>@endif
                    </p>
                </div>
            </div>
            @if(!$isMember)
                <a class="btn btn-outline-secondary" href="{{ route('sales-credit.index', ['add' => 1]) }}">تغییر مشتری</a>
            @else
                <a href="{{ route('account-statements.show', $customer) }}">گردش حساب</a>
            @endif
        </div>
        <div class="cc-block">
            <div class="dc-grid">
                <label>سقف بدهی (ریال)
                    <input dir="ltr" type="text" class="form-control" name="limit_rial" data-rial data-rial-display="fa" min="1" maxlength="19" required
                           value="{{ $locked ? $limit : $field('limit_rial', $limit) }}" @disabled($locked)>
                </label>
                <label>نرخ ماهانه (درصد)
                    <input type="text" dir="ltr" name="rate" inputmode="decimal" maxlength="8" value="{{ Fmt::fa($field('rate', (float) ($terms?->rate ?? 0))) }}" class="form-control" placeholder="۰">
                </label>
                <label>مدت (ماه)
                    <input type="text" dir="ltr" name="months" inputmode="numeric" maxlength="2" value="{{ Fmt::fa($field('months', $terms?->months ?? 0)) }}" class="form-control" placeholder="۰">
                </label>
            </div>
            <p class="cc-note mt-2">اگر بدهی از سقف بگذرد، مبلغ مازاد در صف مالی نمایش داده می‌شود.</p>
            <p class="cc-note" aria-live="polite" id="credit-fee-preview"></p>
            <label class="d-block mt-3">توضیح برای مدیر فروش <span class="cc-note fw-normal">(اختیاری)</span>
                <textarea class="form-control" name="manager_note" maxlength="1000" rows="3" placeholder="نکته‌ای که مدیر فروش هنگام بررسی پیش‌فاکتور باید بداند">{{ $field('manager_note', $terms?->manager_note ?? '') }}</textarea>
            </label>
        </div>
        <details class="cc-block dc-advanced" id="credit-options" @if($showMore) open @endif>
            <summary>گزینه‌های بیشتر <span class="cc-note fw-normal" id="credit-summary"></span></summary>
            <div class="cc-fields">
                <label>نوع سقف
                    <select class="form-select" name="group_id">
                        <option value="">فقط برای این مشتری</option>
                        @foreach($groups as $group)
                            <option value="{{ $group->id }}" @selected($selected === (string) $group->id)
                                data-limit="{{ $group->limit_rial }}" data-cheques="{{ (int) $group->include_pending_cheques }}" data-revision="{{ $group->revision }}">مشترک · {{ Fmt::fa($group->name) }}</option>
                        @endforeach
                        <option value="new" @selected($selected === 'new')>ساخت گروه مشترک</option>
                    </select>
                </label>
                <label id="credit-group-name" @if($selected !== 'new') hidden @endif>نام گروه
                    <input type="text" name="group_name" value="{{ $field('group_name') }}" maxlength="100" class="form-control" @disabled($selected !== 'new')>
                </label>
                <label>روش محاسبهٔ کارمزد
                    <select name="fee_mode" class="form-select">
                        <option value="simple" @selected($mode === 'simple')>ساده</option>
                        <option value="compound" @selected($mode === 'compound')>مرکب</option>
                    </select>
                </label>
            </div>
            <div id="credit-group-note" @if(!$selected) hidden @endif class="mt-2">
                <p class="cc-note">بدهی اعضای گروه با هم سنجیده می‌شود. نرخ و مدت هر مشتری مستقل است.</p>
                <label class="cc-check mt-2" id="credit-group-confirm" @if(!$target) hidden @endif>
                    <input type="checkbox" name="change_group" value="1" @checked($changing) @disabled(!$target)>
                    تغییر سقف و نحوهٔ محاسبه برای همهٔ اعضای این گروه را تأیید می‌کنم.
                </label>
            </div>
            <label class="cc-check mt-3">
                <input type="hidden" name="include_pending_cheques" value="0" @disabled($locked)>
                <input type="checkbox" name="include_pending_cheques" value="1" @checked($locked ? $pending : $field('include_pending_cheques', $pending)) @disabled($locked)>
                چک‌های وصول‌نشده هم از اعتبار کم شوند
            </label>
            <p class="cc-note" id="credit-cheque-note" hidden>سقف در فروش چکی عادی هم بررسی می‌شود. چک‌های قدیمی با وضعیت نامعلوم محاسبه نمی‌شوند.</p>
        </details>
        <footer class="cc-block cc-row cc-heading">
            @if(!$customer->is_active)
                <span class="cc-pill cc-warn">پروندهٔ مشتری غیرفعال است.</span>
            @else
                <span class="cc-note">{{ $isMember ? 'این تغییرات روی فاکتورهای قبلی اثری ندارد.' : 'با افزودن مشتری، فروش حساب‌باز برای او فعال می‌شود.' }}</span>
            @endif
            <div class="dc-actions">
                <button class="btn cc-main" type="submit" @disabled(!$customer->is_active)>{{ $isMember ? 'ذخیره تغییرات' : 'افزودن به دایموند' }}</button>
                <a class="btn btn-link text-body-secondary" href="{{ route('sales-credit.index') }}">انصراف</a>
            </div>
        </footer>
    </form>
    @if($isMember && $usage)
        <details class="cc-panel cc-block mt-3">
            <summary>
                {{ $currentGroup ? 'اعتبار گروه '.Fmt::fa($currentGroup->name) : 'اعتبار فعلی' }}
                · <bdi>{{ Fmt::number($usage['available']) }}</bdi> ریال باقی‌مانده
                @if($usage['excess'])<span class="cc-pill cc-warn">{{ Fmt::number($usage['excess']) }} ریال بالاتر از سقف</span>@endif
            </summary>
            <p class="cc-note">از سقف مصوب {{ Fmt::number($usage['limit']) }} ریال، {{ Fmt::number($usage['exposure']) }} ریال مصرف شده است.</p>
            @if($members->isNotEmpty())
                <p class="cc-note">اعضای گروه
                    @foreach($members as $member)
                        <span>{{ Fmt::fa($member->display_name) }} ({{ Fmt::fa($member->id) }})</span>@unless($loop->last) · @endunless
                    @endforeach
                </p>
            @endif
        </details>
    @endif
    @if($isMember && $changes->isNotEmpty())
        <details class="cc-panel cc-block mt-3">
            <summary>آخرین تغییرات {{ $currentGroup ? 'مشتری و گروه' : 'مشتری' }}</summary>
            @foreach($changes as $change)
                @php
                    $saved = json_decode($change->after, true);
                    $snapshot = $saved['policy'] ?? null;
                    $ceiling = $saved['group'] ?? $snapshot;
                @endphp
                <div class="cc-change">
                    <div class="cc-row">
                        <strong>{{ Fmt::fa($change->actor) }} · {{ !empty($saved['allowed']) ? 'حساب‌باز فعال' : 'حساب‌باز غیرفعال' }}</strong>
                        <bdi>{{ Fmt::dateTime($change->created_at) }}</bdi>
                    </div>
                    @if($snapshot && isset($ceiling['limit_rial']))
                        <div class="cc-note">
                            @if($change->customer_id !== $customer->id) پروندهٔ {{ Fmt::fa($change->customer_id) }} · @endif
                            {{ Fmt::fa($saved['group']['name'] ?? 'سقف مستقل') }} · {{ Fmt::number($ceiling['limit_rial']) }} ریال
                            · {{ $ceiling['include_pending_cheques'] ? 'با چک‌های وصول‌نشده' : 'فقط ماندهٔ بدهی' }}
                            · {{ Fmt::fa($snapshot['rate']) }}٪ {{ $snapshot['fee_mode'] === 'simple' ? 'ساده' : 'مرکب' }}
                            · {{ Fmt::number($snapshot['months']) }} ماه
                        </div>
                    @endif
                </div>
            @endforeach
        </details>
    @endif
</div>
@endsection

@push('scripts')
<script>
(() => {
    const form = document.getElementById('credit-policy');
    const field = name => form.querySelector('[name="'+name+'"]:not([type=hidden])');
    const group = field('group_id'), confirm = field('change_group'), amount = field('limit_rial');
    const pending = field('include_pending_cheques'), groupName = field('group_name');
    const options = document.getElementById('credit-options');
    const individual = {limit: @json($terms?->limit_rial), cheques: @json((bool)$terms?->include_pending_cheques)};
    let previousGroup = group.value;
    function updateGroup(reset) {
        const option = group.selectedOptions[0], existing = !!option.dataset.revision;
        if (reset) {
            confirm.checked = false;
            if (!previousGroup || previousGroup === 'new') {
                individual.limit = amount.value;
                individual.cheques = pending.checked;
            }
        }
        previousGroup = group.value;
        confirm.disabled = document.getElementById('credit-group-confirm').hidden = !existing;
        groupName.disabled = document.getElementById('credit-group-name').hidden = group.value !== 'new';
        groupName.required = !groupName.disabled;
        document.getElementById('credit-group-note').hidden = !group.value;
        form.elements.group_revision.value = option.dataset.revision || '';
        amount.disabled = pending.disabled = form.querySelector('[name=include_pending_cheques][type=hidden]').disabled = existing && !confirm.checked;
        if (reset || amount.disabled) {
            amount.value = existing ? option.dataset.limit : (individual.limit || '');
            pending.checked = existing ? option.dataset.cheques === '1' : individual.cheques;
            window.RialInput?.enhance(amount);
        }
    }
    const normalized = value => String(value).replace(/[۰-۹]/g, c => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
        .replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace('٫', '.');
    function preview() {
        document.getElementById('credit-cheque-note').hidden = !pending.checked;
        const rate = Number(normalized(field('rate').value)), months = Number(normalized(field('months').value));
        const simple = field('fee_mode').value === 'simple';
        const percentage = simple ? rate * months : ((1 + rate / 100) ** months - 1) * 100;
        document.getElementById('credit-fee-preview').textContent =
            (rate > 0 && rate <= 100 && months > 0 && months <= 60 && Number.isInteger(months))
                ? 'کارمزد کل دوره حدود ' + percentage.toLocaleString('fa-IR', {maximumFractionDigits: 4}) + '٪ از ماندهٔ حساب‌باز است.' : '';
        const summary = [group.value ? group.selectedOptions[0].textContent : '', pending.checked ? 'با چک‌ها' : '', simple ? '' : 'کارمزد مرکب'];
        document.getElementById('credit-summary').textContent = summary.filter(Boolean).join(' · ');
    }
    for (const input of [field('rate'), field('months')]) {
        input.addEventListener('input', () => {
            const position = input.selectionStart;
            input.value = normalized(input.value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
            input.setSelectionRange(position, position);
        });
    }
    options.addEventListener('invalid', () => { options.open = true; }, true);
    group.addEventListener('change', () => {updateGroup(true); preview();});
    confirm.addEventListener('change', () => {updateGroup(false); preview();});
    form.addEventListener('input', preview);
    window.addEventListener('pageshow', event => { if (event.persisted) window.location.reload(); });
    updateGroup(false);
    preview();
})();
</script>
@endpush
