@php
    use App\Support\SalesActivityFormat as Fmt;
    $money = static function (int $rials): \Illuminate\Support\HtmlString {
        $tomans = Fmt::number(intdiv($rials, 10)).($rials % 10 ? '٫'.Fmt::fa($rials % 10) : '');
        return new \Illuminate\Support\HtmlString('<bdi dir="ltr" data-rial="'.Fmt::number($rials).'" data-toman="'.$tomans.'">'.$tomans.'</bdi>');
    };
    $totalDebt = collect($balances)->sum(fn ($row) => max(0, $row['balance']));
    $totalOpen = collect($cheques)->sum(fn ($row) => $row['in_hand'] + $row['deposited']);
    $stateLabels = ['in_hand'=>'نزد شرکت', 'deposited'=>'نزد بانک', 'bounced'=>'برگشتی', 'unknown'=>'نیازمند بررسی'];
    $sources = ['register'=>'دفتر چک‌ها', 'archive'=>'بایگانی', 'calendar'=>'تقویم مالی'];
@endphp
<div id="diamond-report" data-updated="{{ Fmt::fa($updatedAt->format('H:i')) }}">
    <section class="cc-panel" aria-label="اعضای دایموند">
        @if($customers->isEmpty())
            <div class="dc-empty">
                <svg width="86" height="70" viewBox="0 0 94 84" fill="none" aria-hidden="true">
                    <path d="M19 35 33 19h28l14 16-28 30z" fill="currentColor" opacity=".09"/>
                    <path d="M19 35 33 19h28l14 16-28 30zM19 35h56M47 65 36 35l11-16 11 16z" stroke="currentColor" stroke-width="2.3" stroke-linejoin="round"/>
                </svg>
                @if($customers->total())
                    <a href="{{ route('sales-credit.index') }}">بازگشت به صفحهٔ اول</a>
                @else
                    <h2>هنوز مشتری دایموند ندارید</h2>
                    <p class="cc-note">برای شروع، «افزودن مشتری» را بزنید و نام یا شماره تماس را جست‌وجو کنید.</p>
                @endif
            </div>
        @else
            <div class="dc-totals">
                <div><span>{{ Fmt::number($customers->total()) }} پرونده</span>@if($customers->hasPages())<small>جمع این صفحه</small>@endif</div>
                <div>جمع بدهی <strong>{{ $money($totalDebt) }}</strong></div>
                @if($showCheques)<div>چک‌های وصول‌نشده <strong>{{ $money($totalOpen) }}</strong></div>@endif
                <span class="dc-unit" data-unit-label>تومان</span>
            </div>
            <table class="cc-table dc-accounts">
                <thead><tr>
                    <th scope="col">مشتری</th><th scope="col">ماندهٔ بدهی</th>
                    @if($showCheques)<th scope="col">چک وصول‌نشده</th>@endif
                    <th scope="col">ماندهٔ اعتبار</th><th scope="col">عملیات</th>
                </tr></thead>
                <tbody>
                @foreach($customers as $customer)
                    @php
                        $name = Fmt::fa($customer->display_name ?: $customer->company_name ?: 'بدون نام');
                        $credit = $balances[$customer->id];
                        $ch = $cheques[$customer->id] ?? null;
                        $open = $ch ? $ch['in_hand'] + $ch['deposited'] : 0;
                        $excess = $credit['excess'];
                    @endphp
                    <tr data-member="{{ $customer->id }}">
                        <td>
                            <div>
                                <strong>{{ $name }}</strong>
                                @unless($customer->is_active)<span class="cc-pill cc-warn">معلق</span>@endunless
                                <span class="cc-caption">کد {{ Fmt::fa($customer->id) }} @if($customer->mobile) · <bdi dir="ltr">{{ Fmt::fa($customer->mobile) }}</bdi>@endif</span>
                            </div>
                        </td>
                        <td data-label="ماندهٔ بدهی">
                            @if($credit['balance'] < 0)
                                <span class="dc-good">{{ $money(abs($credit['balance'])) }} بستانکار</span>
                            @elseif($credit['balance'] === 0)
                                <span class="cc-caption">تسویه</span>
                            @else
                                <strong>{{ $money($credit['balance']) }}</strong>
                            @endif
                        </td>
                        @if($showCheques)
                            <td data-label="چک وصول‌نشده">
                                <div>
                                    @if($open)<strong>{{ $money($open) }}</strong>
                                    @elseif(!$ch['unknown'] && !$ch['bounced'])<span class="cc-caption">ندارد</span>@endif
                                    @if($ch['bounced'])<span class="cc-caption dc-alert">چک برگشتی</span>@endif
                                    @if($ch['overdue'])<span class="cc-caption dc-attention">سررسید گذشته</span>@endif
                                    @if($ch['unknown'])<span class="cc-caption dc-attention">{{ Fmt::number(count(array_filter($ch['items'], fn ($i) => $i['state'] === 'unknown'))) }} برگ نیازمند بررسی</span>@endif
                                </div>
                            </td>
                        @endif
                        <td data-label="ماندهٔ اعتبار">
                            <div>
                                @if($credit['available'] === null)
                                    <span class="cc-caption">سقف تعیین نشده</span>
                                @else
                                    @if($excess)
                                        <strong class="dc-alert">{{ $money($excess) }} مازاد</strong>
                                    @else
                                        <strong class="{{ $credit['available'] <= $customer->limit_rial / 10 ? 'dc-attention' : 'dc-good' }}">{{ $money($credit['available']) }}</strong>
                                    @endif
                                    <span class="cc-caption">{{ $customer->group_id ? 'سقف مشترک' : 'سقف' }} {{ $money($customer->limit_rial) }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="dc-actions">
                                <button type="button" class="btn dc-open" aria-label="جزئیات {{ $name }} کد {{ Fmt::fa($customer->id) }}"
                                    aria-haspopup="dialog" aria-controls="dc-detail-{{ $customer->id }}">جزئیات
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>
                                </button>
                                <a class="btn dc-edit" href="{{ route('sales-credit.edit', $customer) }}" title="ویرایش" aria-label="ویرایش {{ $name }}">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M14 5l5 5M4 20l5-1L21 7a2 2 0 0 0 0-3l-1-1a2 2 0 0 0-3 0L5 15z"/></svg>
                                    <span class="visually-hidden">ویرایش</span>
                                </a>
                                <button type="button" class="btn dc-remove" aria-label="لغو عضویت {{ $name }}" title="لغو عضویت دایموند"
                                    data-name="{{ $name }}" data-version="{{ $customer->version }}" data-revision="{{ $customer->revision ?? 0 }}"
                                    data-url="{{ route('sales-credit.update', $customer) }}" aria-haspopup="dialog">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg>
                                </button>
                            </div>
                            <dialog class="dc-dialog dc-details" id="dc-detail-{{ $customer->id }}" aria-labelledby="dc-name-{{ $customer->id }}">
                                <div class="cc-block cc-row cc-heading">
                                    <div>
                                        <h2 id="dc-name-{{ $customer->id }}">{{ $name }} <small> · کد {{ Fmt::fa($customer->id) }}</small></h2>
                                        <span class="cc-caption">مبالغ به <span data-unit-label>تومان</span> · {{ Fmt::dateTime($updatedAt) }}</span>
                                    </div>
                                    <button type="button" class="btn dc-x" aria-label="بستن جزئیات" data-close autofocus>
                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
                                    </button>
                                </div>
                                <div class="cc-block">
                                    <div class="dc-pair"><span>{{ $credit['balance'] < 0 ? 'بستانکاری' : 'بدهی مشتری' }}</span><strong>{{ $money(abs($credit['balance'])) }}</strong></div>
                                    @if($customer->limit_rial)
                                        <div class="dc-pair"><span>{{ $customer->group_name ? 'سقف مشترک · '.Fmt::fa($customer->group_name) : 'سقف اعتبار' }}</span><strong>{{ $money($customer->limit_rial) }}</strong></div>
                                        <div class="dc-pair"><span>اعتبار مصرف‌شده{{ $customer->group_id ? ' در گروه' : '' }}</span><strong>{{ $money($credit['exposure']) }}</strong></div>
                                        <div class="dc-pair"><span>اعتبار باقی‌مانده</span><strong>{{ $money($credit['available']) }}</strong></div>
                                        @if($excess)<div class="dc-pair dc-alert"><span>مازاد بر سقف</span><strong>{{ $money($excess) }}</strong></div>@endif
                                    @endif
                                    <p class="cc-note">
                                        @if($customer->group_id) اعتبار باقی‌مانده برای مجموع اعضای گروه است. @endif
                                        @if($customer->limit_rial)
                                            @if($customer->include_pending_cheques)
                                                چک‌های مشمول سیاست اعتبار هم محاسبه می‌شوند@if($showCheques) ({{ $money($credit['counted_cheques']) }})@endif.
                                            @else فقط ماندهٔ بدهی از سقف کم می‌شود. @endif
                                        @endif
                                    </p>
                                    <p class="cc-note">{{ (float)$customer->rate ? 'نرخ ماهانه '.Fmt::fa((float)$customer->rate).'٪ '.($customer->fee_mode === 'compound' ? 'مرکب' : 'ساده') : 'بدون کارمزد' }} @if($customer->months) · {{ Fmt::number($customer->months) }} ماه @endif</p>
                                </div>
                                @if($showCheques)
                                    <div class="cc-block">
                                        <h2 class="dc-pair"><span>چک‌های وصول‌نشده</span><strong>{{ $money($open) }}</strong></h2>
                                        <div class="dc-split"><span>نزد شرکت {{ $money($ch['in_hand']) }}</span><span>نزد بانک {{ $money($ch['deposited']) }}</span></div>
                                        @if($ch['overdue'])<div class="dc-pair dc-attention"><span>از این مبلغ، سررسید گذشته</span><strong>{{ $money($ch['overdue']) }}</strong></div>@endif
                                        @if($ch['bounced'])<div class="dc-pair dc-alert"><span>برگشتی</span><strong>{{ $money($ch['bounced']) }}</strong></div>@endif
                                        @if($ch['unknown'])<div class="dc-pair dc-attention"><span>وضعیت نامشخص</span><strong>{{ $money($ch['unknown']) }}</strong></div>@endif
                                        @if($ch['unknown'] || $ch['bounced'])<p class="cc-note">چک‌های نامشخص و برگشتی در جمع وصول‌نشده نیستند.</p>@endif
                                        @foreach($ch['items'] as $item)
                                            <div class="dc-cheque">
                                                <div>
                                                    <strong>{{ $stateLabels[$item['state']] }}</strong>
                                                    <span class="cc-caption">{{ $sources[$item['source']] }} @if($item['suffix'] !== '') · پایان {{ Fmt::fa($item['suffix']) }} @endif</span>
                                                </div>
                                                <div>
                                                    <strong>{{ $money($item['amount']) }}</strong>
                                                    <span class="cc-caption">{{ $item['due_on'] ? 'سررسید '.Fmt::date($item['due_on']) : 'بدون سررسید' }}</span>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </dialog>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($customers->hasPages())<div class="cc-block">{{ $customers->links() }}</div>@endif
        @endif
    </section>
</div>
