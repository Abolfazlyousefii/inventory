<nav class="ci-kind-nav" aria-label="بخش‌های صندوق ورودی">
    @foreach(['all'=>['همه','inbox'], 'to'=>['مستقیم','mail'], 'cc'=>['رونوشت','copy']] as $tabKey=>[$label,$icon])
        @php
            $params = \Illuminate\Support\Arr::except($filters ?? [], ['recipient_kind']) + ['box' => 'inbox'];
            if ($tabKey !== 'all') $params['recipient_kind'] = $tabKey;
            $activeTab = !isset($workflowPrefix) && ($recipientKind ?? 'all') === $tabKey;
        @endphp
        <a @class(['ci-kind-link', 'is-active' => $activeTab]) href="{{ route('correspondence.index', $params) }}" data-ci-kind-filter="{{ $tabKey }}" @if($activeTab) aria-current="page" @endif>
            @include('correspondence.icon',['icon'=>$icon])<span>{{ $label }}</span>
            @if(isset($inboxKindCounts[$tabKey]))<strong>{{ $fa($inboxKindCounts[$tabKey]) }}</strong>@endif
        </a>
    @endforeach
    @canAnyPermission(['personnel.payment-requests.use','personnel.payment-requests.review'])
        @foreach(['correspondence.advances'=>'مساعده', 'correspondence.expenses'=>'تأییدیه پرداخت'] as $prefix=>$label)
            @php($activeTab = ($workflowPrefix ?? null) === $prefix)
            <a @class(['ci-kind-link', 'is-active' => $activeTab]) href="{{ route($prefix.'.index') }}" @if($activeTab) aria-current="page" @endif>
                @include('correspondence.icon',['icon'=>'file'])<span>{{ $label }}</span>
            </a>
        @endforeach
    @endcanAnyPermission
</nav>
