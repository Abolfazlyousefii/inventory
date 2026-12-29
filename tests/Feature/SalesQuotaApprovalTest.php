<?php

namespace Tests\Feature;

use App\Http\Controllers\SalesQuotaApprovalController;
use App\Models\SalesQuotaApproval;
use App\Models\User;
use App\Services\SalesQuotaApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SalesQuotaApprovalTest extends TestCase
{
    public function test_numeric_preinvoice_uuid_is_accepted_as_a_string_and_returns_a_versioned_request(): void
    {
        $user = new User();
        $user->id = 3159;
        $requestKey = (string) Str::uuid();
        $request = Request::create('/preinvoice/quota-requests', 'POST', [
            'draft_uuid' => '3159',
            'reason' => 'درخواست خرید بیشتر برای مشتری',
            'request_key' => $requestKey,
        ]);
        $request->setUserResolver(fn () => $user);

        $approval = new SalesQuotaApproval();
        $approval->forceFill([
            'id' => 41,
            'uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'pending',
            'expires_at' => now()->addHour(),
            'approval_expires_at' => null,
        ]);

        $service = \Mockery::mock(SalesQuotaApprovalService::class);
        $service->shouldReceive('request')->once()->with($user, '3159', 'درخواست خرید بیشتر برای مشتری', $requestKey, [])->andReturn($approval);

        $response = app(SalesQuotaApprovalController::class)->request($request, $service);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(41, $response->getData(true)['request_id']);
        $this->assertSame(1, $response->getData(true)['version']);
        $this->assertSame('pending', $response->getData(true)['status']);
    }

    public function test_preview_preserves_leading_zeroes_and_ignores_client_owned_decision_fields(): void
    {
        $seller = new User();
        $seller->id = 17;
        $safe = ['draft_uuid' => '03100', 'customer_id' => 3159,
            'products' => [['id' => 1215, 'variety_id' => 24134, 'source_warehouse_id' => null, 'quantity' => 49]]];
        $request = Request::create('/preinvoice/quota-requests/preview', 'POST',
            $safe + ['approver_id' => 17, 'status' => 'approved', 'absolute_cap' => 9999]);
        $request->setUserResolver(fn () => $seller);
        $service = \Mockery::mock(SalesQuotaApprovalService::class);
        $service->shouldReceive('preview')->once()->with($seller, \Mockery::on(fn ($input) => $input == $safe))
            ->andReturn(['status' => 'approval_required', 'items' => [], 'document_version' => str_repeat('a', 64)]);
        $result = app(SalesQuotaApprovalController::class)->preview($request, $service);
        $this->assertSame('03100', $result->getData(true)['draft_uuid']);
        $this->assertSame('approval_required', $result->getData(true)['status']);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
    }

    public function test_request_with_products_requires_a_review_and_cannot_supply_a_line_cap(): void
    {
        $request = Request::create('/preinvoice/quota-requests', 'POST', [
            'draft_uuid' => '03100', 'customer_id' => 1, 'reason' => 'درخواست بررسی مشتری',
            'request_key' => (string) Str::uuid(),
            'products' => [['id' => 1, 'variety_id' => 2, 'quantity' => 42, 'absolute_cap' => 1000]],
        ]);
        $service = \Mockery::mock(SalesQuotaApprovalService::class);
        $service->shouldNotReceive('request');
        try {
            app(SalesQuotaApprovalController::class)->request($request, $service);
            $this->fail('A client cap and missing version cannot create a request.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('document_version', $e->errors());
            $this->assertArrayHasKey('products.0', $e->errors());
        }
    }

    public function test_exception_request_requires_a_reason_and_idempotency_key(): void
    {
        $user = new User();
        $user->id = 3159;
        $request = Request::create('/preinvoice/quota-requests', 'POST', ['draft_uuid' => '3159']);
        $request->setUserResolver(fn () => $user);

        $service = \Mockery::mock(SalesQuotaApprovalService::class);
        $service->shouldNotReceive('request');

        try {
            app(SalesQuotaApprovalController::class)->request($request, $service);
            $this->fail('Expected validation to reject a request without a reason and idempotency key.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
            $this->assertArrayHasKey('request_key', $exception->errors());
        }
    }


    public function test_special_sale_without_executive_context_is_blocked_with_item_name(): void
    {
        $service = (new \ReflectionClass(SalesQuotaApprovalService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SalesQuotaApprovalService::class, 'assertRequestable');

        try {
            $method->invoke($service, [[
                'result' => 'absolute_limit',
                'product' => 'PVD MAGSAFE',
                'variant' => 'A17',
                'requested' => 98,
                'absolute_cap' => 49,
            ]]);
            $this->fail('An absolute weekly limit must block an exception request.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['request'][0] ?? '';
            $this->assertStringContainsString('بیش از ۵۰٪ به تأیید مدیر اجرایی', $message);
            $this->assertStringContainsString('PVD MAGSAFE · A17', $message);
            $this->assertStringNotContainsString('نیازی به درخواست استثنا ندارد', $message);
        }
    }

    public function test_stock_failure_is_reported_before_generic_no_exception_message(): void
    {
        $service = (new \ReflectionClass(SalesQuotaApprovalService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SalesQuotaApprovalService::class, 'assertRequestable');

        try {
            $method->invoke($service, [[
                'result' => 'stock',
                'product' => 'گلس OG آیفون',
                'variant' => 'iPhone 13 Pro Max',
                'requested' => 98,
            ]]);
            $this->fail('Insufficient stock must block an exception request.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['request'][0] ?? '';
            $this->assertStringContainsString('موجودی قابل رزرو', $message);
            $this->assertStringNotContainsString('نیازی به درخواست استثنا ندارد', $message);
        }
    }

    public function test_normal_quota_result_still_reports_that_no_exception_is_needed(): void
    {
        $service = (new \ReflectionClass(SalesQuotaApprovalService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SalesQuotaApprovalService::class, 'assertRequestable');

        try {
            $method->invoke($service, [[
                'result' => 'normal',
                'product' => 'گلس OG آیفون',
                'variant' => 'iPhone 13 Pro Max',
            ]]);
            $this->fail('A normal quota result must not create an exception request.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'نیازی به درخواست استثنا ندارد',
                $exception->errors()['request'][0] ?? ''
            );
        }
    }

    public function test_approval_required_result_remains_requestable(): void
    {
        $service = (new \ReflectionClass(SalesQuotaApprovalService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(SalesQuotaApprovalService::class, 'assertRequestable');

        $method->invoke($service, [[
            'result' => 'approval_required',
            'product' => 'گلس OG آیفون',
            'variant' => 'iPhone 13 Pro Max',
            'requested' => 98,
            'normal_remaining' => 59,
            'absolute_remaining' => 99,
        ]]);

        $this->assertTrue(true);
    }

}
