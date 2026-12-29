<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Exports\TopProductsExport;
use App\Models\Invoice;
use App\Services\SalesDocumentAccessService;
use App\Services\TopProductsDashboard;
use App\Services\TopProductsReportService;
use App\Support\JalaliDate;
use App\Support\PageAccessCatalog;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Morilog\Jalali\Jalalian;

class TopProductsReportController extends Controller
{
    public function filters(Request $request): array
    {
        foreach (['year', 'month', 'quarter'] as $field) {
            if ($request->has($field)) {
                $request->merge([$field => strtr((string) $request->input($field), array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')))]);
            }
        }
        $data = $request->validate(['date_from' => ['nullable', 'string', 'max:16'], 'date_to' => ['nullable', 'string', 'max:16'],
            'period' => ['nullable', Rule::in(['month', 'quarter', 'year', 'custom'])],
            'year' => ['nullable', 'integer', 'between:1300,1500'], 'month' => ['nullable', 'integer', 'between:1,12'], 'quarter' => ['nullable', 'integer', 'between:1,4'],
            'group' => ['nullable', Rule::in(['product', 'variant'])], 'metric' => ['nullable', Rule::in(['quantity', 'revenue', 'velocity', 'buyers', 'days_sold', 'coverage'])],
            'scope' => ['nullable', Rule::in(['active', 'all'])],
            'warehouse' => ['nullable', Rule::in(['central', 'showroom', 'all'])],
            'ranking' => ['nullable', Rule::in(['most', 'least'])],
            'sales' => ['nullable', Rule::in(['sold', 'unsold', 'insufficient', 'supply', 'stagnant'])],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'seller_id' => ['nullable', 'integer', 'exists:users,id'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $today = Jalalian::fromDateTime(now());
        $period = $data['period'] ?? (($request->filled('date_from') || $request->filled('date_to')) ? 'custom' : 'month');
        $year = (int) ($data['year'] ?? $today->getYear());
        $month = (int) ($data['month'] ?? $today->getMonth());
        $quarter = (int) ($data['quarter'] ?? ceil($today->getMonth() / 3));
        if ($period === 'custom') {
            $from = $data['date_from'] ?? '';
            $to = $data['date_to'] ?? '';
        } else {
            $firstMonth = match ($period) {
                'year' => 1,'quarter' => ($quarter - 1) * 3 + 1,default => $month
            };
            $first = Jalalian::fromFormat('Y/m/d', sprintf('%04d/%02d/01', $year, $firstMonth));
            $from = $first->format('Y/m/d');
            $to = $first->addMonths(match ($period) {
                'year' => 12,'quarter' => 3,default => 1
            })->subDays(1)->format('Y/m/d');
        }
        $start = JalaliDate::toGregorianDate($from);
        $end = JalaliDate::toGregorianDate($to);
        if (! $start || ! $end || $start > $end) {
            throw ValidationException::withMessages(['date_from' => 'بازهٔ تاریخ شمسی معتبر انتخاب کنید؛ شروع باید قبل از پایان باشد.']);
        }
        $source = $data['warehouse'] ?? 'all';
        $sales = $data['sales'] ?? 'sold';
        $metric = $data['metric'] ?? 'buyers';
        if (! empty($data['seller_id'])) {
            if (in_array($sales, ['unsold', 'supply', 'stagnant'], true)) {
                $sales = 'sold';
            }
            if ($metric === 'coverage') {
                $metric = 'quantity';
            }
        }
        if ($sales === 'supply') {
            $metric = 'coverage';
        }
        if (in_array($sales, ['unsold', 'insufficient', 'stagnant'], true)) {
            $metric = 'quantity';
        }

        return ['from' => $start, 'to' => $end, 'date_from' => JalaliDate::date($start), 'date_to' => JalaliDate::date($end),
            'period' => $period, 'year' => $year, 'month' => $month, 'quarter' => $quarter,
            'warehouse' => $source, 'warehouse_name' => match ($source) {
                'central' => 'انبار مرکزی','showroom' => 'شوروم',default => 'انبار مرکزی و شوروم'
            },
            'scope' => $data['scope'] ?? 'active', 'group' => $data['group'] ?? 'product', 'metric' => $metric,
            'ranking' => $sales === 'supply' ? 'least' : ($data['ranking'] ?? 'most'), 'sales' => $sales,
            'category_id' => $data['category_id'] ?? null, 'seller_id' => $data['seller_id'] ?? null, 'product_id' => null];
    }

    /** Keep the screen, printable report and spreadsheet on one selection. */
    private function selection(array $report, array $filters): array
    {
        if ($filters['sales'] !== 'sold') {
            return $report[$filters['sales']] ?? [];
        }
        $metric = $filters['metric'];
        if (in_array($metric, ['velocity', 'coverage'], true)) {
            return array_values(array_filter($report['rows'], fn ($r) => ($r[$metric] ?? null) !== null && $r['velocity'] > 0));
        }

        return $report['rows'];
    }

    private function historyInfo(array $report): array
    {
        return ['history_start' => $report['history_start'] ?? null, 'through' => $report['through'] ?? null,
            'observed_days' => $report['observed_days'] ?? 0, 'history_complete' => $report['history_complete'] ?? false];
    }

    public function index(Request $request, TopProductsReportService $service)
    {
        $filters = $this->filters($request);
        $report = $service->report($filters);
        $filters += $this->historyInfo($report);
        $all = collect($this->selection($report, $filters));
        $page = (int) $request->input('page', 1);
        $rows = new LengthAwarePaginator($all->forPage($page, 30)->values(), $all->count(), 30, $page, ['path' => $request->url(), 'query' => $request->query()]);
        $categories = DB::table('categories')->orderBy('name')->get(['id', 'name', 'parent_id']);
        $dashboard = app(TopProductsDashboard::class)->build($report, $filters, $categories);
        $chart = ['bars' => $all->values(), 'total' => $report['summary'][$dashboard['metric']],
            'metric' => in_array($filters['sales'], ['unsold', 'insufficient', 'stagnant'], true) ? 'stock' : $filters['metric'],
            'group' => $filters['group'], 'sales' => $filters['sales'], 'warehouse' => $filters['warehouse_name'], 'dashboard' => $dashboard];

        return view('finance.top-products.index', compact('filters', 'report', 'rows', 'chart') + [
            'categories' => $categories,
            'sellers' => User::query()->withoutArchived()->orderBy('name')->get(['id', 'name'])]);
    }

    public function detail(Request $request, TopProductsReportService $service)
    {
        $request->validate(['product_id' => ['required', 'integer', 'min:1'], 'variant_id' => ['nullable', 'integer', 'min:1']]);
        $filters = $this->filters($request);
        $filters['product_id'] = (int) $request->product_id;
        $filters['group'] = 'variant';
        $filters['variant_id'] = $request->integer('variant_id') ?: null;
        $report = $service->report($filters);
        $report['rows'] = array_merge($report['rows'], $report['unsold'] ?? []);
        unset($report['unsold'], $report['supply'], $report['stagnant'], $report['insufficient']);
        $ids = array_column($report['invoices'], 'id');
        $invoices = PageAccessCatalog::userCanRoute($request->user(), 'invoices.show') ? Invoice::whereIn('id', $ids)->get()->keyBy('id') : collect();
        $access = app(SalesDocumentAccessService::class);
        foreach ($report['invoices'] as &$row) {
            $invoice = $invoices->get($row['id']);
            $row['url'] = $invoice && $access->canViewInvoiceReadonly($invoice, $request->user()) ? route('invoices.show', $row['uuid']) : null;
            $row['shipped_at'] = JalaliDate::dateTime($row['shipped_at']);
        } unset($row);
        foreach ($report['trend'] as &$row) {
            $row['day'] = JalaliDate::date($row['day']);
        } unset($row);

        return response()->json($report);
    }

    public function export(Request $request, TopProductsReportService $service)
    {
        $request->validate(['format' => ['required', Rule::in(['xlsx', 'print'])]]);
        $filters = $this->filters($request);
        $report = $service->report($filters);
        $filters += $this->historyInfo($report);
        $report['rows'] = $this->selection($report, $filters);
        $filters['category_name'] = $filters['category_id'] ? DB::table('categories')->where('id', $filters['category_id'])->value('name') : 'همه';
        $filters['seller_name'] = $filters['seller_id'] ? User::find($filters['seller_id'], ['id', 'name'])?->name : 'همه';
        $filters['undated_invoices'] = $report['undated_invoices'];
        if ($request->format === 'print') {
            return view('finance.top-products.print', compact('filters', 'report'));
        }

        return Excel::download(new TopProductsExport($report['rows'], $filters), ($filters['sales'] === 'unsold' ? 'unsold-products-' : ($filters['ranking'] === 'least' ? 'least-products-' : 'top-products-')).$filters['from'].'-'.$filters['to'].'.xlsx');
    }
}
