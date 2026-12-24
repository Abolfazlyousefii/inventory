@php
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $tabs = ['inbox'=>'ورودی','sent'=>'ارسالی','drafts'=>'پیش‌نویس','received'=>$boxes['received'],'referred'=>$boxes['referred'],'archive'=>$boxes['archive']];
    $icons = ['inbox'=>'inbox','sent'=>'send','drafts'=>'drafts','received'=>'referral-in','referred'=>'referral-out','archive'=>'archive'];
    if (!empty($filters['attention'])) {
        $tabs = ['search'=>'همه موارد'] + $tabs;
        $icons['search'] = 'search';
    }
@endphp
<nav class="ci-nav" aria-label="صندوق‌های مکاتبات">
    @foreach($tabs as $key=>$label)
        @php
            $target = ['box'=>$key];
            if (!empty($filters['attention']) && in_array($key, \App\Services\Correspondence\MailboxPayments::BOXES, true)) {
                $target += ['attention'=>1, 'entry_kind'=>$entryKind];
            }
        @endphp
        <a @class(['ci-tab', 'ci-tab--'.$key, 'is-active' => $box === $key]) href="{{ route('correspondence.index',$target) }}" data-ci-box="{{ $key }}" @if($box === $key) aria-current="page" @endif>
            @include('correspondence.icon',['icon'=>$icons[$key]])<span>{{ $label }}</span>
        </a>
    @endforeach
</nav>
