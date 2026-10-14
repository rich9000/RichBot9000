<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\Twilio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SmsVerificationController extends Controller
{
    public function requestSmsVerificationToken(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $token = (string) random_int(100000, 999999);
        $user->phone_verification_token = $token;
        $user->save();

        Cache::put('sms_verification_'.$user->id, $token, 10 * 60);

        try {
            $sms = new Twilio();
            $sms->sendTwilioText('RichBot9000 secret sms code: '.$token, $user->phone_number);
            $status = 'SMS sent successfully.';
        } catch (\Exception $e) {
            Log::warning('Failed to send verification SMS: '.$e->getMessage());
            $status = 'SMS delivery failed.';
        }

        return response()->json([
            'message' => $status,
        ]);
    }

    public function verifySmsToken(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string', 'size:6'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $cache_key = 'sms_verification_'.$user->id;
        $storedToken = intval(Cache::get($cache_key));
        $token = intval($request->token);

        if (!$storedToken || $storedToken !== $token) {
            return response()->json(['error' => 'Invalid or expired token'], 422);
        }

        $user->phone_verified_at = now();
        $user->phone_verification_token = null;
        $user->save();

        Cache::forget($cache_key);

        return response()->json(['message' => 'Phone number verified successfully', 'user' => $user]);
    }
}
