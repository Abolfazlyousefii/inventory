<?php

namespace App\Http\Controllers;

use App\Models\Letter;
use App\Models\PersonnelEntry;
use App\Services\Correspondence\Access;
use App\Services\Correspondence\AttachmentStorage;
use App\Services\Correspondence\UnreadCorrespondence;
use App\Services\Correspondence\LetterService;
use App\Services\Correspondence\MailboxPayments;
use App\Services\Correspondence\RecipientPolicy;
use App\Services\Personnel\PersonnelAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class CorrespondenceController extends Controller
{
    public const BOXES = ['inbox'=>'صندوق ورودی','sent'=>'نامه‌های ارسالی','received'=>'ارجاع‌شده به من','referred'=>'ارجاع‌های من','drafts'=>'پیش‌نویس‌ها','archive'=>'بایگانی','search'=>'جست‌وجوی مکاتبات'];

    public function __construct(private LetterService $service, private RecipientPolicy $recipientPolicy) {}

    public function index(Request $request, MailboxPayments $paymentMailbox)
    {
        $actor = $request->user();
        Access::authorize($actor, 'viewAny');
        $filters = $request->validate([
            'box'=>['nullable', Rule::in(array_keys(self::BOXES))], 'number'=>'nullable|string|max:40', 'subject'=>'nullable|string|max:255', 'sender'=>'nullable|string|max:255',
            'priority'=>['nullable', Rule::in(array_keys(Letter::PRIORITIES))],
            'status'=>['nullable', Rule::in(array_keys(Letter::STATUSES + PersonnelEntry::STATUSES))],
            'recipient_kind'=>['nullable', Rule::in(['to','cc'])],
            'entry_kind'=>['nullable', Rule::in(['letter', ...array_keys(MailboxPayments::LABELS)])],
            'read'=>['nullable', Rule::in(['yes','no'])], 'from'=>'nullable|date_format:Y-m-d', 'until'=>'nullable|date_format:Y-m-d', 'near'=>'nullable|in:1', 'attention'=>'nullable|in:1',
        ]);
        $box = $filters['box'] ?? 'inbox';
        if ($box !== 'inbox') {
            unset($filters['recipient_kind']);
        }
        $hasTypeFilters = in_array($box, MailboxPayments::BOXES, true);
        if (!$hasTypeFilters || isset($filters['recipient_kind'])) {
            unset($filters['entry_kind']);
        }
        $recipientKind = $filters['recipient_kind'] ?? null;
        $entryKind = $filters['entry_kind'] ?? null;
        $showPaymentFilters = $hasTypeFilters && $paymentMailbox->canList($actor, 'archive');
        $payments = $paymentMailbox->canList($actor, $box) ? $paymentMailbox->query($actor, $box, $filters) : null;
        $base = Letter::visibleTo($actor);
        // whereHas passes a Builder; eager loading passes a Relation.
        $mail = fn (Builder|Relation $q) => $q->where('user_id', $actor->id);
        $active = fn (Builder $q) => $mail($q)->whereNull('archived_at');
        $incoming = fn (Builder $q) => $q->whereHas('recipients', fn ($r) => $r->where('user_id', $actor->id));
        $pending = fn (Builder $q) => $q->where('to_user_id', $actor->id)->whereIn('status', ['pending','reviewing']);
        $near = fn (Builder $q) => $q->whereBetween('due_at', [now(), now()->addDay()]);
        $nearLetters = fn (Builder $q) => $q->whereNull('closed_at')->where(fn ($d) => $d->where(fn ($l) => $near($l)->whereHas('mailboxes', fn ($m) => $active($m)->whereIn('status',['pending','reviewing'])))->orWhereHas('referrals', fn ($r) => $near($pending($r))));
        // Use the same attention projection as the sidebar and daily reminder.
        $unread = app(UnreadCorrespondence::class);
        $attention = $unread->letters($actor);
        $counts = [
            'payouts' => $paymentMailbox->canList($actor, 'inbox')
                ? $paymentMailbox->query($actor, 'inbox', ['status' => 'awaiting_payment'])->count() : 0,
            'unread'=>$unread->count($actor),
            'urgent'=>(clone $base)->whereNotNull('sent_at')->whereNull('closed_at')->where('priority','urgent')->whereHas('mailboxes',$active)->count(),
            'pending'=>(clone $base)->whereNull('closed_at')->whereHas('referrals',$pending)->count(),
            'near'=>$nearLetters(clone $base)->count(),
        ];
        $query = clone $base;
        if ($box === 'drafts') {
            $query->whereNull('sent_at')->where('sender_id',$actor->id);
        } elseif ($box !== 'search') {
            $query->whereNotNull('sent_at')->whereHas('mailboxes', $box === 'archive' ? fn ($q) => $mail($q)->whereNotNull('archived_at') : $active);
            match ($box) {
                'inbox'=>$incoming($query),
                'sent'=>$query->where('sender_id',$actor->id),
                'received'=>$query->whereHas('referrals',fn ($r)=>$r->where('to_user_id',$actor->id)),
                'referred'=>$query->whereHas('referrals',fn ($r)=>$r->where('from_user_id',$actor->id)),
                default=>null,
            };
        }
        foreach (['number','subject'] as $field) {
            if (!empty($filters[$field])) $query->where($field,'like','%'.$filters[$field].'%');
        }
        if (!empty($filters['sender'])) $query->whereHas('sender',fn ($q)=>$q->withoutArchived()->where('name','like','%'.$filters['sender'].'%'));
        if (!empty($filters['priority'])) $query->where('priority',$filters['priority']);
        if (!empty($filters['status'])) {
            $status=$filters['status'];
            if ($status==='closed') $query->whereNotNull('closed_at');
            else {
                $query->whereNull('closed_at');
                if (in_array($box,['received','referred'],true)) $query->whereHas('referrals',fn ($r)=>$r->where($box==='received'?'to_user_id':'from_user_id',$actor->id)->where('status',$status));
                else $query->whereHas('mailboxes',fn ($m)=>$mail($m)->where('status',$status));
            }
        }
        if (!empty($filters['read'])) $query->whereHas('mailboxes',fn ($m)=>$filters['read']==='yes'?$mail($m)->whereNotNull('read_at'):$mail($m)->whereNull('read_at'));
        if (!empty($filters['from'])) $query->whereDate('sent_at','>=',$filters['from']);
        if (!empty($filters['until'])) $query->whereDate('sent_at','<=',$filters['until']);
        if (!empty($filters['near'])) $nearLetters($query);
        if (!empty($filters['attention'])) $query->whereIn('letters.id', (clone $attention)->select('letters.id'));
        // Count each incoming kind using the same authorized and filtered query,
        // before selecting a kind or paginating. Only this actor's recipient row
        // is loaded for the label; other people's To/CC choices stay out of it.
        $inboxKindCounts = null;
        $paymentKindCounts = [];
        if ($box === 'inbox') {
            $byKind = fn (Builder $q, string $kind) => $q->whereHas('recipients',
                fn (Builder $r) => $r->where('user_id', $actor->id)->where('kind', $kind));

            if ($payments) {
                $paymentKindCounts = (clone $payments)->selectRaw('kind, count(*) as total')
                    ->groupBy('kind')->pluck('total', 'kind')->all() + array_fill_keys(array_keys(MailboxPayments::LABELS), 0);
            }
            $inboxKindCounts = [
                'all' => (clone $query)->count() + array_sum($paymentKindCounts),
                'to' => $byKind(clone $query, 'to')->count(),
                'cc' => $byKind(clone $query, 'cc')->count(),
            ];
            if ($recipientKind !== null) {
                $byKind($query, $recipientKind);
            }
            $query->with(['recipients' => fn ($r) => $r->where('user_id', $actor->id)
                ->select('id', 'letter_id', 'user_id', 'kind')]);
        }

        // Only the sent mailbox needs other users' receipt data. Eager load
        // once for the page without broadening the actor's mailbox relation.
        if ($box === 'sent') {
            $query->with('readReceipts');
        }
        $query->with(['sender:id,name','mailboxes'=>$mail,'referrals'=>fn ($r)=>$r->where(fn ($q)=>$q->where('to_user_id',$actor->id)->orWhere('from_user_id',$actor->id))->latest('id')]);
        if ($payments && $recipientKind === null && $entryKind !== 'letter') {
            $letters = $paymentMailbox->paginate($query, $payments, $entryKind);
        } else {
            if (isset(MailboxPayments::LABELS[$entryKind])) {
                $query->whereRaw('1 = 0');
            }
            $letters = $query->latest('updated_at')->latest('id')->paginate(20)->withQueryString();
        }
        // Opening the last unseen item on a page can remove that page from the results.
        if ($letters->currentPage() > $letters->lastPage() && (! empty($filters['attention']) || ($filters['read'] ?? null) === 'no')) {
            if ($request->expectsJson()) {
                return response()->json([
                    'html' => '',
                    'next_page_url' => null,
                    'has_more' => false,
                    'current_page' => $letters->currentPage(),
                    'per_page' => $letters->perPage(),
                ]);
            }

            return redirect()->route('correspondence.index', $filters + ['page' => $letters->lastPage()]);
        }
        $unreadIds = (clone $attention)->whereKey($letters->getCollection()->filter(fn ($row) => $row instanceof Letter)->pluck('id')->all())
            ->pluck('letters.id')->flip();
        $paymentIds = $letters->getCollection()->filter(fn ($row) => $row instanceof PersonnelEntry)->pluck('id');
        $unreadPaymentIds = $paymentIds->isEmpty() ? collect()
            : $unread->payments($actor)->whereKey($paymentIds->all())->pluck('id')->flip();

        $mailboxContext = array_filter($filters) + ['box' => $box];
        if ($letters->currentPage() > 1) {
            $mailboxContext['page'] = $letters->currentPage();
        }

        $viewData = compact(
            'letters', 'box', 'counts', 'filters', 'unreadIds', 'unreadPaymentIds',
            'recipientKind', 'inboxKindCounts', 'paymentKindCounts', 'entryKind', 'showPaymentFilters',
            'mailboxContext'
        ) + [
            'statuses' => Letter::STATUSES,
            'priorities' => Letter::PRIORITIES,
            'paymentLabels' => MailboxPayments::LABELS,
            'fa' => fn ($value) => strtr((string) $value, [
                '0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴',
                '5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',
            ]),
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'html' => view('correspondence.mail-items', $viewData)->render(),
                'next_page_url' => $letters->nextPageUrl(),
                'has_more' => $letters->hasMorePages(),
                'current_page' => $letters->currentPage(),
                'per_page' => $letters->perPage(),
            ]);
        }

        return view('correspondence.index', $viewData);
    }

    public function chooseType(Request $request, PersonnelAccess $personnelAccess)
    {
        Access::authorize($request->user(),'create');
        $canRequestPayment = $personnelAccess->canUse($request->user(), 'payment');

        return view('correspondence.choose-type', compact('canRequestPayment'));
    }

    public function create(Request $request)
    {
        Access::authorize($request->user(),'create');
        $related = null;
        if ($request->filled('related')) {
            $related = Letter::findOrFail($request->integer('related'));
            Access::authorize($request->user(),'view',$related);
            abort_unless($related->sent_at,403);
        }
        $relationType = $request->query('type','reply');
        abort_unless(in_array($relationType,['reply','correction'],true),422);
        return $this->form($request,new Letter(['priority'=>'normal']),$related,$relationType);
    }

    public function edit(Request $request, Letter $letter)
    {
        Access::authorize($request->user(),'update',$letter);
        return $this->form($request,$letter,$letter->related,$letter->relation_type);
    }

    private function form(Request $request, Letter $letter, ?Letter $related, ?string $relationType)
    {
        $letter->load(['recipients','attachments'=>fn ($q)=>$q->whereNull('removed_at')]);
        $people = $this->recipientPolicy->availableTo($request->user());
        $replyRecipient = $related && $relationType === 'reply' ? $related->sender : null;
        $relatedSenderCanReceiveReply = $related !== null && $people->contains('id', (int) $related->sender_id);
        $submissionKey=$letter->submission_key ?: (string) \Illuminate\Support\Str::uuid();
        $canIssueDirective = $this->recipientPolicy->canIssueDirective($request->user());
        $availablePriorities = Letter::PRIORITIES;
        if (! $canIssueDirective) {
            unset($availablePriorities[Letter::PRIORITY_DIRECTIVE]);
        }
        return view('correspondence.form',compact('letter','people','related','relationType','submissionKey','relatedSenderCanReceiveReply','replyRecipient','canIssueDirective','availablePriorities'));
    }

    public function store(Request $request)
    {
        Access::authorize($request->user(),'create');
        $letter=$this->service->save($request->user(),$this->validatedLetter($request,null));
        return $this->saved($letter);
    }

    public function update(Request $request, Letter $letter)
    {
        Access::authorize($request->user(),'update',$letter);
        $letter=$this->service->save($request->user(),$this->validatedLetter($request,$letter),$letter);
        return $this->saved($letter);
    }

    public function updateRecipients(Request $request, Letter $letter)
    {
        $actor = $request->user();
        Access::authorize($actor, 'updateRecipients', $letter);
        $data = $request->validate([
            'recipient_version' => 'required|string|size:64',
            'to' => 'required|array|min:1|max:500', 'to.*' => 'required|integer|distinct|min:1',
            'cc' => 'sometimes|array|max:500', 'cc.*' => 'required|integer|distinct|min:1',
            'subject' => 'prohibited', 'body' => 'prohibited', 'attachments' => 'prohibited',
        ], ['to.required' => 'حداقل یک گیرنده اصلی انتخاب کنید.']);
        $this->service->updateRecipients($actor, $letter, $data['to'], $data['cc'] ?? [], $data['recipient_version']);

        return redirect()->route('correspondence.show', $letter)->with('success', 'گیرندگان نامه به‌روزرسانی شدند.');
    }

    private function validatedLetter(Request $request, ?Letter $letter): array
    {
        return $request->validate([
            'submission_key'=>$letter?'nullable|uuid':'required|uuid',
            'intent'=>['required',Rule::in($letter?->sent_at?['update']:['draft','send'])],
            'subject'=>'nullable|string|max:255','body'=>'nullable|string|max:50000','priority'=>['required',Rule::in(array_keys(Letter::PRIORITIES))],
            'due_at'=>'nullable|date','to'=>'sometimes|array|max:500','to.*'=>'required|integer|distinct|min:1','cc'=>'sometimes|array|max:500','cc.*'=>'required|integer|distinct|min:1',
            'related_letter_id'=>'nullable|required_with:relation_type|integer|min:1','relation_type'=>'nullable|required_with:related_letter_id|in:reply,correction',
            'attachments'=>'nullable|array|max:10','attachments.*'=>'required|file|max:20480|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,jpg,jpeg,png,webp,zip',
            'remove_attachments'=>'nullable|array|max:100','remove_attachments.*'=>'required|integer|distinct|min:1',
        ]);
    }

    private function saved(Letter $letter)
    {
        return redirect()->route($letter->sent_at?'correspondence.show':'correspondence.edit',$letter)->with('success',$letter->sent_at?'نامه با موفقیت ثبت شد.':'پیش‌نویس ذخیره شد.');
    }

    public function show(Request $request, Letter $letter)
    {
        $actor=$request->user();
        Access::authorize($actor,'view',$letter);
        if (!$letter->sent_at) return redirect()->route('correspondence.edit',$letter);
        $this->service->read($actor,$letter);
        $letter->refresh()->load(['sender:id,name','recipients.user:id,name','mailboxes.user:id,name','referrals.fromUser:id,name','referrals.toUser:id,name','attachments','versions.user:id,name','events.user:id,name']);
        if ((int) $letter->sender_id === (int) $actor->id) {
            $letter->load('readReceipts.user:id,name');
        }
        $mailbox=$letter->mailboxes->firstWhere('user_id',$actor->id);
        $people = $this->recipientPolicy->availableTo($actor);
        $canEditRecipients = app(\App\Policies\LetterPolicy::class)->updateRecipients($actor, $letter);
        $recipientChoices = $canEditRecipients
            ? $people->merge($letter->recipients->pluck('user')->filter())->unique('id')->sortBy('name')->values()
            : collect();
        $relatedLetters=Letter::visibleTo($actor)->whereNotNull('sent_at')
            ->where(fn ($q)=>$q->where('related_letter_id',$letter->id)->orWhere('id',$letter->related_letter_id))
            ->with(['sender:id,name','recipients.user:id,name'])
            ->latest('sent_at')->latest('id')->get(['id','number','subject','relation_type','related_letter_id','sender_id','sent_at']);
        $relatedUnreadIds = app(UnreadCorrespondence::class)->letters($actor)
            ->whereKey($relatedLetters->modelKeys())->pluck('letters.id')->flip();
        return view('correspondence.show',compact('letter','mailbox','people','relatedLetters','relatedUnreadIds','actor','canEditRecipients','recipientChoices'));
    }

    public function destroy(Request $request, Letter $letter)
    {
        $this->service->deleteDraft($request->user(),$letter);
        return redirect()->route('correspondence.index',['box'=>'drafts'])->with('success','پیش‌نویس حذف شد.');
    }

    public function archive(Request $request, Letter $letter)
    {
        $this->service->archive($request->user(),$letter,true);
        return back()->with('success','نامه به بایگانی شخصی منتقل شد.');
    }

    public function restore(Request $request, Letter $letter)
    {
        $this->service->archive($request->user(),$letter,false);
        return back()->with('success','نامه از بایگانی خارج شد.');
    }

    public function refer(Request $request, Letter $letter)
    {
        Access::authorize($request->user(),'participate',$letter);
        $data=$request->validate(['targets'=>'required|array|min:1|max:500','targets.*'=>'required|integer|distinct|min:1','note'=>'required|string|max:10000','due_at'=>'nullable|date','parent_referral_id'=>'nullable|integer|min:1']);
        $this->service->refer($request->user(),$letter,$data);
        return back()->with('success','ارجاع ثبت شد.');
    }

    public function referralStatus(Request $request, Letter $letter, int $referral)
    {
        Access::authorize($request->user(),'participate',$letter);
        $data=$request->validate(['status'=>'required|in:reviewing,answered,completed','result'=>'nullable|required_if:status,answered|string|max:10000']);
        $this->service->referralStatus($request->user(),$letter,$referral,$data);
        return back()->with('success','وضعیت ارجاع ثبت شد.');
    }

    public function reply(Request $request, Letter $letter)
    {
        Access::authorize($request->user(),'participate',$letter);
        $data=$request->validate(['body'=>'required|string|max:50000']);
        $this->service->reply($request->user(),$letter,$data['body']);
        return back()->with('success','پاسخ ثبت شد.');
    }

    public function discuss(Request $request, Letter $letter)
    {
        Access::authorize($request->user(), 'participate', $letter);
        $data = $request->validate(['discussion_body' => 'required|string|max:50000']);
        $this->service->reply($request->user(), $letter, $data['discussion_body'], shared: true);

        return redirect()->to(route('correspondence.show', $letter).'#co-replies')->with('success', 'پاسخ مشترک ثبت شد.');
    }

    public function status(Request $request, Letter $letter)
    {
        Access::authorize($request->user(),'participate',$letter);
        $data=$request->validate(['status'=>'required|in:pending,reviewing,answered,completed']);
        $this->service->status($request->user(),$letter,$data['status']);
        return back()->with('success','وضعیت اقدام ثبت شد.');
    }

    public function close(Request $request, Letter $letter)
    {
        $this->service->close($request->user(),$letter);
        return back()->with('success','نامه مختومه شد.');
    }

    public function download(Request $request, Letter $letter, int $attachment)
    {
        Access::authorize($request->user(),'view',$letter);
        $file=$letter->attachments()->whereKey($attachment)->firstOrFail();
        $headers = ['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];
        try {
            $disk = AttachmentStorage::diskFor($file->path);
            // Open the stream before sending a 200 response, so an outage cannot produce an empty download.
            $exists = $disk->exists($file->path);
            $stream = $exists ? $disk->readStream($file->path) : null;
            if ($exists && !is_resource($stream)) {
                throw new \RuntimeException('Attachment stream unavailable.');
            }
        } catch (\Throwable $error) {
            Log::warning('Correspondence attachment read failed.', ['exception' => $error::class]);
            return response('دریافت پیوست فعلاً امکان‌پذیر نیست. لطفاً کمی بعد دوباره تلاش کنید.', 503,
                $headers + ['Retry-After' => '60', 'Content-Type' => 'text/plain; charset=UTF-8']);
        }
        abort_unless($exists, 404);

        return response()->streamDownload(static function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $file->name, $headers + ['Content-Type'=>'application/octet-stream']);
    }
}
