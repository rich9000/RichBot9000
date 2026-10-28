<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Twilio\Security\RequestValidator;

/**
 * Checks the X-Twilio-Signature header on Twilio webhooks.
 *
 * Mode comes from services.twilio.verify (TWILIO_VERIFY):
 *   log     (default) never blocks; logs whether each request was signed correctly.
 *   enforce rejects requests with a missing or wrong signature (403).
 *   off     skips the check.
 * Run "log" on real traffic first. If genuine calls show "failed", the URL Laravel sees
 * differs from the one Twilio signed (proxy, scheme, host), so fix that before enforcing.
 */
class ValidateTwilioRequest
{
    public function handle(Request $request, Closure $next)
    {
        $mode = strtolower((string) config('services.twilio.verify', 'log'));
        if ($mode === 'off') {
            return $next($request);
        }

        $valid = $this->isValid($request);
        if (! $valid) {
            Log::warning('[TwilioVerify] Signature failed', [
                'mode' => $mode,
                'path' => $request->path(),
                'method' => $request->method(),
                'has_signature' => $request->hasHeader('X-Twilio-Signature'),
                'call_sid' => $request->input('CallSid'),
            ] + $this->diagnose($request));
            if ($mode === 'enforce') {
                abort(403, 'Invalid Twilio signature');
            }
        } else {
            Log::info('[TwilioVerify] Signature ok', ['path' => $request->path()]);
        }

        return $next($request);
    }

    public function isValid(Request $request): bool
    {
        return $this->matches($request, $this->signedUrl($request), $this->signedParams($request));
    }

    /**
     * The POST fields exactly as Twilio sent them. $request->post() has already been through
     * TrimStrings, which changes values with leading or trailing spaces (e.g. SpeechResult).
     */
    private function signedParams(Request $request): array
    {
        if (! $request->isMethod('post')) {
            return [];
        }
        $raw = [];
        parse_str((string) $request->getContent(), $raw);

        return $raw ?: $request->post();
    }

    /**
     * Form posts are signed over the URL plus the POST fields. GET requests are signed over the URL only.
     * Use the raw URL: fullUrl() re-sorts query parameters, but Twilio signs them in the order it sent.
     */
    private function signedUrl(Request $request): string
    {
        return $request->getSchemeAndHttpHost().$request->getRequestUri();
    }

    private function matches(Request $request, string $url, array $params): bool
    {
        $signature = (string) $request->header('X-Twilio-Signature', '');
        $tokens = array_filter([
            config('services.twilio.token'),
            config('services.twilio.secondary_token'),
        ]);
        if ($signature === '' || $tokens === []) {
            return false;
        }
        foreach ($tokens as $token) {
            if ((new RequestValidator($token))->validate($signature, $url, $params)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Facts for a failed check, to find why genuine Twilio requests fail. Logs no values beyond the URL.
     * "would_pass_with" names any other scheme or host that validates. If it is empty and the account
     * is "main", Twilio signed with a different auth token than services.twilio.token.
     */
    private function diagnose(Request $request): array
    {
        $params = $this->signedParams($request);
        $accountSid = (string) ($params['AccountSid'] ?? $request->input('AccountSid', ''));
        $mainSid = (string) config('services.twilio.sid');

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: $request->getHost();
        $bareHost = preg_replace('/^www\./', '', $request->getHost());
        $uri = $request->getRequestUri();
        $urls = [
            'https' => 'https://'.$request->getHttpHost().$uri,
            'http' => 'http://'.$request->getHttpHost().$uri,
            'app_url_host' => 'https://'.$appHost.$uri,
            'www' => 'https://www.'.$bareHost.$uri,
            'no_www' => 'https://'.$bareHost.$uri,
        ];

        $passes = [];
        foreach (array_unique($urls) as $name => $candidate) {
            if ($this->matches($request, $candidate, $params)) {
                $passes[] = $name;
            }
        }

        return [
            'url' => $this->signedUrl($request),
            'account' => $accountSid === '' ? 'none' : ($accountSid === $mainSid ? 'main' : 'other:'.substr($accountSid, 0, 6).'…'.substr($accountSid, -4)),
            'param_count' => count($params),
            'would_pass_with' => $passes,
        ];
    }
}
