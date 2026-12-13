<article class="cf-task cf-task-{{ $task->status }} {{ $task->status==='open' && $task->due_at->isPast()?'cf-overdue':'' }}">
<div class="cf-task-title"><strong>{{ $task->title }}</strong><span class="cf-badge">{{ \App\Models\CustomerFollowup::statuses()[$task->status] }}@if($task->status==='open' && $task->due_at->isPast()) · عقب‌افتاده@endif</span></div>
@if(!($compact??false))<a class="cf-customer" href="{{ route('commercial.customers.show',[$task->customer_id,'tab'=>'activity']) }}">{{ $task->customer->display_name }} · کد {{ $task->customer->crm_customer_id?:$task->customer_id }} ←</a>@endif
<div class="cf-task-meta"><time>{{ \App\Support\JalaliDate::dateTime($task->due_at) }}</time><span>مسئول: {{ $task->assignee?->name }}</span></div>
@if($task->status==='open' && !($history??false) && $task->assigned_to===auth()->id())
<a class="cf-customer" href="{{ route('commercial.sales-activity.task',$task->id) }}">ثبت نتیجه، تغییر موعد یا لغو ←</a>
@elseif($task->status!=='open')<div class="cf-result">{{ $task->result?:'پیگیری انجام شد.' }}<small>{{ $task->closer?->name }} · {{ \App\Support\JalaliDate::dateTime($task->closed_at) }}</small></div>@endif
</article>
