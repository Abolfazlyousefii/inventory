<nav id="mobile-work-nav" aria-label="دسترسی سریع موبایل" dir="rtl">
    <div class="work-dock">
        @foreach($mobileWorkNav as $item)
            <a href="{{ $item['url'] }}" data-mobile-key="{{ $item['key'] }}"
               @class(['work-dock-link', 'is-primary' => $item['primary']])
               @if($item['active']) aria-current="page" @endif>
                <span class="work-dock-icon" aria-hidden="true">
                    @include('dashboard.partials.workspace-icon', ['icon' => $item['icon']])
                    @if($item['key'] === 'tasks')
                        <b data-mobile-task-count hidden></b>
                    @endif
                </span>
                <span class="work-dock-label">{{ $item['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>
