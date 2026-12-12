@extends('layouts.app')
@section('title', 'کنترل انبارگردانی')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/inventory-count-freeze.css') }}?v={{ filemtime(public_path('css/inventory-count-freeze.css')) }}">
@endpush
@section('content')
@php
    $active = (bool) ($state?->enabled);
    $fa = static fn ($value) => strtr((string) $value, array_combine(range(0, 9), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
    $previousCategoryIds = array_map('intval', array_filter((array) old('category_ids', []), 'is_numeric'));
    $initialScope = old('all_products') === '1' ? 'all' : ($previousCategoryIds ? 'category' : 'product');
@endphp
<div class="count-freeze" dir="rtl">
    <header class="cf-hero">
        <div>
            <a href="{{ route('stocktake.index') }}" class="cf-crumb">آرشیو انبارگردانی <span aria-hidden="true">‹</span> انبار مرکزی</a>
            <h1>کنترل انبارگردانی</h1>
            <p>{{ $active ? 'محدودهٔ فعال و وضعیت عملیات انبار مرکزی' : 'محدودهٔ شمارش و اثر آن بر رزروها را پیش از شروع بررسی کنید.' }}</p>
        </div>
        <span class="cf-state {{ $active ? 'is-active' : '' }}">{{ $active ? 'فعال' : 'غیرفعال' }}</span>
    </header>
    @if($errors->any())
        <div class="cf-error" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    @if($active)
        @include('inventory-count-freeze.active')
    @else
        <form data-preview="{{ route('inventory-count-freeze.preview', [], false) }}" data-selected="{{ $previousProducts->toJson() }}" id="freeze-form" method="POST" action="{{ route('inventory-count-freeze.update') }}">
            @csrf
            <input type="hidden" name="version" value="{{ $state?->version ?? 0 }}">
            <input type="hidden" name="enabled" value="1">
            <input type="hidden" name="return_to" value="control">
            <input id="cf-all" type="hidden" name="all_products" value="0">
            <ol class="cf-steps" aria-label="مراحل شروع انبارگردانی">
                <li id="cf-step-scope" aria-current="step"><span>۱</span> انتخاب محدوده</li>
                <li id="cf-step-review"><span>۲</span> بررسی اثر و شروع</li>
            </ol>
            <div class="cf-panel" id="cf-choose">
                <div class="cf-heading"><h2 id="cf-choose-heading" tabindex="-1">کدام کالاها را می‌شمارید؟</h2></div>
                <div class="cf-modes" id="cf-scope" role="group" aria-label="نوع محدوده">
                    @foreach(['product' => 'کالاهای مشخص', 'category' => 'دسته و زیردسته', 'all' => 'تمام انبار مرکزی'] as $mode => $text)
                        <button type="button" data-mode="{{ $mode }}" aria-pressed="{{ $initialScope === $mode ? 'true' : 'false' }}">{{ $text }}</button>
                    @endforeach
                </div>
 <fieldset id="cf-category-panel" hidden disabled><input id="cf-search" type="search" placeholder="جست‌وجوی دسته‌بندی…" aria-label="جست‌وجوی دسته‌بندی"><div class="cf-categories">@foreach($categories as $category)<label data-category="{{$category->name}} {{$category->parent?->name}}"><input type="checkbox" name="category_ids[]" value="{{$category->id}}" @checked(in_array($category->id, $previousCategoryIds, true))> <span>{{$category->name}}<small>{{$category->parent?->name??'دستهٔ اصلی'}}</small></span></label>@endforeach</div><small>انتخاب دستهٔ اصلی، تمام زیردسته‌های آن را هم شامل می‌شود. </small></fieldset>
 <fieldset id="cf-product-panel" hidden disabled>
 <div class="cf-product-picker">
 <div class="cf-product-filters">
     <label for="cf-product-category">دسته‌بندی
         <select id="cf-product-category">
             <option value="">همه دسته‌ها</option>
             @foreach($categories as $category)
                 <option value="{{ $category->id }}">{{ $category->parent ? $category->parent->name.' / ' : '' }}{{ $category->name }}</option>
             @endforeach
         </select>
     </label>
     <label for="cf-product-search">نام یا کد کالا
         <input id="cf-product-search" type="search" maxlength="100" placeholder="نام یا کد را بنویسید…" autocomplete="off" data-url="{{ route('inventory-count-freeze.products', [], false) }}">
     </label>
 </div>
 <div class="cf-product-workspace">
     <div class="cf-product-pane">
         <div class="cf-product-pane-heading"><h3>نتایج جست‌وجو</h3></div>
         <p id="cf-product-status" class="cf-product-status" role="status">یک دسته انتخاب کنید یا نام یا کد کالا را بنویسید.</p>
         <div id="cf-product-results" class="cf-product-results" aria-label="نتایج جست‌وجوی کالا"></div>
         <div class="cf-product-actions" id="cf-product-actions" hidden>
             <button id="cf-product-more" type="button" hidden>نمایش کالاهای بیشتر</button>
         </div>
     </div>
     <div class="cf-product-pane cf-selection-pane">
         <div class="cf-product-pane-heading">
             <h3>کالاهای انتخاب‌شده <span id="cf-product-count" aria-live="polite"></span></h3>
             <button id="cf-product-clear" type="button" hidden>پاک کردن همه</button>
         </div>
         <div id="cf-product-selected" class="cf-product-list"></div>
     </div>
 </div>
 </div>
 </fieldset>

                <p id="cf-all-panel" class="cf-info" hidden>همهٔ کالاهای انبار مرکزی در محدودهٔ شمارش قرار می‌گیرند.</p>
                <div class="cf-actions cf-choose-actions">
                    <p id="cf-result" role="status" aria-live="polite"></p>
                    <button class="cf-button cf-primary" id="cf-preview" type="button">بررسی اثر</button>
                </div>
            </div>
            <div class="cf-panel" id="cf-review" hidden>
                <div class="cf-heading"><div><h2 id="cf-review-heading" tabindex="-1">اثر انبارگردانی</h2><p id="cf-review-scope"></p></div><button class="cf-button cf-quiet" id="cf-edit-scope" type="button">ویرایش محدوده</button></div>
                <dl class="cf-metadata cf-impact">
                    <div><dt>کالاهای محدوده</dt><dd id="cf-impact-products"></dd></div>
                    <div><dt>بسته‌های وابسته</dt><dd id="cf-impact-bundles"></dd></div>
                    <div><dt>پیش‌فاکتورهای درگیر</dt><dd id="cf-impact-orders"></dd></div>
                </dl>
                <div id="cf-site-block" class="cf-error" hidden><strong>شروع مسدود است</strong><p id="cf-site-orders"></p></div>
                <p id="cf-data-block" class="cf-error" hidden></p>
                <details class="cf-detail" open>
                    <summary>جزئیات رزروها و پیش‌فاکتورها</summary>
                    <p id="cf-impact-note"></p>
                    <div class="cf-table-wrap" id="cf-order-table" hidden>
                        <table class="cf-table">
                            <thead><tr><th scope="col">شمارهٔ پیش‌فاکتور</th><th scope="col">اثر پس از شروع</th></tr></thead>
                            <tbody id="cf-order-rows"></tbody>
                        </table>
                    </div>
                    <p id="cf-order-limit" hidden>نمایش ۳۰ پیش‌فاکتور اول.</p>
                </details>
                <div id="cf-start-controls" hidden>
                    <label class="cf-check"><input id="cf-confirm" name="acknowledge" value="1" type="checkbox" disabled> محدوده و اثر آزادسازی رزروها را بررسی کردم.</label>
                    <div class="cf-actions"><button class="cf-button cf-primary" id="cf-enable" disabled>شروع انبارگردانی</button></div>
                </div>
            </div>
        </form>
    @endif
    <details class="cf-panel cf-secondary">
        <summary>سوابق اخیر انبارگردانی</summary>
        @forelse($history as $entry)
            <div class="cf-history-row">
                <strong>{{ $entry->action === 'inventory_count_freeze.enabled' ? 'شروع انبارگردانی' : 'پایان انبارگردانی' }}</strong>
                <span>{{ $entry->user?->name ?? '—' }} · {{ $entry->occurred_at ? \Morilog\Jalali\Jalalian::fromDateTime($entry->occurred_at)->format('Y/m/d H:i') : '—' }}</span>
            </div>
        @empty
            <p>در سوابق اخیر، شروع یا پایانی ثبت نشده است.</p>
        @endforelse
    </details>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/inventory-count-freeze.js') }}?v={{ filemtime(public_path('js/inventory-count-freeze.js')) }}" defer></script>
@endpush
