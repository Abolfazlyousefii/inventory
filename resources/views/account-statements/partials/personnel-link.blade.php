@php
    $employeeLabel = static fn ($employee) => $employee->name
        . (filled($employee->personnel_code) ? ' · کد پرسنلی '.$employee->personnel_code : '')
        . ' · شناسه کاربر '.$employee->id;
@endphp
<div class="modal fade d-print-none" id="personnelAccountLinkModal" tabindex="-1"
     aria-labelledby="personnelAccountLinkTitle" aria-hidden="true" dir="rtl">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" autocomplete="off"
              action="{{ route($personnelLink ? 'account-statements.personnel-link.destroy' : 'account-statements.personnel-link.store', $customer) }}">
            @csrf
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="personnelAccountLinkTitle">اتصال حساب به پرسنل</h2>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <p><strong>{{ $customer->display_name }}</strong> · شناسه حساب {{ $customer->id }}</p>
                @if($personnelLink)
                    @method('DELETE')
                    <input type="hidden" name="link_id" value="{{ $personnelLink->id }}">
                    <p class="mb-2">{{ $employeeLabel($personnelLink->user) }}</p>
                    <p class="text-muted small">قطع اتصال فقط روی واریزهای بعدی اثر دارد. اسناد قبلی در همین حساب باقی می‌مانند.</p>
                    <label class="form-label" for="personnelAccountReason">دلیل قطع اتصال</label>
                    <textarea id="personnelAccountReason" class="form-control" rows="2" name="reason"
                              minlength="3" maxlength="1000" required></textarea>
                @elseif($availableEmployees->isNotEmpty())
                    <label class="form-label" for="personnelAccountUser">پرسنل بدون حساب متصل</label>
                    <select class="form-select" id="personnelAccountUser" name="user_id" required>
                        <option value="">انتخاب پرسنل</option>
                        @foreach($availableEmployees as $employee)
                            <option value="{{ $employee->id }}">{{ $employeeLabel($employee) }}</option>
                        @endforeach
                    </select>
                    <p class="small text-muted mt-2">با ثبت واریز مساعده، مبلغ به بدهکاری این حساب اضافه می‌شود. اسناد قبلی تغییر نمی‌کنند.</p>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="personnelAccountConfirmed"
                               name="link_confirmed" value="1" required disabled>
                        <label class="form-check-label" for="personnelAccountConfirmed">
                            تأیید می‌کنم که حساب {{ $customer->display_name }} با شناسه {{ $customer->id }}
                            متعلق به <strong id="personnelAccountSelected">فرد انتخاب‌شده</strong> است.
                        </label>
                    </div>
                @else
                    <p class="mb-0 text-muted">همهٔ پرسنل فعال چارت به حساب متصل هستند.</p>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">بستن</button>
                @if($personnelLink)
                    <button type="submit" class="btn btn-outline-danger">قطع اتصال</button>
                @elseif($availableEmployees->isNotEmpty())
                    <button type="submit" class="btn btn-success" id="personnelAccountSubmit" disabled>ثبت اتصال</button>
                @endif
            </div>
        </form>
    </div>
</div>
@if(! $personnelLink && $availableEmployees->isNotEmpty())
    @push('scripts')
        <script>
            (() => {
                const picker = document.getElementById('personnelAccountUser');
                const confirmed = document.getElementById('personnelAccountConfirmed');
                const submit = document.getElementById('personnelAccountSubmit');
                const resetConfirmation = () => {
                    document.getElementById('personnelAccountSelected').textContent =
                        picker.value ? picker.selectedOptions[0].textContent : 'فرد انتخاب‌شده';
                    confirmed.disabled = !picker.value;
                    confirmed.checked = false;
                    submit.disabled = true;
                };
                picker.addEventListener('change', resetConfirmation);
                picker.closest('.modal').addEventListener('show.bs.modal', resetConfirmation);
                confirmed.addEventListener('change', () => { submit.disabled = !confirmed.checked || !picker.value; });
            })();
        </script>
    @endpush
@endif
