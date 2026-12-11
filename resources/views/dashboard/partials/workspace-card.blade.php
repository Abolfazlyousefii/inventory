<a class="workspace-card tone-{{ $card['tone'] }}" href="{{ $card['url'] }}" data-workspace-route="{{ $card['route'] }}">
    <span class="workspace-card-icon" aria-hidden="true">@include('dashboard.partials.workspace-icon', ['icon' => $card['icon']])</span>
    <strong>{{ $card['title'] }}</strong><span class="workspace-card-group">{{ $card['group'] }}</span><span class="workspace-card-arrow" aria-hidden="true">←</span>
</a>
