<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Personnel\PersonnelDates;
use App\Support\MessengerAccess;
use App\Support\PhoneNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $canManageProfilePhoto = MessengerAccess::allowsProfile($user);
        return response()->view('profile.edit', [
            'user' => $user,
            'canManageProfilePhoto' => $canManageProfilePhoto,
            'profilePhoto' => $canManageProfilePhoto ? $user->messengerProfile()->first() : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $fields = [];
        if (array_key_exists('contact_phone', $validated)) {
            $phone = $validated['contact_phone'];
            $fields['profile_contact_phone'] = $phone === PhoneNormalizer::normalize((string) $user->phone) ? null : $phone;
        }
        if (array_key_exists('national_code', $validated)) {
            $fields['profile_national_code'] = $validated['national_code'];
        }
        if (array_key_exists('birth_date', $validated)) {
            $birthDate = $validated['birth_date'] ? PersonnelDates::parse($validated['birth_date'], 'birth_date') : null;
            if ($birthDate?->isFuture()) {
                throw ValidationException::withMessages(['birth_date' => 'تاریخ تولد نمی‌تواند در آینده باشد.']);
            }
            $fields['profile_birth_date'] = $birthDate;
        }
        $user->forceFill($fields)->save();

        return redirect()->route('profile.edit')->with('success', 'مشخصات شخصی ذخیره شد.');
    }
}
