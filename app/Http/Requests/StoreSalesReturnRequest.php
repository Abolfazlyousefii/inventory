<?php

namespace App\Http\Requests;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ModelList;
use App\Models\ProductVariant;
use App\Models\SalesReturnDocument;
use App\Models\SalesReturnDocumentItem;
use App\Services\SalesReturnCalculationService;
use App\Services\SalesReturnItemsPayloadDecoder;
use App\Services\SalesReturnNewProductPayloadNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'submission_token' => [in_array($this->route()?->getName(), ['vouchers.return-from-sale.store','sales-returns.store'], true) ? 'required' : 'nullable', 'uuid'],
            'return_flow' => ['nullable', Rule::in([SalesReturnDocument::FLOW_PHYSICAL, SalesReturnDocument::FLOW_FINANCIAL_ONLY, SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED])],
            'financial_only_reason' => ['required_if:return_flow,financial_only', 'nullable', 'string', 'min:3', 'max:1000'],
            'commission_effect_type' => ['nullable', Rule::in(array_keys(SalesReturnDocument::commissionEffectLabels()))],
            'items_payload' => ['nullable', 'string', 'max:8388608'],
            'source_type' => ['required', Rule::in([SalesReturnDocument::SOURCE_INTERNAL_INVOICE, SalesReturnDocument::SOURCE_SAZEH_HESAB])],
            'customer_id' => ['required', 'exists:customers,id'],
            'purchase_selection' => ['nullable', 'boolean'],
            'invoice_id' => [Rule::requiredIf($this->input('source_type') === SalesReturnDocument::SOURCE_INTERNAL_INVOICE
                && ! $this->usesPurchaseSelection()), 'nullable', 'exists:invoices,id'],
            'external_invoice_number' => ['required_if:source_type,'.SalesReturnDocument::SOURCE_SAZEH_HESAB, 'nullable', 'string', 'max:100'],
            'external_invoice_date' => ['required_if:source_type,'.SalesReturnDocument::SOURCE_SAZEH_HESAB, 'nullable', 'date_format:Y-m-d'],
            'default_destination_warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where(fn ($query) => $query->where('is_active', true)->whereIn('type', ['central', 'return']))],
            'return_reason' => ['required', Rule::in(array_keys(SalesReturnDocument::returnReasonLabels()))],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'description' => ['required_if:return_reason,other', 'nullable', 'string'],
            'action' => ['nullable', Rule::in(['draft', 'apply'])],
            'items' => ['required', 'array', 'min:1'],
            'items.*.invoice_item_id' => [$this->usesPurchaseSelection() ? 'required' : 'nullable', 'exists:invoice_items,id'],
            'items.*.item_source' => ['required', Rule::in([SalesReturnDocumentItem::SOURCE_INVOICE_ITEM, SalesReturnDocumentItem::SOURCE_EXISTING_PRODUCT, SalesReturnDocumentItem::SOURCE_NEW_PRODUCT])],
            'items.*.product_variant_id' => ['nullable', 'exists:product_variants,id'],
            'items.*.return_quantity' => ['required', 'integer', 'min:1'],
            'items.*.item_condition' => ['required', Rule::in([SalesReturnDocumentItem::CONDITION_HEALTHY, SalesReturnDocumentItem::CONDITION_DAMAGED])],
            'items.*.destination_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where(fn ($query) => $query->where('is_active', true)->whereIn('type', ['central', 'return']))],
            'items.*.refund_unit_price' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'items.*.purchase_price' => ['nullable', 'integer', 'min:0'],
            'items.*.sell_price' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'items.*.new_product_payload' => ['nullable', 'array'],
            'items.*.new_product_payload.product_name' => ['nullable', 'string', 'max:255'],
            'items.*.new_product_payload.category_id' => ['nullable', 'exists:categories,id'],
            'items.*.new_product_payload.model_list_id' => ['nullable', 'exists:model_lists,id'],
            'items.*.new_product_payload.variant_name' => ['nullable', 'string', 'max:255'],
            'items.*.new_product_payload.variety_name' => ['nullable', 'string', 'max:120'],
            'items.*.new_product_payload.variety_code' => ['nullable', 'digits:4'],
            'items.*.new_product_payload.sku' => ['nullable', 'string', 'max:150'],
            'items.*.new_product_payload.barcode' => ['nullable', 'string', 'max:150'],
            'items.*.new_product_payload.purchase_price' => ['nullable', 'integer', 'min:0'],
            'items.*.new_product_payload.sell_price' => ['nullable', 'integer', 'min:0'],

            'items.*.new_product_payload.schema_version' => ['nullable', 'integer'],
            'items.*.new_product_payload.temporary_product_uuid' => ['nullable', 'uuid'],
            'items.*.new_product_payload.name' => ['nullable', 'string', 'max:255'],
            'items.*.new_product_payload.is_sellable' => ['nullable', 'boolean'],
            'items.*.new_product_payload.unit' => ['nullable', 'string', 'max:50'],
            'items.*.new_product_payload.use_models' => ['nullable', 'boolean'],
            'items.*.new_product_payload.model_brand_group' => ['nullable', 'string', 'max:120'],
            'items.*.new_product_payload.model_list_ids' => ['nullable', 'array'],
            'items.*.new_product_payload.model_list_ids.*' => ['integer', 'exists:model_lists,id'],
            'items.*.new_product_payload.use_designs' => ['nullable', 'boolean'],
            'items.*.new_product_payload.designs' => ['nullable', 'array'],
            'items.*.new_product_payload.designs.*.index' => ['required_with:items.*.new_product_payload.designs', 'integer', 'min:1', 'max:99'],
            'items.*.new_product_payload.designs.*.name' => ['required_with:items.*.new_product_payload.designs', 'string', 'max:120'],
            'items.*.new_product_payload.refund_unit_price_default' => ['nullable', 'integer', 'min:1'],
            'items.*.new_product_payload.selected_variants' => ['nullable', 'array', 'min:1'],
            'items.*.new_product_payload.selected_variants.*.temporary_variant_uuid' => ['nullable', 'uuid'],
            'items.*.new_product_payload.selected_variants.*.model_list_id' => ['nullable', 'exists:model_lists,id'],
            'items.*.new_product_payload.selected_variants.*.design_index' => ['nullable', 'integer', 'min:0', 'max:99'],
            'items.*.new_product_payload.selected_variants.*.display_name' => ['nullable', 'string', 'max:255'],
            'items.*.new_product_payload.selected_variants.*.preview_code' => ['nullable', 'string', 'max:30'],
        ];
    }

    public function usesPurchaseSelection(): bool
    {
        return $this->route()?->named('vouchers.return-from-sale.store')
            && $this->input('source_type') === SalesReturnDocument::SOURCE_INTERNAL_INVOICE
            && $this->boolean('purchase_selection');
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('items_payload')) {
            $this->merge([
                'items' => app(SalesReturnItemsPayloadDecoder::class)
                    ->decode((string) $this->input('items_payload')),
            ]);
        }

        $document = $this->route('document');
        if (in_array($this->route()?->getName(), ['vouchers.return-from-sale.store', 'sales-returns.store'], true)
            || $document?->isSimpleWorkflow()) {
            $this->merge(app(\App\Services\SimpleSalesReturnWorkflow::class)->normalize($this->all()));
        }

        $externalInvoiceDate = $this->input('external_invoice_date');
        if (is_string($externalInvoiceDate)) {
            $externalInvoiceDate = trim($externalInvoiceDate);
            if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T\s]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)$/', $externalInvoiceDate, $matches) === 1) {
                $externalInvoiceDate = $matches[1];
            }
        }

        $defaultWarehouse = $this->input('default_destination_warehouse_id');
        $items = collect($this->input('items', []))->map(function ($row) use ($defaultWarehouse) {
            $row = (array) $row;
            if (blank($row['destination_warehouse_id'] ?? null) && filled($defaultWarehouse)) {
                $row['destination_warehouse_id'] = $defaultWarehouse;
            }
            if (blank($row['item_condition'] ?? null)) {
                $row['item_condition'] = SalesReturnDocumentItem::CONDITION_HEALTHY;
            }
            foreach (['refund_unit_price', 'sell_price'] as $field) {
                if (isset($row[$field])) {
                    $value = trim(strtr((string) $row[$field], array_combine(
                        preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
                        str_split('01234567890123456789')
                    )));
                    // Keep invalid signs and decimals intact so integer validation rejects them.
                    $value = preg_replace('/\s*ریال$/u', '', $value);
                    if (preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:[,٬][0-9]{3})+)$/u', $value)) {
                        $digits = str_replace([',', '٬'], '', $value);
                        $value = strlen($digits) <= 13 ? (int) $digits : $digits;
                    }
                    $row[$field] = $value === '' ? null : $value;
                }
            }
            if (is_array($row['new_product_payload'] ?? null)) {
                $row['new_product_payload'] = app(SalesReturnNewProductPayloadNormalizer::class)
                    ->normalize($row['new_product_payload']);
            }

            return $row;
        })->all();
        $this->merge([
            'external_invoice_date' => $externalInvoiceDate,
            'items' => $items,
        ]);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $source = $this->input('source_type');
            $items = collect($this->input('items', []));
            if ($source === SalesReturnDocument::SOURCE_INTERNAL_INVOICE) {
                if ($this->usesPurchaseSelection()) {
                    foreach ($items as $index => $row) {
                        if (($row['item_source'] ?? null) !== SalesReturnDocumentItem::SOURCE_INVOICE_ITEM) {
                            $validator->errors()->add("items.$index.item_source", 'هر قلم باید به یک ردیف خرید مشتری مرتبط باشد.');
                        }
                    }

                    // This form carries the invoice item for each row. Ownership, prices,
                    // eligibility and quantities are rechecked under lock when persisting.
                    return;
                }
                $invoice = Invoice::find((int) $this->input('invoice_id'));
                if (! $invoice) {
                    return;
                }
                if ((int) $invoice->customer_id !== (int) $this->input('customer_id')) {
                    $validator->errors()->add('invoice_id', 'فاکتور متعلق به مشتری انتخاب‌شده نیست.');
                }
                $canOverride = $this->user()?->can('sales_returns.override_invoice_status') ?? false;
                if (! $canOverride && $invoice->status !== Invoice::STATUS_SHIPPED) {
                    $validator->errors()->add('invoice_id', 'فقط فاکتور ارسال‌شده مجاز است.');
                }
                if (in_array($invoice->status, [Invoice::STATUS_NOT_SHIPPED, 'draft', 'cancelled', 'canceled'], true)) {
                    $validator->errors()->add('invoice_id', 'فاکتور لغوشده یا پیش‌نویس قابل برگشت نیست.');
                }
                $ids = [];
                foreach ($items as $idx => $row) {
                    $id = (int) ($row['invoice_item_id'] ?? 0);
                    if ($id <= 0) {
                        $validator->errors()->add("items.$idx.invoice_item_id", 'آیتم فاکتور الزامی است.');

                        continue;
                    }
                    $rowKey = in_array($this->input('return_flow'), [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED], true) ? $id.':'.($row['destination_warehouse_id'] ?? 0) : $id;
                    if (isset($ids[$rowKey])) {
                        $validator->errors()->add("items.$idx.invoice_item_id", 'آیتم فاکتور تکراری است.');
                    }
                    $ids[$rowKey] = true;
                    if (! InvoiceItem::where('invoice_id', $invoice->id)->whereKey($id)->exists()) {
                        $validator->errors()->add("items.$idx.invoice_item_id", 'آیتم متعلق به این فاکتور نیست.');
                    }
                }
                $routeDocument = $this->route('document');
                $excludeDocumentId = ($routeDocument?->isApplied() || $routeDocument?->isPendingWarehouse()) ? (int) $routeDocument->id : null;
                $previewMethod = in_array($this->input('return_flow'), [SalesReturnDocument::FLOW_RETURN_ONLY, SalesReturnDocument::FLOW_CONTROLLED], true) ? 'calculatePartitionedPreview' : 'calculateInternalPreview';
                $preview = app(SalesReturnCalculationService::class)->$previewMethod(
                    $invoice,
                    $items->all(),
                    $excludeDocumentId
                );
                $byId = collect($preview)->keyBy(fn ($row) => (int) $row['invoice_item']->id);
                foreach ($items as $idx => $row) {
                    $id = (int) ($row['invoice_item_id'] ?? 0);
                    $qty = (int) ($row['return_quantity'] ?? 0);
                    $p = $byId->get($id);
                    if ($p && $qty > (int) $p['returnable_quantity']) {
                        $validator->errors()->add("items.$idx.return_quantity", 'تعداد برگشتی بیشتر از قابل برگشت است.');
                    }
                }
            }

            if ($source === SalesReturnDocument::SOURCE_SAZEH_HESAB) {
                foreach ($items as $idx => $row) {
                    $src = $row['item_source'] ?? null;
                    if ($src === SalesReturnDocumentItem::SOURCE_INVOICE_ITEM) {
                        $validator->errors()->add("items.$idx.item_source", 'در سازه‌حساب آیتم فاکتور داخلی مجاز نیست.');
                    }
                    if ($this->input('action') !== 'draft' && (int) ($row['refund_unit_price'] ?? 0) < 1) {
                        $validator->errors()->add("items.$idx.refund_unit_price", 'قیمت برگشتی مشتری الزامی است.');
                    }
                    if ($src === SalesReturnDocumentItem::SOURCE_EXISTING_PRODUCT && empty($row['product_variant_id'])) {
                        $validator->errors()->add("items.$idx.product_variant_id", 'تنوع کالای موجود الزامی است.');
                    }
                    if ($src === SalesReturnDocumentItem::SOURCE_NEW_PRODUCT) {
                        if (! ($this->user()?->can('sales_returns.create_product') ?? false)) {
                            $validator->errors()->add("items.$idx.new_product_payload", 'مجوز تعریف کالای جدید را ندارید.');
                        }
                        $p = $row['new_product_payload'] ?? [];
                        foreach (['name', 'category_id'] as $field) {
                            if (blank($p[$field] ?? null)) {
                                $validator->errors()->add("items.$idx.new_product_payload.$field", 'این فیلد الزامی است.');
                            }
                        }
                        if (($p['schema_version'] ?? null) == 2) {
                            $useModels = ($p['use_models'] ?? false) === true;
                            $useDesigns = ($p['use_designs'] ?? false) === true;
                            if ($useModels && empty($p['model_list_ids'])) {
                                $validator->errors()->add("items.$idx.new_product_payload.model_list_ids", 'حداقل یک مدل انتخاب کنید.');
                            }
                            if ($useModels && filled($p['model_brand_group'] ?? null)) {
                                $badBrand = ModelList::whereIn('id', $p['model_list_ids'] ?? [])->where('brand', '<>', $p['model_brand_group'])->exists();
                                if ($badBrand) {
                                    $validator->errors()->add("items.$idx.new_product_payload.model_brand_group", 'مدل‌ها متعلق به برند انتخاب‌شده نیستند.');
                                }
                            }
                            if ($useDesigns && empty($p['designs'])) {
                                $validator->errors()->add("items.$idx.new_product_payload.designs", 'حداقل یک طرح کامل وارد کنید.');
                            }
                            if (empty($p['selected_variants'])) {
                                $validator->errors()->add("items.$idx.new_product_payload.selected_variants", 'حداقل یک تنوع برای کالا انتخاب کنید.');
                            }
                        } else {
                            if (blank($p['variant_name'] ?? null)) {
                                $validator->errors()->add("items.$idx.new_product_payload.variant_name", 'این فیلد الزامی است.');
                            }
                        }
                        foreach (['sku' => 'variant_code', 'barcode' => 'variant_code'] as $field => $column) {
                            if (filled($p[$field] ?? null) && ProductVariant::where($column, $p[$field])->exists()) {
                                $validator->errors()->add("items.$idx.new_product_payload.$field", 'کد یا بارکد تکراری است.');
                            }
                        }
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'customer_id.required' => 'مشتری را انتخاب کنید.',
            'customer_id.exists' => 'مشتری انتخاب‌شده دیگر موجود نیست.',
            'invoice_id.required' => 'فاکتور مرجع را انتخاب کنید.',
            'external_invoice_number.required_if' => 'شماره فاکتور سازه‌حساب را وارد کنید.',
            'external_invoice_date.required_if' => 'تاریخ فاکتور سازه‌حساب را وارد کنید.',
            'external_invoice_date.date_format' => 'تاریخ فاکتور نامعتبر است؛ تاریخ شمسی را دوباره بررسی کنید.',
            'default_destination_warehouse_id.required' => 'انبار مقصد را انتخاب کنید.',
            'default_destination_warehouse_id.exists' => 'انبار مقصد نامعتبر است.',
            'items.required' => 'حداقل یک کالا به سند اضافه کنید.',
            'items.min' => 'حداقل یک کالا به سند اضافه کنید.',
            'items.*.return_quantity.integer' => 'تعداد برگشت باید عدد صحیح باشد.',
            'items.*.return_quantity.min' => 'تعداد برگشت باید حداقل یک عدد باشد.',
            'items.*.new_product_payload.is_sellable.boolean' => 'وضعیت قابل فروش کالا نامعتبر است.',
            'items.*.new_product_payload.use_models.boolean' => 'وضعیت مدل‌لیست کالا نامعتبر است.',
            'items.*.new_product_payload.use_designs.boolean' => 'وضعیت طرح‌بندی کالا نامعتبر است.',
            'items.*.new_product_payload.model_list_ids.required' => 'حداقل یک مدل انتخاب کنید.',
            'items.*.new_product_payload.designs.required' => 'حداقل یک طرح کامل وارد کنید.',
            'items.*.new_product_payload.selected_variants.required' => 'حداقل یک تنوع برای کالا انتخاب کنید.',
        ];
    }
}
