@php
    $path = match ($icon) {
        'purchases' => 'M3 5h2l2.5 11H19l2-8H6m3.2 11a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm10 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0ZM13 2v5m-2-2 2 2 2-2',
        'shipping' => 'M3 17V5h11v12H9m5-9h4l3 4v5h-1m-5 0h-1m-9 0H3m6 0a2 2 0 1 1-4 0 2 2 0 0 1 4 0Zm11 0a2 2 0 1 1-4 0 2 2 0 0 1 4 0ZM14 12h7',
        'returns' => 'M4 10V5m0 5h5m-5 0a8.5 8.5 0 1 1 .7 6M12 8v5l3 1.5',
        'suppliers' => 'M4 21V9m16 12V9M2 21h20M3 9l2-6h14l2 6a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0Zm6 12v-6h6v6',
        'search' => 'M18 10.5a7.5 7.5 0 1 1-15 0 7.5 7.5 0 0 1 15 0ZM16 16l5 5',
        'calendar' => 'M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Zm3-3v6m8-6v6M3 11h18',
        'lock' => 'M6 10h12a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2Zm2 0V7a4 4 0 0 1 8 0v3m-4 5v2',
        'close' => 'M6 6l12 12M6 18 18 6',
        'next' => 'm14 6-6 6 6 6',
        'prev' => 'm10 6 6 6-6 6',
    };
@endphp
<svg class="op-icon" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $path }}"/></svg>
