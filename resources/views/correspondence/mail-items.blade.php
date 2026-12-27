                @foreach($letters as $row)
                    @if($row instanceof \App\Models\PersonnelEntry)
                        @include('correspondence.payment-row', ['item'=>$row])
                        @continue
                    @endif
                    @php
                        $letter = $row;
                        $mail = $letter->mailboxes->first();
                        $myKind = $box === 'inbox' ? $letter->recipients->first()?->kind : null;
                        $isCopy = $myKind === 'cc';
                        $referral = in_array($box,['received','referred']) ? $letter->referrals->first(fn($r)=> (int) ($box==='received'?$r->to_user_id:$r->from_user_id)===(int)auth()->id()) : null;
                        $status = $letter->closed_at ? 'closed' : ($referral?->status ?? $mail?->status ?? 'sent');
                        $statusClass = !$letter->sent_at ? 'draft' : $status;
                        $unread = $unreadIds->has($letter->id);
                        $isReply = $letter->relation_type === 'reply' && $letter->related_letter_id;
                        $url = route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter);
                    @endphp
                    <li data-co-row-key="letter:{{ $letter->id }}" @class(['co-mail-item','ci-mobile-mail-card','co-unread'=>$unread,'ci-reply-item'=>$isReply,'ci-copy-item'=>$isCopy]) @if($myKind) data-ci-recipient-kind="{{ $myKind }}" @endif data-co-attention="{{ $unread ? '1' : '0' }}" @if($isReply) data-co-reply-id="{{ $letter->id }}" @endif>
                        <a class="co-mail-row" href="{{ $url }}">
                            <div class="co-mail-main">
                                <span class="co-mail-icon">@include('correspondence.icon',['icon'=>$isCopy?'copy':($isReply?'referred':($letter->sent_at?'mail':'drafts'))])</span>
                                <div class="co-mail-text">
                                    <strong class="co-letter-link">{{ $letter->subject ?: 'بدون موضوع' }}</strong>
                                    <span class="co-mail-sub">@if($isCopy)<span class="ci-copy-label">رونوشت</span>@endif@if($isReply)<span class="ci-reply-label">پاسخ نامه</span>@elseif($letter->relation_type==='correction')<span class="ci-reply-label">اصلاحیه</span>@endif<bdi>{{ $letter->number ?: 'پیش‌نویس' }}</bdi>@if($unread)<span class="co-unread-label"><span class="co-dot"></span>{{ $mail && !$mail->read_at ? 'خوانده‌نشده' : 'نیازمند مشاهده' }}</span>@elseif($letter->sent_at && $box !== 'sent')<span class="co-sr-only">خوانده شده</span>@endif</span>
                                    @if($box === 'sent' && $letter->relationLoaded('readReceipts'))
                                        @include('correspondence.read-receipts',['letter'=>$letter,'expanded'=>false])
                                    @endif
                                </div>
                            </div>
                            <div class="co-mail-sender"><span class="co-mobile-label">فرستنده</span>{{ $letter->sender->name }}</div>
                            <div class="co-mail-status"><span class="co-status co-status-{{ $statusClass }}">{{ !$letter->sent_at?'پیش‌نویس':$statuses[$status] }}</span><span class="co-pill co-{{ $letter->priority }}">{{ $priorities[$letter->priority] }}</span></div>
                            <div class="co-mail-date"><span class="co-mobile-label">تاریخ ارسال</span>{{ \App\Support\JalaliDate::dateTime($letter->sent_at) }}@if($referral?->due_at || $letter->due_at)<small>مهلت: {{ \App\Support\JalaliDate::dateTime($referral?->due_at ?? $letter->due_at) }}</small>@endif</div>
                            <span class="co-mail-open"><span class="co-sr-only">{{ $letter->sent_at?'مشاهده نامه':'ادامه ویرایش' }}</span>@include('correspondence.icon',['icon'=>'arrow'])</span>
                        </a>
                    </li>
                @endforeach
