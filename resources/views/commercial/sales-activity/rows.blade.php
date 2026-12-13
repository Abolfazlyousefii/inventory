@forelse($rows as $row)
    @if($kind==='reports')
        <a class="sf-record" data-sf-open href="{{ route('commercial.sales-activity.report',$row->id) }}">
            <span class="sf-record-main"><strong>{{ $row->customer?->display_name ?: 'مشتری' }} · {{ \App\Models\CustomerInteraction::kinds()[$row->kind]??$row->kind }}</strong><small>{{ $row->author?->name }} · {{ \Illuminate\Support\Str::limit($row->body,110) }}</small><small>فعالیت: {{ \App\Support\SalesActivityFormat::dateTime($row->activity_date) }} @if(!$row->activity_at) · تاریخ ثبت (قدیمی) @endif · نسخه {{ \App\Support\SalesActivityFormat::number($row->report_version) }}</small></span>
            <span class="sf-record-side"><span class="sf-badge {{ $row->review_status??'legacy' }}">{{ $row->review_label }}</span><small>{{ $row->outcome_label }}</small></span>
        </a>
    @elseif($kind==='tasks')
        <a class="sf-record" data-sf-open href="{{ route('commercial.sales-activity.task',[$row->id,'team'=>$team?1:0]) }}">
            <span class="sf-record-main"><strong>{{ $row->title }}</strong><small>{{ $row->customer?->display_name }} · {{ $row->assignee?->name }}</small><small>موعد: {{ \App\Support\SalesActivityFormat::dateTime($row->due_at) }}</small></span><span class="sf-badge {{ $row->calendar_status }}">{{ $row->calendar_status==='overdue'?'عقب‌افتاده':(\App\Models\CustomerFollowup::statuses()[$row->status]??$row->status) }}</span>
        </a>
    @else
        <article class="sf-record sf-document-row"><span class="sf-record-main"><strong>{{ $row->doc_type==='invoice'?'فاکتور':'پیش‌فاکتور' }} · {{ $row->doc_number }}</strong><small>{{ $customers->get($row->customer_id)?->display_name }} · {{ $authors->get($row->seller_id)?->name }}</small><small>تاریخ سند: {{ \App\Support\SalesActivityFormat::date($row->document_at) }}</small></span><span class="sf-record-side"><span class="sf-badge" style="--sf-color:{{ \App\Services\SalesActivity\Stages::definitions()[$row->bucket]['color'] }}">{{ $documents->exactLabel($row) }}</span><small>{{ \App\Services\SalesActivity\Stages::definitions()[$row->bucket]['label'] }}</small></span></article>
    @endif
@empty <div class="sf-empty">در این دامنه موردی وجود ندارد.</div>@endforelse
