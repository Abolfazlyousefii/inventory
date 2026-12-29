@php
$archived=$monthly->where('status','cancelled');
$monthly=$monthly->where('status','!=','cancelled');
$included=$monthly;
$byDate=$monthly->groupBy(fn($entry)=>$entry->calendarDate());
$issued=(int)$included->where('kind','issued')->sum('amount');
$promised=(int)$included->where('kind','promise')->sum('amount');
$funding=(int)$included->where('kind','deposit')->reject(fn($e)=>$e->isBounced())->sum('amount');
$shortfall=max(0,$issued+$promised-$funding);
$active=fn($rows,$kind)=>$rows->where('status','!=','cancelled')->where('kind',$kind)->reject(fn($e)=>$e->isBounced());
$compact=fn($v)=>$fa(number_format($v));
@endphp
<div class="scq-layout" id="chequeCalendar">

 <section class="scq-panel scq-calendar-panel">
  <div class="scq-nav"><a class="btn btn-outline-primary btn-sm" href="?month={{ $previous }}">ماه قبل</a><h5>{{ $fa($start->format('F Y')) }}</h5><a class="btn btn-outline-primary btn-sm" href="?month={{ $next }}">ماه بعد</a></div>
  <div class="scq-legend" aria-label="راهنمای رنگ مبالغ"><span>مبالغ به ریال</span><span class="scq-pill scq-out">صادره</span><span class="scq-pill scq-in">خوابانده / تأمین</span><span class="scq-pill scq-promise">تعهد</span><span class="scq-pill scq-bounced">برگشتی</span><span class="scq-settled">انجام‌شده</span><span class="scq-unfunded">کسری</span></div>
  <div class="scq-calendar-scroll" role="region" aria-label="تقویم مبالغ روزانه" tabindex="0">
  <div class="scq-grid">
   @foreach(['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'] as $weekday)<div class="scq-week">{{ $weekday }}</div>@endforeach
   @for($blank=0;$blank<$offset;$blank++)<div class="scq-day" aria-hidden="true"></div>@endfor
   @for($day=1;$day<=$days;$day++)
    @php
     $j=\Morilog\Jalali\Jalalian::fromFormat('Y/m/d',$month.'/'.str_pad($day,2,'0',STR_PAD_LEFT));
     $date=$j->toCarbon()->toDateString();$rows=$byDate->get($date,collect());
     $balance=$coverage->day($rows,$date);$bounced=$rows->where('status','!=','cancelled')->filter(fn($e)=>$e->isBounced());
    @endphp
    <button type="button" class="scq-day" data-day="{{ $date }}" data-day-jalali="{{ $j->format('Y/m/d') }}" data-funded="{{ $money($balance['funded']) }}" data-outgoing="{{ $money($balance['outgoing']) }}" data-surplus="{{ $money($balance['surplus']) }}" data-date-label="{{ $fa($j->format('Y/m/d')) }}" data-shortfall="{{ $money($balance['shortfall']) }}" aria-label="جزئیات {{ $fa($j->format('Y/m/d')) }}">
     <span class="scq-day-top"><span class="scq-day-number">{{ $fa($day) }}</span><span class="scq-day-add" aria-hidden="true">＋</span></span>
     @if($active($rows,'issued')->count())<span class="scq-pill scq-out" title="صادره" aria-label="صادره {{ $money($active($rows,'issued')->sum('amount')) }}"><b>{{ $compact($active($rows,'issued')->sum('amount')) }}</b></span>@endif
     @if($active($rows,'deposit')->count())<span class="scq-pill scq-in" title="خوابانده" aria-label="خوابانده {{ $money($active($rows,'deposit')->sum('amount')) }}"><b>{{ $compact($active($rows,'deposit')->sum('amount')) }}</b></span>@endif
     @foreach($rows->where('status','!=','cancelled')->where('kind','promise')->groupBy('category') as $group)<span class="scq-pill scq-promise" title="{{ $group->first()->categoryLabel() }}" aria-label="{{ $group->first()->categoryLabel() }} {{ $money($group->sum('amount')) }}"><b>{{ $compact($group->sum('amount')) }}</b></span>@endforeach
     @if($rows->where('status','settled')->count())<small class="scq-coverage scq-settled" title="انجام‌شده" aria-label="انجام‌شده {{ $money($rows->where('status','settled')->sum('amount')) }}">{{ $compact($rows->where('status','settled')->sum('amount')) }}</small>@endif
     @if($bounced->count())<span class="scq-pill scq-bounced" title="برگشتی" aria-label="برگشتی {{ $money($bounced->sum('amount')) }}"><b>{{ $compact($bounced->sum('amount')) }}</b></span>@endif
     @if($rows->where('status','!=','cancelled')->whereIn('kind',['issued','promise'])->count())<span class="scq-day-balance"><small class="scq-funded" title="تأمین" aria-label="تأمین {{ $money($balance['funded']) }}">ت {{ $compact($balance['funded']) }}</small><small class="scq-unfunded" title="کسری" aria-label="کسری {{ $money($balance['shortfall']) }}">ک {{ $compact($balance['shortfall']) }}</small></span>@endif
    </button>
   @endfor
  </div>
  </div>
  <p class="scq-note mt-3 mb-1">روی هر روز کلیک کنید؛ تمام موارد همان تاریخ و سه گزینهٔ ثبت در دسترس است. کسری هر روز مستقل محاسبه می‌شود. چک مشتری در سررسید نمایش داده می‌شود؛ ثبت چک مشتری براساس سررسید خودش است.</p>
  <button type="button" class="btn btn-sm btn-outline-secondary" id="showMonth">جزئیات همه ماه</button>
  <button type="button" class="btn btn-sm btn-outline-secondary" data-open="archiveDetails">بایگانی لغوشده‌های این ماه ({{ $fa($archived->count()) }})</button>
 </section>
 <aside class="scq-summary scq-panel">
  <div class="scq-head"><h5>خلاصه ماه</h5><span class="scq-note">{{ $fa($start->format('F Y')) }}</span></div>
  <div class="scq-stat scq-stat-issued"><span>چک‌های صادرهٔ ماه</span><strong>{{ $money($issued) }}</strong></div>
  <div class="scq-stat scq-stat-promise"><span>تعهدات حقوق، بیمه و تأمین‌کننده</span><strong>{{ $money($promised) }}</strong></div>
  <div class="scq-stat scq-stat-deposit"><span>چک‌های مشتری در حساب</span><strong>{{ $money($funding) }}</strong><small>براساس سررسید؛ تأمین برنامه‌ریزی‌شده</small></div>
  <div class="scq-shortfall"><span>{{ $funding>$issued+$promised?'مازاد برنامه‌ریزی‌شده ماه':'کسری برنامه‌ریزی‌شده ماه' }}</span><strong>{{ $money(abs($issued+$promised-$funding)) }}</strong><small>جمع ماه؛ کسری هر روز داخل همان تاریخ نمایش داده می‌شود</small></div>
  <details class="scq-summary-help"><summary>درباره محاسبات</summary><p class="scq-note">ثبت در این صفحه سند هزینه یا پرداخت جدید ایجاد نمی‌کند. چک برگشتی صادره همچنان تعهد محسوب می‌شود. لغوشده‌ها در جمع نیستند؛ مبالغ انجام‌شده در جمع گردش روز و ماه باقی می‌مانند و این جمع، ماندهٔ پرداخت‌نشده نیست.</p></details>
 </aside>
</div>
<dialog id="dayDetails" aria-labelledby="dayTitle">
 <header class="scq-modal-head"><h5 id="dayTitle">جزئیات این ماه</h5><button type="button" class="btn btn-outline-secondary btn-sm" data-close="dayDetails">بستن</button></header>
 <div class="scq-modal-body">
  <div class="scq-day-tools" id="dayTools" hidden>
   @if($canPostCalendar)
   <button type="button" class="btn btn-primary" data-day-create="issuedDialog">＋ چک صادره</button>
   <button type="button" class="btn btn-outline-success" data-day-create="depositDialog">＋ خواباندن چک مشتری</button>
   <button type="button" class="btn scq-promise" data-day-create="promiseDialog">＋ تعهد پرداخت</button>
   @endif
  </div>
  <p class="scq-note" id="dayCoverage">مانده برنامه‌ریزی‌شده ابتدای ماه: {{ $money($opening['balance']) }}؛ شامل موجودی واقعی بانک نیست.</p>
  @forelse($monthly as $e)
   <article class="scq-entry scq-entry-{{ $e->kind }} {{ $e->status==='cancelled'?'scq-entry-cancelled':'' }}" data-entry-day="{{ $e->calendarDate() }}" data-entry-id="{{ $e->id }}">
    <div class="scq-head"><strong>{{ $e->party }}</strong><strong>{{ $money($e->amount) }}</strong></div>
    <div class="scq-entry-meta"><span class="scq-pill {{ $e->isBounced()?'scq-bounced':($e->kind==='issued'?'scq-out':($e->kind==='promise'?'scq-promise':'scq-in')) }}">{{ $e->isBounced()?'برگشتی • ':'' }}{{ $e->kind==='issued'?'چک صادره':($e->kind==='promise'?'تعهد • '.$e->categoryLabel():'چک مشتری خوابانده‌شده') }}</span>
    <span>سررسید / موعد: {{ $fa(\Morilog\Jalali\Jalalian::fromDateTime($e->calendarDate())->format('Y/m/d')) }}</span>
    @if($e->cheque_number)<span>شماره: {{ $fa($e->cheque_number) }}</span>@endif
    @if($e->kind==='deposit')<span>خواباندن: {{ $fa(\Morilog\Jalali\Jalalian::fromDateTime($e->effective_date)->format('Y/m/d')) }}</span>@endif</div>
    @if($e->kind==='deposit' && !$e->cheque?->due_date)<p class="text-warning small">سررسید این سابقه موجود نیست؛ موقتاً تاریخ خواباندن نمایش داده شده است.</p>@endif
    @if($e->notes)<p class="scq-note">{{ $e->notes }}</p>@endif
    @if($e->status_reason)<p class="scq-note">توضیح وضعیت: {{ $e->status_reason }}</p>@endif
    <span class="scq-state scq-state-{{ $e->isBounced()?'bounced':$e->status }}">{{ $e->statusLabel() }}</span>
    @php($manageData=['id'=>$e->id,'kind'=>$e->kind,'party'=>$e->party,'amount'=>$e->amount,'cheque_number'=>$e->cheque_number,'date'=>\Morilog\Jalali\Jalalian::fromDateTime($e->calendarDate())->format('Y/m/d'),'category'=>$e->category,'notes'=>$e->notes,'status'=>$e->status,'version'=>$e->version,'settlement_label'=>$e->settlementLabel(),'source_bounced'=>$e->kind==='deposit' && $e->cheque?->isReturned()])
    <div class="scq-manage-actions" data-manage-entry="{{ json_encode($manageData,JSON_UNESCAPED_UNICODE) }}">
      @if($canPostCalendar && !$e->isClosed())<button type="button" class="btn btn-outline-primary" data-entry-action="edit">ویرایش</button><button type="button" class="btn btn-outline-success" data-entry-action="status">تعیین وضعیت / لغو</button>@endif
      <button type="button" class="btn btn-outline-secondary" data-entry-action="history">سابقه</button>
    </div>
   </article>
  @empty<p class="scq-note">برای این ماه موردی ثبت نشده است.</p>@endforelse
  <p class="scq-note" id="emptyDay" hidden>در این روز موردی ثبت نشده است.</p>
 </div>
</dialog>

<dialog id="archiveDetails" aria-labelledby="archiveTitle">
 <header class="scq-modal-head"><h5 id="archiveTitle">بایگانی لغوشده‌های {{ $fa($start->format('F Y')) }}</h5><button type="button" class="btn btn-outline-secondary btn-sm" data-close="archiveDetails">بستن</button></header>
 <div class="scq-modal-body">
 @forelse($archived as $e)
  <article class="scq-entry scq-entry-cancelled" data-archived-entry="{{ $e->id }}">
   <div class="scq-head"><strong>{{ $e->party }}</strong><strong>{{ $money($e->amount) }}</strong></div>
   <p class="scq-note">{{ $e->kind==='issued'?'چک صادره':($e->kind==='promise'?'تعهد • '.$e->categoryLabel():'چک مشتری') }} • موعد: {{ $fa(\Morilog\Jalali\Jalalian::fromDateTime($e->calendarDate())->format('Y/m/d')) }} @if($e->cheque_number) • شماره: {{ $fa($e->cheque_number) }} @endif</p>
   @if($e->notes)<p class="scq-note">{{ $e->notes }}</p>@endif
   @if($e->status_reason)<p class="scq-note">دلیل لغو: {{ $e->status_reason }}</p>@endif
   <span class="scq-state scq-state-cancelled">لغوشده</span>
   <div class="scq-manage-actions" data-manage-entry="{{ json_encode(['id'=>$e->id,'party'=>$e->party],JSON_UNESCAPED_UNICODE) }}"><button type="button" class="btn btn-outline-secondary" data-entry-action="history">سابقه</button></div>
  </article>
 @empty<p class="scq-note">در این ماه مورد لغوشده‌ای وجود ندارد.</p>@endforelse
 </div>
</dialog>
