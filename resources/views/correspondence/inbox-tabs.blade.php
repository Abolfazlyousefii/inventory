@php
    $tabs = ['all'=>['همه','inbox'], 'letter'=>['مکاتبه','office-mail']];
    if ($box === 'inbox') {
        $tabs += ['to'=>['مستقیم','mail'], 'cc'=>['رونوشت','copy']];
    }
    if ($showPaymentFilters) {
        foreach ($paymentLabels as $kind => $label) {
            $tabs[$kind] = [$label, 'file'];
        }
    }
@endphp
<nav class="ci-kind-nav" aria-label="فیلتر نوع سند">
    @foreach($tabs as $tabKey=>[$label,$icon])
        @php
            $params = \Illuminate\Support\Arr::except($filters, ['recipient_kind','entry_kind']) + ['box' => $box];
            if (in_array($tabKey, ['to','cc'], true)) {
                $params['recipient_kind'] = $tabKey;
            } elseif ($tabKey !== 'all') {
                $params['entry_kind'] = $tabKey;
            }
            if (isset($paymentLabels[$tabKey])) {
                $params = \Illuminate\Support\Arr::except($params, ['priority','read','near','attention']);
            }
            $activeTab = ($recipientKind ?? $entryKind ?? 'all') === $tabKey;
        @endphp
        <a @class(['ci-kind-link', 'is-active' => $activeTab]) href="{{ route('correspondence.index', $params) }}" data-ci-kind-filter="{{ $tabKey }}" @if($activeTab) aria-current="page" @endif>
            @include('correspondence.icon',['icon'=>$icon])<span>{{ $label }}</span>
            @if(isset($inboxKindCounts[$tabKey]))<strong>{{ $fa($inboxKindCounts[$tabKey]) }}</strong>@endif
        </a>
    @endforeach
</nav>
