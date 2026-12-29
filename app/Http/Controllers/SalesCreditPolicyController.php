<?php

namespace App\Http\Controllers;

use App\Support\ArchivedUsers;
use App\Models\Customer;
use App\Services\SalesWorkflow\DiamondChequeReport;
use App\Services\SalesWorkflow\DiamondCustomerSearch;
use App\Services\SalesWorkflow\SalesCredit;
use App\Support\DiamondCustomers;
use App\Support\OpenAccountAccess;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SalesCreditPolicyController extends Controller
{
    private function checkAccess(Request $request): void
    {
        $actor = $request->user();
        abort_unless(OpenAccountAccess::canManage($actor)
            && PageAccessCatalog::userCan($actor, 'page.finance.accounts'), 403);
        abort_unless(DiamondCustomers::ready(), 404);
    }

    public function legacy(Request $request)
    {
        $this->checkAccess($request);

        return redirect()->route('sales-credit.index');
    }

    public function index(Request $request, SalesCredit $credit, DiamondChequeReport $chequeReport)
    {
        $this->checkAccess($request);
        $actor = $request->user();
        $showCheques = PermissionCatalog::userHasPermission($actor, 'cheques.view')
            && PageAccessCatalog::userCanRoute($actor, 'finance.cheques.index');
        $data = DB::transaction(function () use ($credit, $chequeReport, $showCheques) {
            $customers = DiamondCustomers::members()
                ->leftJoin('sales_credit_groups as g', 'g.id', '=', 'p.group_id')
                ->select(['customers.id', 'customers.name', 'customers.first_name', 'customers.last_name',
                    'customers.company_name', 'customers.mobile', 'customers.is_active',
                    'grant_state.id as version', 'p.revision', 'p.rate', 'p.months', 'p.fee_mode',
                    'p.group_id', 'g.name as group_name'])
                ->selectRaw('COALESCE(g.limit_rial, p.limit_rial) as limit_rial,
                    COALESCE(g.include_pending_cheques, p.include_pending_cheques, 0) as include_pending_cheques')
                ->orderByDesc('grant_state.id')->paginate(20);
            $balances = $credit->diamondBalances($customers->getCollection());
            $cheques = $showCheques ? $chequeReport->forCustomers($customers->getCollection()->modelKeys()) : [];
            $updatedAt = now('Asia/Tehran');

            return compact('customers', 'balances', 'cheques', 'showCheques', 'updatedAt');
        });

        $view = $request->header('X-Diamond-Report') === '1' ? 'sales-credit.report' : 'sales-credit.index';
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store');
    }

    public function search(Request $request, DiamondCustomerSearch $search)
    {
        $this->checkAccess($request);
        $filters = $request->validate(['q' => 'nullable|string|max:120']);
        $matches = collect($search->search($filters['q'] ?? ''));
        $members = $matches->isEmpty() ? [] : DiamondCustomers::members()
            ->whereIn('customers.id', $matches->pluck('id'))->pluck('customers.id')->all();

        return response()->json(['results' => $matches->map(static fn (array $row) => $row + [
            'member' => in_array($row['id'], $members, true),
            'url' => route('sales-credit.edit', $row['id']),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function edit(Request $request, Customer $customer)
    {
        $this->checkAccess($request);
        $permission = DB::table('sales_open_account_permissions')->where('customer_id', $customer->id)->latest('id')->first();
        abort_unless($customer->is_active || ($permission?->allowed ?? false), 404);
        $policy = DB::table('sales_credit_policies')->where('customer_id', $customer->id)->first();
        $groups = DB::table('sales_credit_groups')->orderBy('name')->get()->keyBy('id');
        $credit = app(SalesCredit::class);
        $saved = $credit->policy($customer->id);
        $usage = $saved ? $credit->projection($saved) : null;
        $members = $policy?->group_id ? Customer::withTrashed()
            ->join('sales_credit_policies as p', 'p.customer_id', '=', 'customers.id')
            ->where('p.group_id', $policy->group_id)->orderBy('customers.id')
            ->get(['customers.id', 'customers.name', 'customers.first_name', 'customers.last_name']) : collect();
        $changes = DB::table('sales_credit_changes as audit')
            ->join('users', 'users.id', '=', 'audit.changed_by')
            ->where(function ($query) use ($customer, $policy) {
                $query->where('audit.customer_id', $customer->id);
                if ($policy?->group_id) {
                    $query->orWhere('audit.group_id', $policy->group_id);
                }
            })->orderByDesc('audit.id')->limit(10)->get(['audit.*', DB::raw(ArchivedUsers::nameSql('users.id', 'users.name').' AS actor')]);

        return response()->view('sales-credit.edit', compact('customer', 'permission', 'policy', 'groups', 'changes', 'usage', 'members'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function fields(Request $request): array
    {
        $input = [];
        foreach (['limit_rial', 'rate', 'months'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $value = PhoneNormalizer::normalizeDigits(trim($value));
                $input[$field] = $field === 'limit_rial'
                    ? str_replace([',', '٬', ' '], '', $value)
                    : str_replace('٫', '.', $value);
            }
        }
        $request->merge($input);
        $data = $request->validate([
            'revision' => 'required|integer|min:0',
            'version' => 'required|integer|min:0',
            'allowed' => 'required|boolean',
            'manager_note' => 'nullable|string|max:1000',
            'group_id' => ['nullable', 'regex:/^(new|[1-9][0-9]{0,17})$/D'],
            'group_revision' => 'nullable|integer|min:1',
            'group_name' => 'required_if:group_id,new|nullable|string|max:100',
            'change_group' => 'sometimes|accepted',
            'limit_rial' => ['nullable', 'regex:/^[1-9][0-9]{0,14}$/D'],
            'include_pending_cheques' => 'sometimes|boolean',
            'rate' => ['nullable', 'numeric', 'between:0,100', 'regex:/^[0-9]{1,3}(\.[0-9]{1,4})?$/D'],
            'months' => ['nullable', 'integer', 'between:0,60'],
            'fee_mode' => 'required|in:simple,compound',
        ], [
            'manager_note.*' => 'توضیح مدیر فروش باید حداکثر ۱۰۰۰ نویسه باشد.',
            'group_name.required_if' => 'نام گروه مشترک را بنویسید.',
            'limit_rial.regex' => 'سقف را به ریال و با حداکثر ۱۵ رقم وارد کنید.',
            'rate.*' => 'نرخ باید بین صفر و ۱۰۰ درصد و حداکثر با چهار رقم اعشار باشد.',
            'months.*' => 'مدت باید عدد صحیحی بین صفر و ۶۰ ماه باشد.',
        ]);
        if ((float) ($data['rate'] ?? 0) > 0 && empty($data['months'])) {
            throw ValidationException::withMessages(['months' => 'برای محاسبهٔ کارمزد، مدت را مشخص کنید.']);
        }
        if ((!is_numeric($data['group_id'] ?? null) || isset($data['change_group'])) && empty($data['limit_rial'])) {
            throw ValidationException::withMessages(['limit_rial' => 'سقف بدهی را به ریال وارد کنید.']);
        }

        return $data;
    }

    public function update(Request $request, Customer $customer)
    {
        $this->checkAccess($request);
        if (in_array($request->input('allowed'), [0, '0', false], true)) {
            return $this->remove($request, $customer);
        }
        $data = $this->fields($request);
        $actor = $request->user();
        DB::transaction(function () use ($data, $customer, $actor) {
            $current = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $policy = DB::table('sales_credit_policies')->where('customer_id', $current->id)->lockForUpdate()->first();
            $permission = DB::table('sales_open_account_permissions')->where('customer_id', $current->id)
                ->latest('id')->lockForUpdate()->first();
            if ((int) $data['revision'] !== (int) ($policy->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'شرایط مشتری تغییر کرده است. آخرین مقادیر را بررسی کنید.']);
            }
            $target = $data['group_id'] ?? null;
            $oldId = $policy?->group_id;
            $newId = is_numeric($target) ? (int) $target : null;
            $groups = DB::table('sales_credit_groups')->whereIn('id', array_filter([$oldId, $newId]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $oldGroup = $groups->get($oldId);
            $group = $groups->get($newId);
            if ($newId && (!$group || (int) ($data['group_revision'] ?? 0) !== $group->revision)) {
                throw ValidationException::withMessages(['group_revision' => 'شرایط گروه تغییر کرده است. دوباره گروه و سقف را بررسی کنید.']);
            }
            if ($group && !isset($data['change_group'])
                && ((isset($data['limit_rial']) && (int) $data['limit_rial'] !== (int) $group->limit_rial)
                    || (isset($data['include_pending_cheques']) && (bool) $data['include_pending_cheques'] !== (bool) $group->include_pending_cheques))) {
                throw ValidationException::withMessages(['change_group' => 'تغییر شرایط برای همهٔ اعضای گروه را تأیید کنید.']);
            }

            OpenAccountAccess::setAllowed($current, $actor, (bool) $data['allowed'], (int) $data['version']);
            $stamp = ['changed_by' => $actor->id, 'updated_at' => now()];
            $limit = ['limit_rial' => (int) ($data['limit_rial'] ?? 0), 'include_pending_cheques' => (bool) ($data['include_pending_cheques'] ?? false)];
            if ($target === 'new') {
                try {
                    $newId = DB::table('sales_credit_groups')->insertGetId($limit + $stamp + [
                        'name' => trim($data['group_name']), 'created_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['group_name' => 'این گروه از قبل وجود دارد. آن را از فهرست انتخاب کنید.']);
                }
            }
            // Membership changes invalidate previous group decisions, even if the ceiling did not move.
            foreach ($groups as $row) {
                $shared = $row->id === $newId && isset($data['change_group']) ? $limit : [];
                if ($oldId !== $newId || ($shared && ($row->limit_rial !== $limit['limit_rial']
                    || (bool) $row->include_pending_cheques !== $limit['include_pending_cheques']))) {
                    DB::table('sales_credit_groups')->where('id', $row->id)
                        ->update($shared + $stamp + ['revision' => $row->revision + 1]);
                }
            }
            $values = [
                'manager_note' => $data['manager_note'] ?? null,
                'group_id' => $newId, 'rate' => (float) ($data['rate'] ?? 0),
                'months' => (int) ($data['months'] ?? 0), 'fee_mode' => $data['fee_mode'],
            ] + ($newId ? ['limit_rial' => null, 'include_pending_cheques' => false] : $limit);
            $newGroup = $newId ? DB::table('sales_credit_groups')->find($newId) : null;
            $before = ['policy' => $policy, 'allowed' => (bool) ($permission->allowed ?? false), 'group' => $oldGroup, 'target' => $group];
            $same = $policy && $policy->manager_note === $values['manager_note'] && $oldId === $newId && $oldGroup?->revision === $newGroup?->revision
                && $before['allowed'] === (bool) $data['allowed']
                && $policy->limit_rial === $values['limit_rial'] && (bool) $policy->include_pending_cheques === $values['include_pending_cheques']
                && (float) $policy->rate === $values['rate'] && $policy->months === $values['months'] && $policy->fee_mode === $values['fee_mode'];
            if ($same) {
                return;
            }
            $record = ['customer_id' => $current->id];
            $values += $stamp + ['revision' => ($policy->revision ?? 0) + 1];
            DB::table('sales_credit_policies')->updateOrInsert($record, $values + ($policy ? [] : ['created_at' => now()]));
            DB::table('sales_credit_changes')->insert($record + [
                'changed_by' => $actor->id, 'group_id' => $newId, 'created_at' => now(),
                'before' => json_encode($before, JSON_THROW_ON_ERROR),
                'after' => json_encode(['policy' => $values, 'group' => $newGroup, 'allowed' => (bool) $data['allowed']], JSON_THROW_ON_ERROR),
            ]);
        }, 3);

        return redirect()->route('sales-credit.index')->with('success', 'مشخصات مشتری دایموند ذخیره شد.');
    }

    private function remove(Request $request, Customer $customer)
    {
        $data = $request->validate(['revision' => 'required|integer|min:0', 'version' => 'required|integer|min:1']);
        $actor = $request->user();
        DB::transaction(function () use ($data, $customer, $actor) {
            $current = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $policy = DB::table('sales_credit_policies')->where('customer_id', $current->id)->lockForUpdate()->first();
            if ((int) $data['revision'] !== (int) ($policy->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'شرایط مشتری تغییر کرده است. فهرست را تازه کنید.']);
            }
            $group = $policy?->group_id ? DB::table('sales_credit_groups')->where('id', $policy->group_id)
                ->lockForUpdate()->first() : null;
            $last = DB::table('sales_open_account_permissions')->where('customer_id', $current->id)
                ->latest('id')->lockForUpdate()->first();
            if (!$last?->allowed) {
                throw ValidationException::withMessages(['version' => 'این مشتری دیگر عضو دایموند نیست.']);
            }
            OpenAccountAccess::setAllowed($current, $actor, false, (int) $data['version']);
            $stamp = ['changed_by' => $actor->id, 'updated_at' => now()];
            if ($group) {
                DB::table('sales_credit_groups')->where('id', $group->id)->update($stamp + ['revision' => $group->revision + 1]);
            }
            // Keep the historical agreement for audit, but release this member from the shared ceiling.
            if ($policy) {
                DB::table('sales_credit_policies')->where('id', $policy->id)->update($stamp + [
                    'group_id' => null, 'limit_rial' => $group?->limit_rial ?? $policy->limit_rial,
                    'include_pending_cheques' => false, 'manager_note' => null, 'revision' => $policy->revision + 1,
                ]);
            }
            DB::table('sales_credit_changes')->insert([
                'customer_id' => $current->id, 'changed_by' => $actor->id, 'group_id' => $group?->id, 'created_at' => now(),
                'before' => json_encode(['policy' => $policy, 'allowed' => true, 'group' => $group], JSON_THROW_ON_ERROR),
                'after' => json_encode(['policy' => null, 'allowed' => false], JSON_THROW_ON_ERROR),
            ]);
        }, 3);

        return redirect()->route('sales-credit.index')->with('success', 'عضویت دایموند و مجوز حساب‌باز لغو شد.');
    }
}
