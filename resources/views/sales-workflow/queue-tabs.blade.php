<nav class="sq-tabs" aria-label="فیلتر صف">
    @foreach($tabs as $key => [$title, $value])
        <a href="{{ route('sales-workflow.index', ['filter' => $key, 'q' => $q]) }}" @if($filter === $key) aria-current="page" @endif>{{ $title }} <b>{{ $num($value) }}</b></a>
    @endforeach
</nav>
