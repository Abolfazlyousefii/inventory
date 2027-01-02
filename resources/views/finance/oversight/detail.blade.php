<article class="op-doc">
    <header class="op-doc-top">
        <div>
            <span class="op-doc-label">{{ $tabs[$tab]['label'] }}</span>
            <h2 id="op-doc-title">{{ $fa($detail['title']) }}</h2>
            @if(filled($detail['subtitle'] ?? null))<p>{{ $fa($detail['subtitle']) }}</p>@endif
        </div>
        @if($fragment)
            <div class="op-tools">
                <button type="button" class="op-link" data-op-back hidden>بازگشت</button>
                <button type="button" class="op-close" data-op-close aria-label="بستن جزئیات" autofocus>@include('finance.oversight.icon',['icon'=>'close'])</button>
            </div>
        @else
            <a class="op-link" href="{{ route('finance.oversight.'.$tab, $listParams) }}">بازگشت به فهرست</a>
        @endif
    </header>
    <dl class="op-facts">
        @foreach($detail['facts'] as $fact)
            <div><dt>{{ $fact['label'] }}</dt><dd>@include('finance.oversight.cell', ['cell'=>$fact['value']])</dd></div>
        @endforeach
    </dl>
    @if(filled($detail['note'] ?? null))<p class="op-note">{{ $fa($detail['note']) }}</p>@endif
    <h3>{{ $fa($detail['heading']) }}</h3>
    @include('finance.oversight.table', ['block'=>$detail, 'main'=>false])
</article>
