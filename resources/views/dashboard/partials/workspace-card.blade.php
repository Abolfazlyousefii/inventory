<a class="workspace-card tone-{{ $card['tone'] }}" href="{{ $card['url'] }}" data-workspace-route="{{ $card['route'] }}">
    <span class="workspace-card-icon" aria-hidden="true">@include('dashboard.partials.workspace-icon', ['icon' => match ($card['route']) {
        'preinvoice.create' => 'cart',
        'preinvoice.my.index' => 'orders',
        'sales-workflow.index' => 'reviews',
        'preinvoice.draft.index' => 'finance',
        'account-statements.index' => 'accounts',
        'correspondence.index' => 'inbox',
        default => $card['icon'],
    }])</span>
    <strong>{{ $card['title'] }}</strong>
</a>
