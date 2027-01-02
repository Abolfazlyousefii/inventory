@extends('layouts.app')
@section('title', 'نظارت بر عملیات')
@section('page-title', 'نظارت بر عملیات')
@section('content_class', 'app-content-wide')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/operations-overview.css') }}?v={{ filemtime(public_path('css/operations-overview.css')) }}">
@endpush
@section('content')
<section class="ops" aria-label="نظارت بر عملیات">
    <header class="op-top">
        <nav class="op-tabs" aria-label="بخش‌های نظارت">
            @foreach($tabs as $key => $meta)
                <a href="{{ route('finance.oversight.'.$key, $dates) }}" @if($key === $tab) aria-current="page" @endif>
                    @include('finance.oversight.icon', ['icon' => $key]){{ $meta['label'] }}
                </a>
            @endforeach
        </nav>
        <span class="op-read">@include('finance.oversight.icon', ['icon'=>'lock']) فقط مشاهده</span>
    </header>
    @if($detail)
        <section class="op-panel op-standalone">@include('finance.oversight.detail')</section>
    @else
        @if($listing)
            <dl class="op-stats">
                @foreach($listing['stats'] as $stat)
                    <div><dt>{{ $stat['label'] }}</dt><dd><bdi dir="ltr">{{ $fa($stat['value']) }}</bdi> <small>{{ $stat['unit'] ?? '' }}</small></dd></div>
                @endforeach
            </dl>
        @endif
        <section class="op-panel" aria-label="{{ $tabs[$tab]['label'] }}">
            <form class="op-filters" role="search" action="{{ $base }}" method="get">
                <label class="op-query">
                    <span>جست‌وجو</span>
                    <span class="op-field">@include('finance.oversight.icon', ['icon'=>'search'])
                        <input type="search" name="q" maxlength="100" value="{{ $fa($params['q'] ?? '') }}" placeholder="{{ $tabs[$tab]['search'] }}" autocomplete="off">
                    </span>
                </label>
                @if($statuses)
                    <label class="op-filter-status" id="op-status">
                        <span>وضعیت</span>
                        <select class="form-select" name="status">
                            <option value="">همه وضعیت‌ها</option>
                            @foreach($statuses as $key=>$label)
                                <option value="{{ $key }}" @selected(($params['status'] ?? '') === (string)$key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @foreach(['from'=>'از', 'to'=>'تا'] as $key=>$word)
                    <label class="op-date" id="op-{{ $key }}">
                        <span>{{ $word }} {{ $tabs[$tab]['date'] }}</span>
                        <span class="op-field">@include('finance.oversight.icon', ['icon'=>'calendar'])
                            <input type="text" dir="ltr" data-jdp data-jdp-only-date inputmode="numeric" maxlength="10"
                                autocomplete="off" name="{{ $key }}" value="{{ $fa($params[$key] ?? '') }}" placeholder="سال/ماه/روز">
                        </span>
                    </label>
                @endforeach
                <div class="op-buttons">
                    <button class="op-go" type="submit">اعمال فیلتر</button>
                    <button type="button" class="op-toggle" hidden aria-controls="op-status op-from op-to"
                        aria-expanded="{{ $error || $dates || !empty($params['status']) ? 'true' : 'false' }}">
                        فیلترها @include('finance.oversight.icon', ['icon'=>'next'])
                    </button>
                    @if($error || array_diff_key($listParams, ['page'=>true]))
                        <a class="op-clear" href="{{ $base }}">پاک کردن</a>
                    @endif
                </div>
            </form>
            @if($error)
                <p class="op-alert" role="alert">{{ $error }}</p>
            @else
                @include('finance.oversight.table', ['block'=>$listing, 'main'=>true])
            @endif
        </section>
        <dialog class="op-modal" aria-labelledby="op-doc-title">
            <div class="op-dialog-content"></div>
        </dialog>
    @endif
</section>
@endsection
@push('scripts')
<script defer src="{{ asset('js/operations-overview.js') }}?v={{ filemtime(public_path('js/operations-overview.js')) }}"></script>
@endpush
