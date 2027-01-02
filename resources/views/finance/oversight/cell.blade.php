@php
    $data = is_array($cell) ? $cell : ['text' => $cell];
    $text = $data['text'] ?? null;
    $target = $data['link'] ?? null;
@endphp
@if($target && isset($tabs[$target['tab']]))
    <a class="op-link" data-op-open href="{{ route('finance.oversight.'.$target['tab'], ['detail'=>$target['id']] + $dates) }}"><bdi>{{ $fa($text) }}</bdi></a>
@elseif(isset($data['tone']))
    <span class="op-badge op-{{ $data['tone'] }}">{{ $fa($text) }}</span>
@else
    <bdi @class(['op-number'=>is_int($text)])>{{ $text !== null && $text !== '' ? $fa($text) : '—' }}</bdi>
@endif
@if(filled($data['sub'] ?? null))<small class="op-sub"><bdi>{{ $fa($data['sub']) }}</bdi></small>@endif
