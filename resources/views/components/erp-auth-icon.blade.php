@props(['name'])
<svg {{ $attributes->merge(['class' => 'erp-auth-icon']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('lock') <rect x="5.5" y="10" width="13" height="11" rx="2"/><path d="M8.5 10V6a3.5 3.5 0 0 1 7 0v4M12 14v3"/> @break
        @case('phone') <rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M10 18h4"/> @break
        @case('mail') <rect x="2.5" y="5" width="19" height="14" rx="1.5"/><path d="m3 6 9 7 9-7"/> @break
        @case('eye') <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z"/><circle cx="12" cy="12" r="2.5"/><path class="erp-auth-eye-slash" d="m3 3 18 18"/> @break
        @case('shield') <path d="M12 2.5 21 6v5c0 5-4 8.5-9 10.5C7 19.5 3 16 3 11V6Z"/><path d="m8.5 12 2.5 2.5 4.5-5"/> @break
        @case('check') <path d="m5 12 4 4 10-10"/> @break
        @case('arrow') <path d="M19 12H5m7-7-7 7 7 7"/> @break
        @case('close') <path d="m6 6 12 12M18 6 6 18"/> @break
    @endswitch
</svg>
