<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateTwilioRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class TwilioVerifyTest extends TestCase
{
    private const TOKEN = 'test-auth-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.twilio.token' => self::TOKEN, 'services.twilio.secondary_token' => null]);
    }

    public function test_a_correctly_signed_post_passes_in_enforce_mode(): void
    {
        config(['services.twilio.verify' => 'enforce']);
        $url = 'https://richbot9000.com/api/conversation-path-call/continue/abc?x=1';
        $post = ['CallSid' => 'CA1', 'Digits' => '2', 'From' => '+15550001111'];
        $request = $this->request('POST', $url, $post, (new RequestValidator(self::TOKEN))->computeSignature($url, $post));

        $this->assertSame('passed', $this->check($request));
    }

    public function test_a_forged_request_is_logged_in_log_mode_and_blocked_in_enforce_mode(): void
    {
        $url = 'https://richbot9000.com/api/voice/incoming';
        $forged = $this->request('POST', $url, ['CallSid' => 'CA2'], 'not-a-real-signature');
        $unsigned = $this->request('POST', $url, ['CallSid' => 'CA3'], null);

        config(['services.twilio.verify' => 'log']);
        $this->assertSame('passed', $this->check($forged));
        $this->assertSame('passed', $this->check($unsigned));

        config(['services.twilio.verify' => 'enforce']);
        $this->assertSame('blocked', $this->check($forged));
        $this->assertSame('blocked', $this->check($unsigned));

        config(['services.twilio.verify' => 'off']);
        $this->assertSame('passed', $this->check($forged));
    }

    public function test_get_requests_are_signed_over_the_url_only(): void
    {
        config(['services.twilio.verify' => 'enforce']);
        $url = 'https://richbot9000.com/api/conversation-path-call/start/17?From=%2B15550001111&CallSid=CA4';
        $request = $this->request('GET', $url, [], (new RequestValidator(self::TOKEN))->computeSignature($url, []));

        $this->assertSame('passed', $this->check($request));
    }

    public function test_the_secondary_token_works_during_a_rotation(): void
    {
        config(['services.twilio.verify' => 'enforce', 'services.twilio.secondary_token' => 'new-token']);
        $url = 'https://richbot9000.com/api/voice/incoming';
        $post = ['CallSid' => 'CA5'];
        $request = $this->request('POST', $url, $post, (new RequestValidator('new-token'))->computeSignature($url, $post));

        $this->assertSame('passed', $this->check($request));
    }

    public function test_the_raw_body_is_checked_even_after_strings_are_trimmed(): void
    {
        config(['services.twilio.verify' => 'enforce']);
        $url = 'https://richbot9000.com/api/conversation-path-call/continue/abc';
        $post = ['CallSid' => 'CA7', 'SpeechResult' => 'yes please '];
        $signature = (new RequestValidator(self::TOKEN))->computeSignature($url, $post);
        $request = Request::create($url, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($post));
        $request->request->replace(['CallSid' => 'CA7', 'SpeechResult' => 'yes please']); // what TrimStrings leaves
        $request->headers->set('X-Twilio-Signature', $signature);

        $this->assertSame('passed', $this->check($request));
    }

    public function test_a_failure_logs_the_url_and_which_variant_would_pass(): void
    {
        config(['services.twilio.verify' => 'log', 'services.twilio.sid' => 'ACmain']);
        $signedUrl = 'http://richbot9000.com/api/conversation-path-call/start/3';
        $post = ['CallSid' => 'CA6', 'AccountSid' => 'ACsub0000000000000000000000001234'];
        $signature = (new RequestValidator(self::TOKEN))->computeSignature($signedUrl, $post);
        $request = $this->request('POST', 'https://richbot9000.com/api/conversation-path-call/start/3', $post, $signature);

        $logged = null;
        Log::listen(function ($event) use (&$logged) {
            if ($event->message === '[TwilioVerify] Signature failed') {
                $logged = $event->context;
            }
        });

        $this->assertSame('passed', $this->check($request));
        $this->assertSame('https://richbot9000.com/api/conversation-path-call/start/3', $logged['url']);
        $this->assertSame('other:ACsub0…1234', $logged['account']);
        $this->assertSame(['http'], $logged['would_pass_with']);
    }

    private function request(string $method, string $url, array $post, ?string $signature): Request
    {
        $request = Request::create($url, $method, $post);
        if ($signature !== null) {
            $request->headers->set('X-Twilio-Signature', $signature);
        }

        return $request;
    }

    private function check(Request $request): string
    {
        try {
            (new ValidateTwilioRequest())->handle($request, fn () => response('ok'));

            return 'passed';
        } catch (HttpException $e) {
            return $e->getStatusCode() === 403 ? 'blocked' : 'error';
        }
    }
}
