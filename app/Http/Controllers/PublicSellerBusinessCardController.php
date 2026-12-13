<?php

namespace App\Http\Controllers;

use App\Models\SellerBusinessCard;
use App\Models\SellerBusinessCardLead;
use App\Rules\IranianMobile;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublicSellerBusinessCardController extends Controller
{
    public function show(Request $request, string $card)
    {
        $card = $this->publishedCard($card);
        $seller = $card->user;
        $publishedPhone = $card->publishedPhone($seller);
        $requestKey = old('request_key');
        $requestKey = is_string($requestKey) && Str::isUuid($requestKey) ? $requestKey : (string) Str::uuid();
        $submitted = $request->session()->get('seller_card_submitted') === $card->public_key;

        return response()->view('seller-card.public', compact('card', 'seller', 'publishedPhone', 'requestKey', 'submitted'), 200, $this->headers());
    }

    public function store(Request $request, string $card)
    {
        $this->publishedCard($card);
        $mobile = $request->input('mobile');
        if (is_string($mobile) && mb_strlen($mobile) <= 24 && preg_match('/^[+\p{Nd}\s()\-]+$/u', $mobile)) {
            $request->merge(['mobile' => PhoneNormalizer::normalize($mobile)]);
        }

        $validator = Validator::make($request->all(), [
            'request_key' => ['required', 'uuid'],
            'name' => ['required', 'string', 'min:2', 'max:70'],
            'mobile' => ['required', new IranianMobile],
            'shop' => ['nullable', 'string', 'max:70'],
            'city' => ['nullable', 'string', 'max:40'],
            'topic' => ['required', Rule::in(array_keys(SellerBusinessCardLead::TOPICS))],
        ], [
            'name.required' => 'نام و نام خانوادگی را وارد کنید.',
            'name.min' => 'نام کامل را وارد کنید.',
            'name.max' => 'نام می‌تواند حداکثر ۷۰ نویسه باشد.',
            'mobile.required' => 'شماره همراه را وارد کنید.',
            'shop.max' => 'نام فروشگاه می‌تواند حداکثر ۷۰ نویسه باشد.',
            'city.max' => 'نام شهر می‌تواند حداکثر ۴۰ نویسه باشد.',
            'topic.required' => 'موضوع درخواست را انتخاب کنید.',
            'topic.in' => 'یکی از موضوع‌های فرم را انتخاب کنید.',
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('seller-card.public.show', $card));
        }
        $data = $validator->validated();

        DB::transaction(function () use ($card, $data) {
            $publishedCard = $this->publishedCard($card, lock: true);
            $publishedCard->leads()->createOrFirst(['request_key' => $data['request_key']], $data);
        }, 3);

        return redirect()->route('seller-card.public.show', $card)
            ->with('seller_card_submitted', $card);
    }

    public function contact(string $card)
    {
        $card = $this->publishedCard($card);
        $publishedPhone = $card->publishedPhone($card->user);
        abort_if($publishedPhone === null, 404);

        $name = str_replace(['\\', "\r", "\n", ',', ';'], ['\\\\', '', ' ', '\\,', '\\;'], $card->user->name);
        $phone = '+98'.substr($publishedPhone, 1);
        $vcard = implode("\r\n", [
            'BEGIN:VCARD', 'VERSION:3.0', 'N:'.$name.';;;;', 'FN:'.$name,
            'ORG:آریا گستر', 'TEL;TYPE=WORK,VOICE:'.$phone, 'END:VCARD', '',
        ]);

        return response($vcard, 200, $this->headers() + [
            'Content-Type' => 'text/vcard; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ariya-sales-contact.vcf"',
        ]);
    }

    private function publishedCard(string $key, bool $lock = false): SellerBusinessCard
    {
        return SellerBusinessCard::query()->where('public_key', $key)->where('is_published', true)
            ->whereHas('user', fn ($query) => $query->activeSellers())
            ->with('user:id,name,phone,profile_contact_phone')->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];
    }
}
