<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\AdminCaller;
use Illuminate\Http\Request;

class AdminCallbackController extends Controller
{
    /**
     * Twilio webhook when the admin picks up the callback.
     * Guarded by a one-time token in the URL and the CallSid we placed.
     */
    public function answer(Request $request, string $conversationId, AdminCaller $caller)
    {
        $twiml = $caller->answer(
            Conversation::find($conversationId),
            (string) $request->query('token', ''),
            $request->only(['CallSid', 'From', 'To', 'Direction'])
        );

        return response($twiml, 200)->header('Content-Type', 'text/xml');
    }
}
