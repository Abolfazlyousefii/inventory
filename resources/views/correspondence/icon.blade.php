<svg class="co-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($icon)
        @case('office-mail') <path d="M7 12V4a1 1 0 0 1 1-1h8l4 4v5M16 3v5h4M10 7h3M10 10h6"/><rect x="3" y="12" width="18" height="9" rx="2"/><path d="m4 13 8 5 8-5"/> @break
        @case('sliders') <path d="M4 6h7m4 0h5M4 12h3m4 0h9M4 18h11m4 0h1"/><circle cx="13" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/> @break
        @case('referral-in') <path d="M4 5h16M8 3v4m8-4v4M5 10v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8M12 9v7m-3-3 3 3 3-3"/> @break
        @case('referral-out') <path d="M5 5h7v4M5 5v14h14v-5M10 12h11m-4-4 4 4-4 4"/> @break
        @case('mail') <rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/> @break
        @case('inbox') <path d="M4 13 7 5h10l3 8v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><path d="M4 13h5l1 3h4l1-3h5"/> @break
        @case('send') <path d="m3 11 18-8-8 18-3-7-7-3Z M10 14 21 3"/> @break
        @case('received') <path d="M19 5 5 19M5 9v10h10"/> @break
        @case('referred') <path d="M4 5v5a5 5 0 0 0 5 5h11m-5-5 5 5-5 5"/> @break
        @case('drafts') <path d="M12 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-6M15 4l5 5M10 14l-1 4 4-1 8-8-4-4z"/> @break
        @case('copy') <rect x="7" y="7" width="13" height="13" rx="2"/><path d="M16 7V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h2m4-5h5m-5 4h5"/> @break
        @case('archive') <rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9m-9 4h4"/> @break
        @case('search') <circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4 4"/> @break
        @case('plus') <path d="M12 5v14M5 12h14"/> @break
        @case('urgent') <circle cx="12" cy="12" r="9"/><path d="M12 7v5m0 4h.01"/> @break
        @case('pending') <rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 9h8m-8 4h5m-5 4h3"/> @break
        @case('check') <path d="m5 12 4 4L19 6"/> @break
        @case('check-double') <path d="m3 12 4 4L17 6m-5 9 1 1L23 6"/> @break
        @case('near') <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/> @break
        @case('arrow') <path d="M15 6l-6 6 6 6"/> @break
        @case('back') <path d="M5 12h14m-6-6 6 6-6 6"/> @break
        @case('filter') <path d="M4 7h16M7 12h10m-7 5h4"/> @break
        @case('print') <path d="M7 8V3h10v5M7 16H5a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2h-2"/><rect x="7" y="13" width="10" height="8" rx="1"/> @break
        @case('download') <path d="M12 3v12m-5-5 5 5 5-5M4 17v3h16v-3"/> @break
        @case('wallet') <path d="M20 8V5a2 2 0 0 0-2-2H6a3 3 0 0 0 0 6h14v8a2 2 0 0 1-2 2H6a3 3 0 0 1-3-3V6"/><path d="M20 12h-4a2 2 0 0 0 0 4h4z"/> @break
        @case('receipt') <path d="M5 3h14v18l-3-2-4 2-4-2-3 2z"/><path d="M8 8h8M8 12h8M8 16h4"/> @break
        @case('file') <path d="M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10zM13 3v7h7M8 14h8m-8 3h6"/> @break
        @case('smile') <circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01"/> @break
        @case('person') <circle cx="12" cy="8" r="3"/><path d="M5 20v-2a7 7 0 0 1 14 0v2"/> @break
        @case('clip') <path d="m9 13 6-6a3 3 0 0 1 4 4l-8 8a5 5 0 0 1-7-7l9-9m-7 11 8-8"/> @break
        @case('upload') <path d="M12 16V4m-5 5 5-5 5 5"/><path d="M4 16v4h16v-4"/> @break
        @case('info') <circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/> @break
        @default <circle cx="12" cy="12" r="3"/>
    @endswitch
</svg>
