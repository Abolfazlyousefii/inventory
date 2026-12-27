<?php

namespace Tests\Feature;

use App\Contracts\SmsDriver;
use App\Exceptions\SalesQuotaOtpConfigurationException;
use App\Exceptions\SmsDeliveryException;
use App\Models\User;
use App\Services\SalesQuotaAccess;
use App\Services\SalesQuotaOtpMessenger;
use App\Services\SalesQuotaApprovalService;
use App\Services\Sms\Drivers\LogDriver;
use App\Services\Sms\SmsManager;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesQuotaOtpMessengerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.melipayamak.body_id' => '101',
            'sales-approval.sms_pattern' => '102',
            'sales-quota.request_pattern' => '103',
            'sales-quota.result_pattern' => '104',
        ]);
    }

    public function test_preflight_refuses_duplicate_template_ids_without_a_provider_call(): void
    {
        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('driver')->andReturn($this->fakeDriver());
        $sms->shouldNotReceive('sendPattern');
        $messenger = new SalesQuotaOtpMessenger($sms, new SalesQuotaAccess());

        foreach (['0', '101', '000102', '103', '104', '000104', '123456789012345678901234567890'] as $pattern) {
            config(['sales-quota.otp_pattern' => $pattern]);
            try {
                $messenger->assertConfigured();
                $this->fail('A dedicated positive template ID is required.');
            } catch (SalesQuotaOtpConfigurationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_preflight_accepts_a_configured_provider_token_without_a_sender_number(): void
    {
        config([
            'sms.default' => 'melipayamak', 'sales-quota.otp_pattern' => '12345',
            'services.melipayamak.token' => 'fake-token', 'services.melipayamak.from' => null,
            'services.melipayamak.username' => null, 'services.melipayamak.password' => null,
        ]);
        Http::fake();
        app(SalesQuotaOtpMessenger::class)->assertConfigured();
        Http::assertNothingSent();
        config(['services.melipayamak.token' => null]);
        $this->expectException(SalesQuotaOtpConfigurationException::class);
        app(SalesQuotaOtpMessenger::class)->assertConfigured();
    }

    public static function deliveryFailures(): array
    {
        return [
            'invalid console key' => [400, ['status' => 'کلید کنسول معتبر نیست'], 'credentials'],
            'wrong argument count' => [400, ['status' => 'تعداد متغیرها صحیح نیست'], 'parameters'],
            'unapproved pattern' => [400, ['status' => 'کد متن صحیح نیست یا تایید نشده است'], 'pattern'],
            'access denied' => [403, ['status' => 'private-response'], 'access'],
            'insufficient credit' => [400, ['status' => 'اعتبار کافی نیست'], 'credit'],
            'unknown error' => [400, ['status' => 'private-response'], 'rejected'],
            'zero receipt' => [200, ['recId' => 0], 'missing_receipt'],
            'provider unavailable' => [503, ['status' => 'private-response'], 'service'],
            'rate limited' => [429, ['status' => 'private-response'], 'rate_limit'],
            'HTML instead of JSON' => [200, '<html>private-response</html>', 'unexpected_response'],
            'legacy pattern' => [200, ['RetStatus' => 1, 'Value' => '-4', 'StrRetStatus' => 'private-response'], 'pattern', true],
            'legacy arguments' => [200, ['RetStatus' => 1, 'Value' => '-5', 'StrRetStatus' => 'private-response'], 'parameters', true],
        ];
    }

    #[DataProvider('deliveryFailures')]
    public function test_provider_failure_is_classified_without_disclosing_sms_data(
        int $status, array|string $body, string $reason, bool $legacy = false
    ): void {
        config([
            'sms.default' => 'melipayamak', 'sales-quota.otp_pattern' => '12345',
            'services.melipayamak.token' => $legacy ? " \t " : '  private-token  ',
            'services.melipayamak.username' => 'private-user',
            'services.melipayamak.password' => 'private-password',
        ]);
        Http::fake(['*' => Http::response($body, $status)]);

        try {
            app(SalesQuotaOtpMessenger::class)->send(new User(['phone' => '09000000001']), '03101', '123456');
            $this->fail('A failed delivery cannot activate an OTP.');
        } catch (SmsDeliveryException $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame($status, $error->httpStatus);
            $responseText = is_array($body) ? ($body['status'] ?? 'private-response') : 'private-response';
            foreach ([$responseText, 'private-token', 'private-user', 'private-password', '09000000001', '03101', '123456'] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, $error->getMessage());
            }
        }

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $legacy
            ? $request->url() === 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber' && $request['text'] === '03101;123456'
            : $request->url() === 'https://console.melipayamak.com/api/send/shared/private-token' && $request['args'] === ['03101', '123456']);
    }

    public function test_connection_failure_never_reports_a_token_bearing_url_or_sends_again(): void
    {
        config(['sms.default' => 'melipayamak', 'sales-quota.otp_pattern' => '12345',
            'services.melipayamak.token' => 'private-token']);
        $calls = 0;
        Http::fake(function ($request) use (&$calls) {
            ++$calls;
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 60: certificate failure for '.$request->url());
        });
        try {
            app(SalesQuotaOtpMessenger::class)->send(new User(['phone' => '09000000001']), '03101', '123456');
            $this->fail('A failed certificate check cannot activate the code.');
        } catch (SmsDeliveryException $error) {
            $this->assertSame('tls', $error->reason);
            $this->assertNull($error->httpStatus);
            $this->assertStringNotContainsString('private-token', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        $this->assertSame(1, $calls);
    }

    public static function unconfirmedReceipts(): array
    {
        return [
            'no receipt' => [['status' => 'unknown'], 'missing_receipt', 'absent', null],
            'text alone cannot confirm sending' => [['status' => 'عملیات موفق'], 'receipt_format', 'absent', null, 'success_without_receipt'],
            'inactive service' => [['result' => ['message' => 'سرویس غیرفعال است']], 'missing_receipt', 'absent', null, 'inactive'],
            'long status and error codes are private' => [['status' => '09000000001', 'errorCode' => '123456'], 'missing_receipt', 'absent', null],
            'negative receipt is not a legacy error code' => [['recId' => '-4'], 'missing_receipt', 'negative', -4],
            'zero with nested error' => [['recId' => 0, 'Error' => ['Message' => 'موجودی کافی نیست']], 'credit', 'zero', null],
            'blank' => [['recId' => '  '], 'missing_receipt', 'blank', null],
            'null with status' => [['recId' => null, 'Status' => 'آی‌پی مجاز نیست'], 'access', 'null', null, 'restricted'],
            'different key' => [['RecID' => '8888888'], 'receipt_format', 'other_case', null],
            'nested receipt' => [['data' => ['recId' => '8888888']], 'receipt_format', 'nested', null],
            'list' => [['recId' => [8888888]], 'receipt_format', 'array', null],
            'unrecognized receipt' => [['recId' => 'sensitive'], 'missing_receipt', 'invalid', null],
            'blocked content' => [['error' => 'کلمات غیرمجاز در متن'], 'content', 'absent', null],
            'provider limit' => [['status' => 'تعداد ارسال بیش از حد مجاز است'], 'rate_limit', 'absent', null],
            'error field' => [['Errors' => ['$.args[1]' => ['bad']]], 'parameters', 'absent', null],
        ];
    }

    #[DataProvider('unconfirmedReceipts')]
    public function test_shared_http_200_without_a_receipt_is_diagnosed_without_retrying(
        array $payload, string $reason, string $receipt, ?int $negativeCode, ?string $hint = null
    ): void {
        config(['sms.default' => 'melipayamak', 'services.melipayamak.token' => 'private-token',
            'sales-quota.otp_pattern' => '12345']);
        Http::fake(['*' => Http::response($payload + [
            'debug' => 'private-token', 'private-key' => '09000000001', 'code' => '123456',
        ], 200)]);
        try {
            app(SalesQuotaOtpMessenger::class)->send(new User(['phone' => '09000000001']), '03101', '123456');
            $this->fail('A missing or misplaced receipt cannot activate a code.');
        } catch (SmsDeliveryException $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame(200, $error->httpStatus);
            $this->assertSame($receipt, $error->diagnostic['receipt']);
            $this->assertSame('console_shared', $error->diagnostic['api']);
            $this->assertSame(12345, $error->diagnostic['pattern_id']);
            $this->assertSame($hint, $error->diagnostic['hint'] ?? null);
            $this->assertSame($negativeCode, $error->diagnostic['negative_rec_id'] ?? null);
            $serialized = json_encode($error->diagnostic, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            foreach (['private', '09000000001', '03101', '123456', '8888888', 'sensitive', 'unknown', 'کلمات'] as $value) {
                $this->assertStringNotContainsString($value, $serialized);
            }
        }
        Http::assertSentCount(1);
    }

    public function test_otp_is_rejected_when_the_sms_driver_is_log(): void
    {
        config(['sales-quota.otp_pattern' => '12345']);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('driver')->once()->andReturn(new LogDriver());

        $messenger = new SalesQuotaOtpMessenger($sms, new SalesQuotaAccess());
        $manager = new User(['phone' => '09910724294']);

        $this->expectException(SalesQuotaOtpConfigurationException::class);
        $messenger->send($manager, '03101', '123456');
    }

    public function test_otp_requires_a_dedicated_numeric_melipayamak_pattern_id(): void
    {
        config(['sales-quota.otp_pattern' => '']);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('driver')->once()->andReturn($this->fakeDriver());

        $messenger = new SalesQuotaOtpMessenger($sms, new SalesQuotaAccess());
        $manager = new User(['phone' => '09910724294']);

        $this->expectException(SalesQuotaOtpConfigurationException::class);
        $messenger->send($manager, '03101', '123456');
    }

    public function test_otp_pattern_receives_preinvoice_number_then_six_digit_code(): void
    {
        config(['sales-quota.otp_pattern' => '12345']);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('driver')->once()->andReturn($this->fakeDriver());
        $sms->shouldReceive('sendPattern')
            ->once()
            ->with('09910724294', '12345', ['03101', '123456']);

        $messenger = new SalesQuotaOtpMessenger($sms, new SalesQuotaAccess());
        $messenger->send(new User(['phone' => '09910724294']), '03101', '123456');

        $this->assertTrue(true);
    }


    public function test_otp_rejects_a_non_numeric_pattern_identifier(): void
    {
        config(['sales-quota.otp_pattern' => 'pattern-name']);

        $sms = Mockery::mock(SmsManager::class);
        $sms->shouldReceive('driver')->once()->andReturn($this->fakeDriver());

        $messenger = new SalesQuotaOtpMessenger($sms, new SalesQuotaAccess());

        $this->expectException(SalesQuotaOtpConfigurationException::class);
        $messenger->send(new User(['phone' => '09910724294']), '03101', '123456');
    }


    public function test_otp_hash_uses_the_dedicated_sales_quota_override_purpose(): void
    {
        config(['app.key' => 'local-test-app-key']);
        $service = (new \ReflectionClass(SalesQuotaApprovalService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SalesQuotaApprovalService::class, 'otpHash');

        $actual = $method->invoke($service, 'challenge-id', '123456');
        $expected = hash_hmac('sha256', 'challenge-id|123456', 'local-test-app-key|sales_quota_override|otp');

        $this->assertSame($expected, $actual);
    }

    private function fakeDriver(): SmsDriver
    {
        return new class implements SmsDriver {
            public function send(string $phone, string $message): void {}
            public function sendPattern(string $phone, string $pattern, array $parameters = []): void {}
        };
    }
}
