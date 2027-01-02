@php
    $rows = $block['rows'];
    $paged = $rows instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator;
    $pageKey = $main ? 'page' : 'detail_page';
@endphp
@if(count($rows))
    <table class="op-table">
        <thead><tr>
            @foreach($block['columns'] as $label)<th scope="col">{{ $label }}</th>@endforeach
            @if($main)<th scope="col"><span class="visually-hidden">جزئیات</span></th>@endif
        </tr></thead>
        <tbody>
        @foreach($rows as $row)
            <tr>
                @foreach($row['cells'] as $idx=>$cell)
                    <td data-label="{{ $block['columns'][$idx] }}">@include('finance.oversight.cell', ['cell'=>$cell])</td>
                @endforeach
                @if($main)
                    <td class="op-action">
                        <a data-op-open class="op-view" href="{{ route('finance.oversight.'.$tab, ['detail'=>$row['id']] + $listParams) }}">
                            {{ $tab==='suppliers' ? 'سوابق خرید' : 'جزئیات' }}<span class="visually-hidden"> {{ $fa(data_get($row['cells'][0], 'text', $row['id'])) }}</span>
                            @include('finance.oversight.icon', ['icon'=>'next'])
                        </a>
                    </td>
                @endif
            </tr>
        @endforeach
        </tbody>
    </table>
@else
    <div class="op-empty">
        @if($paged && $rows->total())
            این صفحه خالی است.
            <a class="op-link" @if(!$main) data-op-page @endif href="{{ route('finance.oversight.'.$tab, [$pageKey => 1] + $params) }}">صفحه اول</a>
        @elseif($main && $listParams)
            نتیجه‌ای با این فیلترها پیدا نشد. <a class="op-link" href="{{ $base }}">نمایش همه</a>
        @else
            {{ $main ? 'هنوز سندی برای نمایش وجود ندارد.' : 'ردیفی برای نمایش وجود ندارد.' }}
        @endif
    </div>
@endif
@if($paged && count($rows))
    <nav class="op-pages" aria-label="صفحه‌بندی {{ $main ? 'فهرست' : 'جزئیات' }}">
        <span>{{ $fa($rows->firstItem()) }} تا {{ $fa($rows->lastItem()) }} از {{ $fa($rows->total()) }}</span>
        @if($rows->hasPages())
            <div>
                @foreach([-1=>'قبلی', 1=>'بعدی'] as $step=>$label)
                    @php $num = $rows->currentPage() + $step; @endphp
                    @if($num>0 && $num <= $rows->lastPage())
                        <a @if(!$main) data-op-page @endif href="{{ route('finance.oversight.'.$tab, [$pageKey => $num] + $params) }}">{{ $label }}</a>
                    @else
                        <span aria-disabled="true">{{ $label }}</span>
                    @endif
                @endforeach
            </div>
        @endif
    </nav>
@endif
