{{-- Decorative, local icons. Action labels provide accessible names. --}}
<svg class="learning-admin-action-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($icon)
        @case('plus') <path d="M12 5v14M5 12h14"/> @break
        @case('list-video') <path d="M3 6h12M3 12h8M3 18h12"/><path d="m16 10 5 3-5 3z"/> @break
        @case('edit') <path d="m14.5 5.5 4 4M4 20l4.5-1 12-12a2.8 2.8 0 0 0-4-4l-12 12L4 20z"/> @break
        @case('play') <rect x="3" y="4" width="18" height="16" rx="3"/><path d="m10 8 5 4-5 4z"/> @break
        @case('eye') <path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6z"/><circle cx="12" cy="12" r="2.5"/> @break
        @case('check') <path d="m5 12 4 4L19 6"/> @break
        @case('filter') <path d="M4 6h16M7 12h10M10 18h4"/> @break
        @case('reset') <path d="M3 12a9 9 0 1 1 2.6 6.4M3 4v8h8"/> @break
        @case('arrow-right') <path d="M5 12h14m-6-6 6 6-6 6"/> @break
        @case('message') <path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H5l1.8-3A7.5 7.5 0 1 1 20 11.5z"/><path d="M9 10h6M9 14h4"/> @break
        @case('trash') <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/> @break
    @endswitch
</svg>
