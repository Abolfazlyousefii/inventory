<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\OperationsOverview\{PurchasesOverview, ReturnsOverview, ShippingOverview, SuppliersOverview};
use App\Support\{JalaliDate, PageAccessCatalog, PhoneNormalizer, SalesActivityFormat};
use Illuminate\Http\{RedirectResponse, Request, Response};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class OperationsOverviewController extends Controller
{
    private const TABS = [
        'purchases' => [
            'label' => 'خرید کالا', 'service' => PurchasesOverview::class,
            'search' => 'شماره خرید، تأمین‌کننده یا کالا', 'date' => 'تاریخ ثبت خرید',
        ],
        'shipping' => [
            'label' => 'ارسال بار', 'service' => ShippingOverview::class,
            'search' => 'فاکتور، مشتری، موبایل یا کد رهگیری', 'date' => 'تاریخ وضعیت ارسال',
        ],
        'returns' => [
            'label' => 'برگشت از فروش', 'service' => ReturnsOverview::class,
            'search' => 'سند برگشت، فاکتور، مشتری یا کالا', 'date' => 'تاریخ ثبت برگشت',
        ],
        'suppliers' => [
            'label' => 'تأمین‌کنندگان', 'service' => SuppliersOverview::class,
            'search' => 'نام، کد یا تلفن تأمین‌کننده', 'date' => 'تاریخ ثبت خرید',
        ],
    ];

    private function tabs(Request $request): array
    {
        return array_filter(self::TABS, static fn (string $key) =>
            PageAccessCatalog::userCanRoute($request->user(), 'finance.oversight.'.$key), ARRAY_FILTER_USE_KEY);
    }

    public function index(Request $request): RedirectResponse
    {
        $first = array_key_first($this->tabs($request));
        abort_if($first === null, 403);

        return redirect()->route('finance.oversight.'.$first)->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request): Response
    {
        // Both the tab and its detail data are bound to the authorized named route.
        $tab = substr($request->route()->getName(), strlen('finance.oversight.'));
        $tabs = $this->tabs($request);
        abort_unless(isset($tabs[$tab]), 403);
        $report = app($tabs[$tab]['service']);
        $statuses = $report->statuses();
        $input = $request->only(['q', 'from', 'to', 'status', 'page', 'detail', 'detail_page']);
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $input[$key] = PhoneNormalizer::normalizeDigits(trim($value));
            }
        }
        $validator = Validator::make($input, [
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'string', 'max:10'],
            'to' => ['nullable', 'string', 'max:10'],
            'status' => ['nullable', 'string', Rule::in(array_keys($statuses))],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'detail' => ['sometimes', 'integer', 'min:1'],
            'detail_page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        $invalid = $validator->fails();
        $params = array_filter($input, static fn ($v) => is_string($v) && $v !== '' && mb_strlen($v) <= 100);
        $from = JalaliDate::toGregorianDate($params['from'] ?? null);
        $to = JalaliDate::toGregorianDate($params['to'] ?? null);
        $error = match (true) {
            $invalid => 'مقادیر جست‌وجو و فیلترها را بررسی کنید.',
            isset($params['from']) && !$from, isset($params['to']) && !$to => 'تاریخ شمسی معتبر وارد کنید. نمونه ۱۴۰۵/۱۰/۰۱',
            $from && $to && $from > $to => 'تاریخ شروع باید پیش از تاریخ پایان یا برابر با آن باشد.',
            default => null,
        };
        $filters = [
            'q' => $params['q'] ?? '', 'from' => $from, 'to' => $to,
            'status' => $params['status'] ?? '', 'page' => (int) ($params['page'] ?? 1),
            'detail_page' => (int) ($params['detail_page'] ?? 1),
        ];
        $dates = Arr::only($params, ['from', 'to']);
        $listParams = Arr::except($params, ['detail', 'detail_page']);
        $base = route('finance.oversight.'.$tab);
        $fa = static fn ($value) => is_int($value)
            ? SalesActivityFormat::fa(number_format($value, 0, '.', '٬'))
            : SalesActivityFormat::fa($value);
        $fragment = !$error && isset($params['detail']) && $request->header('X-Overview-Detail') === '1';
        $detail = $listing = null;
        if (!$error) {
            if (isset($params['detail'])) {
                $detail = $report->detail($filters, (int) $params['detail']);
            } else {
                $listing = $report->listing($filters);
            }
        }

        return response()->view(
            'finance.oversight.'.($fragment ? 'detail' : 'index'),
            compact('tabs', 'tab', 'statuses', 'params', 'dates', 'listParams', 'base', 'listing', 'detail', 'error', 'fragment', 'fa'),
            $error ? 422 : 200
        )->withHeaders(['Cache-Control' => 'private, no-store', 'Vary' => 'X-Overview-Detail']);
    }
}
