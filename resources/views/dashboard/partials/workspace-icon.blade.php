<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
    @switch($icon)
        @case('home')<path d="m3 10 9-7.5 9 7.5v9a2 2 0 0 1-2 2h-4v-7H9v7H5a2 2 0 0 1-2-2z"/>@break
        @case('create')<path d="M12 4v16M4 12h16" stroke-width="2.2"/>@break
        @case('tasks')<rect x="4" y="4.5" width="16" height="17" rx="3"/><rect x="8" y="2" width="8" height="5" rx="1.5" fill="var(--work-icon-bg, var(--app-surface))"/><path d="m8 14 2.5 2.5L16 11"/>@break
        @case('orders')<path d="M5 3h14v18l-3.5-2-3.5 2-3.5-2L5 21zM9 8h6M9 12h4"/>@break
        @case('calls')<path d="M3 13v-2a9 9 0 0 1 18 0v5a4 4 0 0 1-4 4h-3M5 11h2v7H5a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2Zm14 0h-2v7h2a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2Z"/><rect x="10" y="19" width="4" height="2.5" rx="1.2"/>@break
        @case('reviews')<path d="M13 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10M13 3v7h7l-7-7ZM8 15l2.4 2.5 5-5"/>@break
        @case('finance')<path d="M3 8V6a2 2 0 0 1 2-2h13v4M3 7a2 2 0 0 0 2 1h16v12H5a2 2 0 0 1-2-2zM21 12h-5a2 2 0 0 0 0 4h5"/>@break
        @case('accounts')<path d="M4 5h16M4 12h8M4 19h8"/><circle cx="18" cy="16" r="4"/>@break
        @case('inbox')<rect x="2.5" y="4.5" width="19" height="15" rx="3"/><path d="m3 7 9 6 9-6"/>@break
        @case('customize')<path d="M3 7h3m4 0h11M3 17h11m4 0h3"/><circle cx="8" cy="7" r="2.5"/><circle cx="16" cy="17" r="2.5"/>@break
        @case('tools')<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>@break
        @case('arrow')<path d="M20 12H4m6-6-6 6 6 6"/>@break
        @case('chevron')<path d="m6 9 6 6 6-6"/>@break
        @case('attention')<circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 3h.01"/>@break
        @case('cart')<path d="M2 4h3l2.5 11H19l2-8H6"/><circle cx="9" cy="19.5" r="1.5"/><circle cx="18" cy="19.5" r="1.5"/>@break
        @case('sales')<path d="M3 4h2l2 11h11l2-8H6M9 20h.01M17 20h.01"/>@break
        @case('products')<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 5v10l9 5 9-5V8M12 13v10"/>@break
        @case('collection')
        @case('warehouse')<path d="m3 9 9-6 9 6v12H3V9Zm4 12v-8h10v8M7 17h10"/>@break
        @case('shipping')<path d="M3 5h11v12H3V5Zm11 5h4l3 4v3h-7M7 20a2 2 0 1 0 0-4 2 2 0 0 0 0 4Zm11 0a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z"/>@break
        @case('management')
        @case('chart')<path d="M4 3v18h17M8 16v-5M13 16V7M18 16V4"/>@break
        @case('customers')
        @case('people')<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8-7a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-4"/>@break
        @case('calendar')<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M8 3v4M16 3v4M8 14h2M14 14h2M8 17h2"/>@break
        @case('calculator')<rect x="6" y="3" width="12" height="18" rx="2"/><path d="M9 6h6v4H9ZM9 14h.01M15 14h.01M9 17h.01M15 17h.01"/>@break
        @case('settings')<path d="M4 7h16M4 17h16M8 4v6M16 14v6"/>@break
        @default<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>
    @endswitch
    </svg>
