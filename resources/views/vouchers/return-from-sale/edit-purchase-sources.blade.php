@extends('layouts.app')

@section('content')
<div class="container-fluid" dir="rtl">
    <h1 class="h4">ویرایش برگشت از فروش <bdi>{{ $document->document_number }}</bdi></h1>
    <p>{{ $document->customer?->display_name }}</p>
    @foreach($errors->all() as $error)
        <div class="alert alert-danger">{{ $error }}</div>
    @endforeach
    <form method="post" action="{{ route('customer-purchase-returns.update', ['customer' => $document->customer_id, 'document' => $document]) }}">
        @csrf
        @method('PATCH')
        <input type="hidden" name="document_version" value="{{ \App\Support\InboundReviewVersion::token($document) }}">
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th>قلم</th><th>فاکتور مرجع</th><th>تعداد</th><th>وضعیت کالا</th><th>مقصد</th></tr></thead>
                <tbody>
                @foreach($document->items->where('return_quantity', '>', 0)->values() as $index => $item)
                    <tr>
                        <td>
                            {{ $item->product_name_snapshot }} · {{ $item->variant_name_snapshot }}
                            <input type="hidden" name="items[{{ $index }}][invoice_item_id]" value="{{ $item->invoice_item_id }}">
                        </td>
                        <td><bdi>{{ $item->invoiceItem?->invoice?->uuid ?? '—' }}</bdi></td>
                        <td><input class="form-control" aria-label="تعداد برگشت" name="items[{{ $index }}][quantity]" type="number" min="1" value="{{ old("items.$index.quantity", $item->return_quantity) }}" required></td>
                        <td><select class="form-select" aria-label="وضعیت کالا" name="items[{{ $index }}][condition]">
                            @foreach(\App\Models\SalesReturnDocumentItem::conditionLabels() as $value => $label)
                                <option value="{{ $value }}" @selected(old("items.$index.condition", $item->item_condition) === $value)>{{ $label }}</option>
                            @endforeach
                        </select></td>
                        <td><select class="form-select" aria-label="انبار مقصد" name="items[{{ $index }}][warehouse_id]">
                            @foreach($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" @selected((int) old("items.$index.warehouse_id", $item->destination_warehouse_id) === $warehouse->id)>{{ $warehouse->name }}</option>
                            @endforeach
                        </select></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @unless($document->isDraft())
            <label class="form-label w-100">دلیل ویرایش
                <textarea class="form-control" name="adjustment_reason" required>{{ old('adjustment_reason') }}</textarea>
            </label>
        @endunless
        <button class="btn btn-primary" type="submit">ذخیره تغییرات</button>
        <a class="btn btn-outline-secondary" href="{{ route('vouchers.return-from-sale.show', $document) }}">بازگشت</a>
    </form>
</div>
@endsection
