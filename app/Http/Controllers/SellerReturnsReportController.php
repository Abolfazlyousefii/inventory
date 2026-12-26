<?php

namespace App\Http\Controllers;

use App\Exports\SellerReturnsExport;
use App\Models\Invoice;
use App\Services\SalesDocumentAccessService;
use App\Services\SellerReturnsReportService;
use App\Support\JalaliDate;
use App\Support\PageAccessCatalog;
use App\Support\SellerReturnsAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Morilog\Jalali\Jalalian;

final class SellerReturnsReportController extends Controller
{
    private const CONDITIONS = ['all' => 'همهٔ برگشت‌ها', 'healthy' => 'سالم', 'damaged' => 'معیوب', 'unknown' => 'نامشخص'];

    private const STATUS = ['all' => 'همهٔ فاکتورهای لغونشده', 'shipped' => 'فقط ارسال‌شده'];

    private const INVOICES = ['all' => 'همهٔ فاکتورها', 'returned' => 'دارای برگشت انتخابی', 'without' => 'بدون برگشت انتخابی'];

    private const SORT = ['return_amount' => 'بیشترین مبلغ برگشت', 'return_quantity' => 'بیشترین تعداد برگشت', 'sales' => 'بیشترین فروش', 'date' => 'جدیدترین فاکتور'];

    public function index(Request $request, SellerReturnsReportService $service)
    {
        $user = $request->user();
        abort_unless($user && PageAccessCatalog::userCanRoute($user, SellerReturnsAccess::REPORT), 403);
        $sellers = $service->sellers();
        $filters = $this->filters($request, $sellers);
        $report = $service->report($filters);
        $canOpen = static fn ($route) => PageAccessCatalog::userCanRoute($user, $route);
        $query = array_intersect_key($filters, array_flip(['date_from', 'date_to', 'condition', 'status', 'invoice_filter', 'seller_ids', 'q', 'sort']));
        $size = 30;
        $pages = max(1, (int) ceil(count($report['invoices']) / $size));
        $page = min($pages, max(1, $request->integer('page', 1)));
        $rows = array_slice($report['invoices'], ($page - 1) * $size, $size);
        $documents = $canOpen('invoices.show') ? Invoice::query()
            ->with('preinvoiceOrder:id,created_by,seller_id')
            ->whereIn('id', array_column($rows, 'id'))->get()->keyBy('id') : collect();
        $access = app(SalesDocumentAccessService::class);
        $ledgerAllowed = $canOpen('account-statements.documents.invoices.show');
        foreach ($rows as &$row) {
            $document = $documents->get($row['id']);
            $row['url'] = $document && $access->canViewInvoiceReadonly($document, $user)
                ? route('invoices.show', $row['number'])
                : ($ledgerAllowed ? route('account-statements.documents.invoices.show', $row['number']) : null);
        }
        unset($row);

        return response()->view('finance.seller-returns.index', compact('filters', 'report', 'sellers', 'query', 'page', 'pages', 'rows', 'size') + [
            'presets' => $this->periods(), 'conditions' => self::CONDITIONS, 'statuses' => self::STATUS,
            'invoiceFilters' => self::INVOICES, 'sortOptions' => self::SORT,
            'openReturn' => ['document' => $canOpen('vouchers.return-from-sale.show'), 'legacy' => $canOpen('account-statements.documents.returns.show')],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, SellerReturnsReportService $service)
    {
        $user = $request->user();
        abort_unless($user && PageAccessCatalog::userCanRoute($user, SellerReturnsAccess::EXPORT), 403);
        $request->validate(['format' => ['required', Rule::in(['print', 'xlsx'])]]);
        $filters = $this->filters($request, $service->sellers());
        $report = $service->report($filters);
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($request->input('format') === 'print') {
            return response()->view('finance.seller-returns.print', compact('filters', 'report'), 200, $headers);
        }

        return Excel::download(new SellerReturnsExport($report, $filters),
            'seller-returns-'.$filters['from'].'-'.$filters['to'].'.xlsx', null, $headers);
    }

    private function periods(): array
    {
        $today = Jalalian::fromDateTime(now());
        $first = Jalalian::fromFormat('Y/m/d', $today->format('Y/m').'/01');
        $last = $first->subDays(1);
        $current = $today->format('Y/m/d');
        $previous = $last->format('Y/m').'/01';

        return [
            'این ماه' => [$first->format('Y/m/d'), $current],
            'ماه قبل' => [$previous, $last->format('Y/m/d')],
            'این ماه و ماه قبل' => [$previous, $current],
            'از ابتدای سال' => [$today->format('Y').'/01/01', $current],
        ];
    }

    private function filters(Request $request, array $sellers): array
    {
        $eligible = Rule::in(array_keys($sellers));
        // Only a request without a date range should fall back to the default period.
        $dateRules = [$request->hasAny(['date_from', 'date_to']) ? 'required' : 'nullable', 'string', 'max:16'];
        $data = $request->validate([
            'date_from' => $dateRules, 'date_to' => $dateRules,
            'seller_id' => ['nullable', 'integer', $eligible], 'seller_ids' => ['nullable', 'array'],
            'seller_ids.*' => ['required', 'integer', $eligible],
            'condition' => ['nullable', Rule::in(array_keys(self::CONDITIONS))],
            'status' => ['nullable', Rule::in(array_keys(self::STATUS))],
            'invoice_filter' => ['nullable', Rule::in(array_keys(self::INVOICES))],
            'q' => ['nullable', 'string', 'max:120'], 'sort' => ['nullable', Rule::in(array_keys(self::SORT))],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'date_from.required' => 'تاریخ شروع را وارد کنید.',
            'date_to.required' => 'تاریخ پایان را وارد کنید.',
            'seller_id.in' => 'فروشندهٔ انتخاب‌شده یافت نشد.',
            'seller_ids.*.in' => 'فروشندهٔ انتخاب‌شده یافت نشد.',
        ]);
        [$defaultFrom, $defaultTo] = $this->periods()['این ماه و ماه قبل'];
        $from = JalaliDate::toGregorianDate($data['date_from'] ?? $defaultFrom);
        $to = JalaliDate::toGregorianDate($data['date_to'] ?? $defaultTo);
        if (! $from) {
            throw ValidationException::withMessages(['date_from' => 'تاریخ شروع را به شمسی وارد کنید، مانند ۱۴۰۵/۰۹/۰۱.']);
        }
        if (! $to) {
            throw ValidationException::withMessages(['date_to' => 'تاریخ پایان را به شمسی وارد کنید، مانند ۱۴۰۵/۰۹/۳۰.']);
        }
        if ($to < $from) {
            throw ValidationException::withMessages(['date_from' => 'تاریخ شروع نمی‌تواند بعد از تاریخ پایان باشد.']);
        }
        $ids = isset($data['seller_id']) ? [(int) $data['seller_id']] : array_values(array_unique(array_map('intval', $data['seller_ids'] ?? [])));
        $condition = $data['condition'] ?? 'all';
        $status = $data['status'] ?? 'all';
        $invoiceFilter = $data['invoice_filter'] ?? 'all';

        return [
            'from' => $from, 'to' => $to, 'date_from' => JalaliDate::date($from), 'date_to' => JalaliDate::date($to),
            'seller_ids' => $ids, 'seller_name' => $ids ? implode('، ', array_intersect_key($sellers, array_flip($ids))) : 'همهٔ فروشندگان',
            'condition' => $condition, 'condition_label' => self::CONDITIONS[$condition],
            'status' => $status, 'status_label' => self::STATUS[$status],
            'invoice_filter' => $invoiceFilter, 'invoice_filter_label' => self::INVOICES[$invoiceFilter],
            'q' => trim($data['q'] ?? ''), 'sort' => $data['sort'] ?? 'return_amount',
        ];
    }
}
