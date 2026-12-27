<?php

namespace App\Http\Controllers;

use App\Models\ShippingMethod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ShippingMethodController extends Controller
{
    public function index(): View
    {
        $shippingMethods = ShippingMethod::query()->orderBy('name')->paginate(50);

        return view('shipping-methods.index', compact('shippingMethods'));
    }

    private function validatedMethod(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0'],
            'dispatch_type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(ShippingMethod::DISPATCH_TYPES))],
        ]);
        $named = ShippingMethod::typeFromName($data['name']);
        if ($named && isset($data['dispatch_type']) && $data['dispatch_type'] !== $named) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'dispatch_type' => 'نوع کرایه با نام روش ارسال سازگار نیست. نام یا نوع کرایه را اصلاح کنید.',
            ]);
        }
        return $data;
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedMethod($request);

        ShippingMethod::create($data);

        return redirect()->route('shipping-methods.index')->with('success', 'روش ارسال با موفقیت ثبت شد.');
    }

    public function update(Request $request, ShippingMethod $shippingMethod): RedirectResponse
    {
        $data = $this->validatedMethod($request);

        $shippingMethod->update($data);

        return redirect()->route('shipping-methods.index')->with('success', 'روش ارسال بروزرسانی شد.');
    }

    public function destroy(ShippingMethod $shippingMethod): RedirectResponse
    {
        $shippingMethod->delete();

        return redirect()->route('shipping-methods.index')->with('success', 'روش ارسال حذف شد.');
    }
}
