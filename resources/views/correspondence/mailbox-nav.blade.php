@php
    $boxes = \App\Http\Controllers\CorrespondenceController::BOXES;
    $tabs = ['inbox'=>'ورودی','sent'=>'ارسالی','drafts'=>'پیش‌نویس','received'=>$boxes['received'],'referred'=>$boxes['referred'],'archive'=>$boxes['archive']];
    $icons = ['inbox'=>'inbox','sent'=>'send','drafts'=>'drafts','received'=>'referral-in','referred'=>'referral-out','archive'=>'archive'];
@endphp
<nav class="ci-nav" aria-label="صندوق‌های مکاتبات">
    @foreach($tabs as $key=>$label)
        <a @class(['ci-tab', 'is-active' => $box === $key]) href="{{ route('correspondence.index',['box'=>$key]) }}" data-ci-box="{{ $key }}" @if($box === $key) aria-current="page" @endif>
            @include('correspondence.icon',['icon'=>$icons[$key]])<span>{{ $label }}</span>
        </a>
    @endforeach
</nav>
