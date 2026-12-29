<?php

namespace App\Http\Controllers;

use App\Models\PersonnelAccountLink;
use App\Models\PersonnelAttachment;
use App\Models\PersonnelEntry;
use App\Models\User;
use App\Services\Correspondence\MailboxPayments;
use App\Services\Personnel\LeaveDecisionActions;
use App\Services\Personnel\PersonnelAccess;
use App\Services\Personnel\PersonnelDates;
use App\Services\Personnel\PersonnelWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PersonnelWorkflowController extends Controller
{
    public function __construct(private PersonnelAccess $access, private PersonnelWorkflow $workflow) {}

    private function kind(Request $request): string
    {
        return $request->route('kind');
    }

    private function correspondencePrefix(Request $request): ?string
    {
        return match (true) {
            $request->routeIs('correspondence.advances.*') => 'correspondence.advances',
            $request->routeIs('correspondence.expenses.*') => 'correspondence.expenses',
            default => null,
        };
    }

    private function authorizeUse(Request $request): void
    {
        abort_unless($this->access->canUse($request->user(), $this->kind($request)), 403);
    }

    private function authorizeView(Request $request, PersonnelEntry $entry): void
    {
        abort_unless($entry->kind === $this->kind($request), 404);
        abort_unless($this->access->view($request->user(), $entry), 403);
    }

    public function index(Request $request)
    {
        $kind = $this->kind($request);
        $user = $request->user();
        $canUse = $this->access->canUse($user, $kind);
        $canReview = $this->access->canReview($user, $kind);
        if ($this->correspondencePrefix($request) !== null) {
            abort_unless($canUse || $canReview, 403);
            $filters = $request->validate([
                'tab' => ['nullable', Rule::in(['mine', 'team'])],
                'status' => ['nullable', Rule::in(array_keys(PersonnelEntry::STATUSES))],
                'q' => 'nullable|string|max:100',
            ]);
            $box = match (true) {
                in_array($filters['status'] ?? null, PersonnelEntry::PAYMENT_ARCHIVE, true) => 'archive',
                ($filters['tab'] ?? 'mine') === 'mine' && $canUse => 'sent',
                default => 'inbox',
            };

            return redirect()->route('correspondence.index', [
                'box' => $box, 'entry_kind' => $kind, 'status' => $filters['status'] ?? null, 'subject' => $filters['q'] ?? null,
            ]);
        }
        [$query,$team] = $this->filteredEntries($request);

        if ($kind === 'leave' && ($canUse || $canReview)) {
            app(LeaveDecisionActions::class)->markPendingAsViewed($user);
        }

        $entries = $query->latest('id')->paginate(15)->appends(
            $kind === 'report' ? array_diff_key($request->query(), ['report_day' => true]) : $request->query()
        );
        $reportMissing = null;
        if ($kind === 'report' && $canReview) {
            // This summary always covers the previous calendar day, regardless of old date links.
            $reportMissing = app(\App\Services\Personnel\MissingWorkReports::class)->forManager($user, today()->subDay());
        }

        return view($request->ajax() ? 'personnel.workflows.results' : 'personnel.workflows.index', compact('kind', 'entries', 'team', 'canUse', 'canReview', 'reportMissing'));
    }

    private function filteredEntries(Request $request): array
    {
        $kind = $this->kind($request);
        $user = $request->user();
        abort_unless($this->access->canUse($user, $kind) || $this->access->canReview($user, $kind), 403);
        $filters = $request->validate(['tab' => ['nullable', Rule::in(['mine', 'team'])], 'status' => ['nullable', Rule::in(array_keys(PersonnelEntry::STATUSES))], 'q' => 'nullable|string|max:100', 'from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10']);
        $team = ($filters['tab'] ?? 'mine') === 'team';
        if (! $team && ! $this->access->canUse($user, $kind)) {
            $team = true;
        }
        $query = $this->access->visible(PersonnelEntry::query(), $user, $kind, $team)->with(['user:id,name,personnel_code', 'steps', 'events' => fn ($q) => $q->where('action', 'reject')->orderByDesc('id')]);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (filled($filters['q'] ?? null)) {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($query) use ($kind, $term) {
                $query->where('title', 'like', $term)->orWhereHas('user', fn ($user) => $user->withoutArchived()->where('name', 'like', $term));
                if ($kind === 'payment' || isset(PersonnelEntry::PAYMENT_REQUESTS[$kind])) {
                    $query->orWhere('description', 'like', $term)->orWhere(fn ($entry) => $entry->whereBeneficiaryLike($term));
                }
            });
        }
        if ($kind === 'leave') {
            $from = filled($filters['from'] ?? null) ? PersonnelDates::parse($filters['from'], 'from') : null;
            $to = filled($filters['to'] ?? null) ? PersonnelDates::parse($filters['to'], 'to') : null;
            if ($from && $to && $from->gt($to)) {
                throw ValidationException::withMessages(['to' => 'تاریخ پایان بازه نباید قبل از شروع آن باشد.']);
            }
            // Include requests intersecting the selected range, including multi-day leave.
            if ($from) {
                $query->whereDate('end_date', '>=', $from);
            }
            if ($to) {
                $query->whereDate('start_date', '<=', $to);
            }
        }

        return [$query, $team];
    }

    public function export(Request $request)
    {
        [$query] = $this->filteredEntries($request);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['شماره', 'پرسنل', 'کد پرسنلی', 'نوع مرخصی', 'نحوه ثبت', 'از تاریخ شمسی', 'تا تاریخ شمسی', 'از ساعت', 'تا ساعت', 'وضعیت', 'مسئول فعلی', 'علت']);
            foreach ($query->orderBy('id')->lazy(300) as $entry) {
                $cells = [$entry->id, $entry->user?->name, $entry->user?->personnel_code, $entry->payload['leave_type'] ?? '', $entry->payload['leave_unit'] ?? '', PersonnelDates::display($entry->start_date), PersonnelDates::display($entry->end_date), ($entry->payload['leave_unit'] ?? '') === 'ساعتی' ? ($entry->payload['start_time'] ?? '') : '', ($entry->payload['leave_unit'] ?? '') === 'ساعتی' ? ($entry->payload['end_time'] ?? '') : '', $entry->label(), $entry->steps->firstWhere('status', 'pending')?->approver_name, $entry->description];
                fputcsv($out, array_map(static function ($value) {
                    $value = (string) ($value ?? '');

                    return preg_match('/^[\s\x{FEFF}]*[=+@-]/u', $value) ? "'".$value : $value;
                }, $cells));
            }
            fclose($out);
        }, 'leaves-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function printLeaves(Request $request)
    {
        [$query,$team] = $this->filteredEntries($request);
        if ((clone $query)->count() > 1000) {
            throw ValidationException::withMessages(['from' => 'برای چاپ بیش از هزار مورد، بازه تاریخ را محدود کنید یا فایل خروجی بگیرید.']);
        }
        $entries = $query->orderBy('start_date')->orderBy('id')->get();

        return response()->view('personnel.workflows.leave-print', compact('entries', 'team'))->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request)
    {
        $this->authorizeUse($request);
        $kind = $this->kind($request);
        $entry = null;
        $workflowPrefix = $this->correspondencePrefix($request);
        $substitutes = $kind === 'leave'
            ? User::activeErpUsers()->where('id', '!=', $request->user()->id)->where('department', $request->user()->department)->where('show_in_organization_chart', true)->orderBy('name')->get()->filter(fn (User $user) => $this->access->canUse($user, 'leave'))->values()
            : collect();

        return view($request->ajax() ? 'personnel.workflows.entry-form' : 'personnel.workflows.form', compact('kind', 'entry', 'substitutes', 'workflowPrefix'));
    }

    private function validated(Request $request, bool $create, ?string $kind = null): array
    {
        $kind ??= $this->kind($request);
        $common = ['submission_key' => $create ? 'required|uuid' : 'nullable|uuid', 'version' => $create ? 'nullable' : 'required|integer|min:1'];
        if ($kind === 'leave') {
            return $request->validate($common + [
                'leave_type' => ['required', Rule::in($request->input('leave_unit') === 'ساعتی' ? ['اضطراری', 'ماموریت'] : ['اضطراری', 'استعلاجی', 'استحقاقی', 'ماموریت'])],
                'leave_unit' => ['required', Rule::in(['روزانه', 'ساعتی'])],
                'mission_destination' => [Rule::requiredIf($request->input('leave_type') === 'ماموریت'), 'nullable', 'string', 'max:255'],
                'mission_subject' => [Rule::requiredIf($request->input('leave_type') === 'ماموریت'), 'nullable', 'string', 'max:1000'],
                'attachments' => [Rule::requiredIf($request->input('leave_type') === 'استعلاجی' && $request->input('leave_unit') === 'روزانه'), 'nullable', 'array', 'max:3'],
                'attachments.*' => 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp|extensions:pdf,jpg,jpeg,png,webp',
                'start_date' => 'required|string|max:10', 'end_date' => 'required|string|max:10',
                'start_time' => 'nullable|string|max:5', 'end_time' => 'nullable|string|max:5',
                'substitute_user_id' => 'nullable|integer|exists:users,id', 'reason' => 'nullable|string|max:4000',
            ]);
        }

        if (isset(PersonnelEntry::PAYMENT_REQUESTS[$kind])) {
            if ($request->has('amount_toman')) {
                throw ValidationException::withMessages([
                    'amount_rial' => 'واحد مبلغ به ریال تغییر کرده است. صفحه را تازه کنید و مبلغ را به ریال وارد کنید.',
                ]);
            }
            $amount = $request->input('amount_rial');
            if (is_string($amount) || is_int($amount)) {
                $amount = PersonnelDates::digits((string) $amount);
                if (preg_match('/\A[0-9]{1,3}(?:[ ,٬،\x{00A0}\x{202F}][0-9]{3})+\z/u', $amount)) {
                    $amount = preg_replace('/[^0-9]/', '', $amount);
                }
                $request->merge(['amount_rial' => $amount]);
            }

            return $request->validate($common + [
                'amount_rial' => ['bail', 'required', 'regex:/^[0-9]{1,15}$/', 'integer', 'min:1'],
                'payment_date' => 'required|string|max:10',
                'description' => 'required|string|max:1000',
                'beneficiary' => $kind === 'expense' ? 'required|string|max:255' : 'exclude',
                'attachments' => 'nullable|array|max:3',
                'attachments.*' => 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp|extensions:pdf,jpg,jpeg,png,webp',
            ], [
                'amount_rial.regex' => 'مبلغ را به ریال و به‌صورت عدد صحیح تا ۱۵ رقم وارد کنید.',
                'amount_rial.min' => 'مبلغ باید حداقل یک ریال باشد.',
            ], [
                'amount_rial' => 'مبلغ به ریال',
                'payment_date' => 'تاریخ پیشنهادی پرداخت',
                'description' => 'بابت پرداخت',
                'beneficiary' => 'نام دریافت‌کننده وجه',
            ]);
        }

        return $request->validate($common + [
            'title' => 'nullable|string|max:255', 'description' => 'required|string|max:30000',
            'successful_calls' => 'nullable|integer|min:0|max:100000', 'unsuccessful_calls' => 'nullable|integer|min:0|max:100000',
            'action' => ['required', Rule::in(['draft', 'submit'])],
            'attachments' => 'nullable|array|max:5', 'attachments.*' => 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp,txt,doc,docx,xls,xlsx,mp3,wav,ogg,webm,m4a,mp4|extensions:pdf,jpg,jpeg,png,webp,txt,doc,docx,xls,xlsx,mp3,wav,ogg,webm,m4a,mp4',
        ]);
    }

    public function store(Request $request)
    {
        $kind = $this->kind($request);
        abort_unless($this->access->canUse($request->user(), $kind), 403);

        return $this->storeEntry($request, $kind);
    }

    public function storePayment(Request $request)
    {
        abort_unless($this->access->canUse($request->user(), 'payment'), 403);
        $data = $request->validate(['request_kind' => ['required', Rule::in(array_keys(PersonnelEntry::PAYMENT_REQUESTS))]], [], ['request_kind' => 'نوع درخواست']);

        return $this->storeEntry($request, $data['request_kind']);
    }

    private function storeEntry(Request $request, string $kind)
    {
        $data = $this->validated($request, true, $kind);
        $paths = [];
        $created = false;
        try {
            $entry = DB::transaction(function () use ($request, $data, $kind, &$paths, &$created) {
                $author = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $existing = PersonnelEntry::where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    abort_unless($existing->user_id === $author->id && $existing->kind === $kind, 409);

                    return $existing;
                }
                $paymentRequest = isset(PersonnelEntry::PAYMENT_REQUESTS[$kind]);
                $fields = match (true) {
                    $kind === 'leave' => $this->workflow->leaveData($author, $data),
                    $paymentRequest => $this->paymentFields($kind, $author, $data),
                    default => $this->reportFields($data),
                };
                $entry = PersonnelEntry::create($fields + ['kind' => $kind, 'user_id' => $author->id, 'submission_key' => $data['submission_key'], 'status' => 'draft']);
                if ($kind === 'leave' || $paymentRequest) {
                    $this->workflow->snapshot($entry, $author);
                    $entry->status = 'pending';
                    $entry->submitted_at = now();
                } elseif ($data['action'] === 'submit') {
                    $this->workflow->reportSubmit($entry, $author);
                }
                $entry->save();
                $this->attachments($request, $entry, $paths);
                $this->workflow->event($entry, $author, $entry->status === 'draft' ? 'draft' : 'submitted');
                if ($entry->status !== 'draft') {
                    $this->workflow->notify($entry, $entry->steps()->whereIn('status', ['pending', 'watching'])->pluck('approver_id')->all());
                }
                $created = true;

                return $entry;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths);
            throw $e;
        }

        return $this->saved($request, $entry, $created ? 201 : 200);
    }

    private function reportFields(array $data): array
    {
        if (! filled(trim($data['description'] ?? ''))) {
            throw ValidationException::withMessages(['description' => 'متن گزارش را وارد کنید.']);
        }

        return ['title' => $data['title'] ?? null, 'description' => $data['description'], 'payload' => ['successful_calls' => (int) ($data['successful_calls'] ?? 0), 'unsuccessful_calls' => (int) ($data['unsuccessful_calls'] ?? 0)]];
    }

    private function paymentFields(string $kind, User $author, array $data): array
    {
        return [
            'title' => PersonnelEntry::PAYMENT_REQUESTS[$kind],
            'description' => $data['description'],
            'start_date' => PersonnelDates::parse($data['payment_date'], 'payment_date')->toDateString(),
            'payload' => [
                'amount_rial' => (int) $data['amount_rial'],
                'beneficiary' => $kind === 'advance' ? $author->name : $data['beneficiary'],
            ],
        ];
    }

    private function attachments(Request $request, PersonnelEntry $entry, array &$paths): void
    {
        if ($entry->attachments()->count() + count($request->file('attachments', [])) > 5) {
            throw ValidationException::withMessages(['attachments' => 'هر درخواست حداکثر پنج فایل پیوست دارد.']);
        }
        foreach ($request->file('attachments', []) as $file) {
            $path = $file->store('personnel/'.$entry->id, 'local');
            if (! is_string($path) || ! Storage::disk('local')->exists($path)) {
                throw ValidationException::withMessages(['attachments' => 'ذخیره فایل انجام نشد؛ دوباره تلاش کنید.']);
            }
            $paths[] = $path;
            $entry->attachments()->create(['path' => $path, 'name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 200), 'mime' => $file->getMimeType(), 'size' => $file->getSize()]);
        }
    }

    private function mailboxContext(Request $request): array
    {
        $context = $request->query('mailbox', []);
        if (! $this->correspondencePrefix($request) || ! is_array($context)
            || ! in_array($context['box'] ?? null, MailboxPayments::BOXES, true)) {
            return [];
        }

        return array_filter(\Illuminate\Support\Arr::only($context, [
            'box','attention','entry_kind','read','status','page','number','sender','subject','from','until',
        ]), 'is_scalar');
    }

    private function saved(Request $request, PersonnelEntry $entry, int $status = 200)
    {
        $context = $this->mailboxContext($request);
        $params = $context ? ['entry'=>$entry->id,'mailbox'=>$context] : $entry->id;
        $url = route(($this->correspondencePrefix($request) ?? PersonnelEntry::routePrefix($entry->kind)).'.show', $params);
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'id' => $entry->id, 'version' => $entry->version, 'url' => $url, 'message' => 'اطلاعات با موفقیت ثبت شد.'], $status);
        }

        return redirect($url)->with('success', 'اطلاعات با موفقیت ثبت شد.');
    }

    public function show(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        if (isset(MailboxPayments::LABELS[$entry->kind])) {
            app(MailboxPayments::class)->markViewed($request->user(), $entry);
        }
        $kind = $entry->kind;
        $entry->load(['user', 'steps', 'events.actor:id,name', 'attachments']);
        $canDecide = $kind !== 'report' && $entry->status === 'pending' && $this->access->decide($request->user(), $entry);
        $canRecordPayment = $this->access->canRecordPayment($request->user(), $entry);
        $advanceAccount = null;
        if ($kind === 'advance' && $canRecordPayment) {
            $advanceAccount = PersonnelAccountLink::where('user_id', $entry->user_id)
                ->whereHas('customer', fn ($query) => $query->active())
                ->with('customer:id,name,first_name,last_name')->first();
        }
        if ($kind === 'advance' && $entry->status === 'paid') {
            $entry->load('advanceDocument:id,personnel_entry_id,document_date');
        }
        $owner = $entry->user_id === $request->user()->id;
        $canFeedback = $kind === 'report' && ! $owner && $this->access->canReview($request->user(), 'report') && in_array($entry->status, ['submitted', 'read']);
        $workflowPrefix = $this->correspondencePrefix($request);

        $mailboxContext = $this->mailboxContext($request);
        return view($request->ajax() ? 'personnel.workflows.detail' : 'personnel.workflows.show', compact('entry', 'kind', 'owner', 'canDecide', 'canRecordPayment', 'advanceAccount', 'canFeedback', 'workflowPrefix', 'mailboxContext'));
    }

    public function edit(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        abort_unless($entry->kind === 'report' && $entry->user_id === $request->user()->id && in_array($entry->status, ['draft', 'needs_revision']), 403);
        $entry->load('attachments');
        $kind = 'report';
        $substitutes = collect();

        return view($request->ajax() ? 'personnel.workflows.entry-form' : 'personnel.workflows.form', compact('kind', 'entry', 'substitutes'));
    }

    public function update(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        $this->authorizeUse($request);
        abort_unless($entry->kind === 'report', 404);
        $data = $this->validated($request, false);
        $paths = [];
        try {
            $entry = DB::transaction(function () use ($request, $entry, $data, &$paths) {
                $author = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $entry = PersonnelEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
                abort_unless($entry->user_id === $author->id && in_array($entry->status, ['draft', 'needs_revision']), 403);
                abort_if($entry->version !== (int) $data['version'], 409, 'گزارش تغییر کرده است؛ دوباره باز کنید.');
                $fields = $this->reportFields($data);
                $fields['payload'] = array_merge($entry->payload ?? [], $fields['payload']);
                $entry->fill($fields);
                $this->attachments($request, $entry, $paths);
                if ($data['action'] === 'submit') {
                    if ($entry->status === 'needs_revision' && hash('sha256', $entry->description) === ($entry->payload['revision_hash'] ?? '')) {
                        throw ValidationException::withMessages(['description' => 'برای ارسال مجدد، متن گزارش را اصلاح کنید.']);
                    }
                    $this->workflow->reportSubmit($entry, $author);
                }
                $entry->version++;
                $entry->save();
                $this->workflow->event($entry, $author, $data['action'] === 'submit' ? 'submitted' : 'draft');
                if ($data['action'] === 'submit') {
                    $this->workflow->notify($entry, $entry->steps()->pluck('approver_id')->all());
                }

                return $entry;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths);
            throw $e;
        }

        return $this->saved($request, $entry);
    }

    public function decision(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        abort_unless($entry->kind === 'leave' || isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind]), 404);
        $actions = ['approve', 'reject', 'cancel'];
        if (isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind])) {
            $actions[] = 'paid';
        }
        $data = $request->validate([
            'action' => ['required', Rule::in($actions)],
            'payment_confirmed' => 'exclude_unless:action,paid|required|accepted',
            'advance_account_link_id' => 'exclude_unless:action,paid|nullable|integer|min:1',
            'advance_payout_period' => 'exclude_unless:action,paid|nullable|in:new,previous',
            'version' => 'required|integer|min:1', 'body' => 'nullable|string|max:4000',
        ], [
            'payment_confirmed.required' => 'انجام واریز را تأیید کنید.',
            'payment_confirmed.accepted' => 'انجام واریز را تأیید کنید.',
        ]);
        $entry = $this->workflow->decide(
            $entry, $request->user(), $data['action'], (int) $data['version'], $data['body'] ?? null,
            isset($data['advance_account_link_id']) ? (int) $data['advance_account_link_id'] : null,
            $data['advance_payout_period'] ?? null,
        );

        return $this->saved($request, $entry);
    }

    public function printPaymentRequest(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        abort_unless(isset(PersonnelEntry::PAYMENT_REQUESTS[$entry->kind]), 404);
        $entry->load(['user:id,name', 'steps']);

        return response()->view('personnel.workflows.payment-print', compact('entry'))->header('Cache-Control', 'private, no-store');
    }

    public function feedback(Request $request, PersonnelEntry $entry)
    {
        $this->authorizeView($request, $entry);
        abort_unless($entry->kind === 'report' && $entry->user_id !== $request->user()->id && $this->access->canReview($request->user(), 'report'), 403);
        $data = $request->validate(['version' => 'required|integer|min:1', 'action' => ['required', Rule::in(['comment', 'read', 'revision'])], 'body' => 'nullable|string|max:4000', 'rating' => 'nullable|integer|min:1|max:5']);
        $entry = DB::transaction(function () use ($request, $entry, $data) {
            $entry = PersonnelEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $this->authorizeView($request, $entry);
            abort_if($entry->version !== (int) $data['version'], 409, 'اطلاعات جدیدتری ثبت شده؛ جزئیات را دوباره باز کنید.');
            abort_unless(in_array($entry->status, ['submitted', 'read']), 409);
            if ($data['action'] !== 'read' && ! filled(trim($data['body'] ?? ''))) {
                throw ValidationException::withMessages(['body' => 'متن بازخورد را بنویسید.']);
            }
            if ($data['action'] === 'read') {
                $entry->status = 'read';
            }
            if ($data['action'] === 'revision') {
                $entry->status = 'needs_revision';
                $entry->payload = array_merge($entry->payload ?? [], ['revision_hash' => hash('sha256', $entry->description)]);
            }
            $entry->version++;
            $entry->save();
            $this->workflow->event($entry, $request->user(), $data['action'], $data['body'] ?? null, ['rating' => $data['rating'] ?? null]);
            $this->workflow->notify($entry, [$entry->user_id]);

            return $entry;
        });

        return $this->saved($request, $entry);
    }

    public function download(Request $request, PersonnelAttachment $attachment)
    {
        abort_unless($this->access->view($request->user(), $attachment->entry), 403);
        abort_unless(Storage::disk('local')->exists($attachment->path), 404);

        return Storage::disk('local')->download($attachment->path, $attachment->name, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
