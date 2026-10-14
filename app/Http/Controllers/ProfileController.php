<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }




    public function sendVerificationEmail(Request $request): JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email already verified.'], 400);
        }

        $request->user()->sendEmailVerificationNotification();

        return response()->json(['message' => 'Verification email sent successfully.']);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $user->password = Hash::make($request->input('password'));
        $user->save();

        return response()->json(['message' => 'Password updated successfully.']);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $request->user();
        $user->name = $validated['name'];
        if (array_key_exists('phone_number', $validated)) {
            $phone = preg_replace('/\D+/', '', (string) $validated['phone_number']);
            if ($phone !== preg_replace('/\D+/', '', (string) $user->phone_number)) {
                $user->phone_verified_at = null;
            }
            $user->phone_number = $phone !== '' ? $phone : $validated['phone_number'];
        }
        $user->save();
        $user->load('roles');

        return response()->json(['message' => 'Profile updated.', 'user' => $user]);
    }

    public function updateNotificationPreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_notifications' => ['required'],
            'sms_notifications' => ['required'],
        ]);

        $user = $request->user();
        $email = filter_var($validated['email_notifications'], FILTER_VALIDATE_BOOLEAN);
        $sms = filter_var($validated['sms_notifications'], FILTER_VALIDATE_BOOLEAN);

        if (\Illuminate\Support\Facades\Schema::hasColumn($user->getTable(), 'email_notifications')) {
            $user->email_notifications = $email ? 'enabled' : 'disabled';
            $user->sms_notifications = $sms ? 'enabled' : 'disabled';
            $user->save();
        } else {
            cache()->put('notify_prefs_'.$user->id, [
                'email_notifications' => $email ? 'enabled' : 'disabled',
                'sms_notifications' => $sms ? 'enabled' : 'disabled',
            ], now()->addYears(5));
        }

        return response()->json([
            'message' => 'Notification preferences updated successfully!',
            'email_notifications' => $email ? 'enabled' : 'disabled',
            'sms_notifications' => $sms ? 'enabled' : 'disabled',
        ]);
    }



    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
