<div class="fq-actions">
    @if($o->sales_stage === 'finance' && \App\Support\SalesWorkflow::enabled())
    <form method="get" action="{{ route('sales-workflow.show', $o) }}">
        <button type="submit" class="btn btn-sm fq-sale-refer" data-disable-on-expire @disabled($isExpired ?? false)
                formaction="{{ route('sales-workflow.show', $o) }}#finance-decision" title="باز کردن فرم ثبت علت ارجاع">
            ارجاع به مدیر فروش
        </button>
        <button type="submit" class="btn btn-sm btn-success fq-sale-review" data-disable-on-expire @disabled($isExpired ?? false)>
            {{ ($withoutReceipt ?? false) ? 'بررسی حساب‌باز' : 'تطبیق و ثبت اسناد' }}
            <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12H4m7 7-7-7 7-7"/></svg>
        </button>
    </form>
    @else
    <a class="btn btn-sm btn-success {{ ($salesDesk ?? false) ? 'fq-sale-review' : '' }}" href="{{ route('preinvoice.draft.finance',$o->uuid) }}">مشاهده و تأیید</a>
    @endif
</div>
