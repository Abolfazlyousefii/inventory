<header @class(['co-heading', 'ci-heading', 'ci-heading--'.($headingAccent ?? 'default')])>
    <div class="ci-heading-main">
        <span class="ci-heading-icon">@include('correspondence.icon',['icon'=>'office-mail'])</span>
        <div><h1>مکاتبات اداری</h1><p>{{ $headingSubtitle ?? 'کارتابل من' }}</p></div>
    </div>
    @if(isset($headingActionUrl))
        <a class="co-button {{ ($headingActionIcon ?? 'plus') === 'plus' ? 'co-primary' : '' }}" href="{{ $headingActionUrl }}">@include('correspondence.icon',['icon'=>$headingActionIcon ?? 'plus']) {{ $headingActionLabel }}</a>
    @endif
</header>
