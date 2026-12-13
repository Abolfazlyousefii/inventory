<nav class="tabs card-section-tabs" aria-label="کارت و درخواست‌ها">
    <a href="{{ route('seller-card.show') }}" @if(request()->routeIs('seller-card.show')) aria-current="page" @endif>
        <svg class="icon" aria-hidden="true"><use href="#seller-card-icon-qr"/></svg> کارت ویزیت من
    </a>
    <a href="{{ route('seller-card.inbox') }}" @if(request()->routeIs('seller-card.inbox', 'seller-card.followup')) aria-current="page" @endif>
        <svg class="icon" aria-hidden="true"><use href="#seller-card-icon-inbox"/></svg> درخواست‌ها
    </a>
</nav>
