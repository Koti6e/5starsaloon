<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppInvoiceJob;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Models\WhatsAppInvoiceNotification;
use App\Services\InvoiceAccessLinkService;
use App\Services\MSG91PhoneNumber;
use App\Services\MSG91WhatsAppInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Tests\TestCase;

class MSG91InvoiceDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'app.url' => 'https://5star.sushako.in',
            'services.whatsapp.billing_provider' => 'msg91',
            'services.msg91.auth_key' => 'test-auth-key',
            'services.msg91.integrated_number' => '918072617168',
            'services.msg91.invoice_template' => 'salon_billing_booking',
            'services.msg91.invoice_template_id' => 'test-template-id',
            'services.msg91.invoice_language' => 'en',
            'services.msg91.invoice_namespace' => 'test-namespace',
            'services.msg91.invoice_url_prefix' => 'https://5star.sushako.in/invoices/',
            'services.msg91.endpoint' => 'https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/',
            'services.msg91.invoice_url_button_approved' => true,
        ]);
        Storage::fake('local');
    }

    public function test_existing_invoice_token_generates_one_stable_url_and_matches_the_bill_display(): void
    {
        $bill = $this->bill();
        $links = app(InvoiceAccessLinkService::class);

        $url = $links->issueOrRetrieve($bill);
        $this->assertSame($url, $links->issueOrRetrieve($bill->fresh()));
        $this->assertSame($url, $links->urlForExisting($bill->fresh()));
        $this->assertMatchesRegularExpression('#^https://5star\.sushako\.in/invoices/[a-f0-9]{64}$#', $url);
        $this->assertSame(substr($url, strlen(config('services.msg91.invoice_url_prefix'))), $links->urlButtonValue($url));
        $this->assertNotSame($bill->invoice_public_token, basename($url));
        $this->assertNotSame(basename($url), $bill->fresh()->invoice_access_token_hash);
    }

    public function test_completed_billing_saves_pdf_and_queues_one_notification_after_commit(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $service = $this->service();

        $response = $this->actingAs($staff)->post(route('staff.billing.store'), [
            'customer_mobile' => '9876543210',
            'customer_name' => 'A Customer',
            'whatsapp_invoice_opt_in' => 1,
            'items' => [['service_id' => $service->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'idempotency_key' => 'msg91-after-commit',
        ]);
        $response->assertRedirect()->assertSessionHasNoErrors();

        $bill = Bill::query()->where('idempotency_key', 'msg91-after-commit')->firstOrFail();
        $this->assertSame('paid', $bill->payment_status);
        $this->assertNotNull($bill->invoice_pdf_path);
        $this->assertTrue(Storage::disk('local')->exists($bill->invoice_pdf_path));
        $this->assertDatabaseHas('whatsapp_invoice_notifications', [
            'bill_id' => $bill->id,
            'idempotency_key' => 'automatic:invoice:'.$bill->id,
            'status' => 'queued',
        ]);
        Queue::assertPushed(SendWhatsAppInvoiceJob::class, 1);

        $invoiceUrl = app(InvoiceAccessLinkService::class)->urlForExisting($bill->fresh());
        $this->assertNotNull($invoiceUrl);
        $this->actingAs($staff)->get(route('staff.billing.success', $bill))->assertOk()->assertSee($invoiceUrl);
    }

    public function test_pdf_failure_prevents_whatsapp_notification(): void
    {
        Queue::fake();
        Pdf::shouldReceive('loadView')->once()->andThrow(new \RuntimeException('PDF generation failed'));
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $service = $this->service();

        $response = $this->actingAs($staff)->post(route('staff.billing.store'), [
            'customer_mobile' => '9876543210', 'customer_name' => 'A Customer', 'whatsapp_invoice_opt_in' => 1,
            'items' => [['service_id' => $service->id, 'quantity' => 1]], 'payment_method' => 'cash', 'idempotency_key' => 'pdf-fails',
        ]);
        $response->assertRedirect()->assertSessionHasNoErrors();
        $bill = Bill::query()->where('idempotency_key', 'pdf-fails')->firstOrFail();
        $this->assertSame('failed', $bill->whatsapp_invoice_status);
        $this->assertDatabaseCount('whatsapp_invoice_notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_customer_opt_out_prevents_automatic_notification(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $service = $this->service();
        $this->actingAs($staff)->post(route('staff.billing.store'), [
            'customer_mobile' => '9876543210', 'customer_name' => 'A Customer',
            'items' => [['service_id' => $service->id, 'quantity' => 1]], 'payment_method' => 'cash', 'idempotency_key' => 'opt-out',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $bill = Bill::query()->where('idempotency_key', 'opt-out')->firstOrFail();
        $this->assertSame('skipped', $bill->whatsapp_invoice_status);
        $this->assertDatabaseCount('whatsapp_invoice_notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_manual_resend_is_admin_only_and_creates_audited_separate_notification(): void
    {
        Queue::fake();
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $this->notification($bill)->forceFill(['status' => 'failed', 'failure_reason' => 'Previous submission rejected.'])->save();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'must_change_password' => false]);

        $this->actingAs($admin)->post(route('admin.billing.whatsapp.resend', $bill), [
            'confirm_resend' => '1', 'reason' => 'Owner requested resend',
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertDatabaseCount('whatsapp_invoice_notifications', 2);
        $resend = WhatsAppInvoiceNotification::query()->where('action_type', 'manual_resend')->firstOrFail();
        $this->assertSame($admin->id, $resend->initiated_by);
        $this->assertDatabaseHas('whatsapp_invoice_notification_events', ['notification_id' => $resend->id, 'event' => 'manual_resend_queued']);
        Queue::assertPushed(SendWhatsAppInvoiceJob::class, 1);
    }

    public function test_msg91_template_has_the_same_invoice_destination_in_its_url_button(): void
    {
        Http::fake(['api.msg91.com/*' => Http::response(['status' => 'success', 'hasError' => false, 'request_id' => 'request-1'], 200)]);
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);

        $this->assertTrue(app(MSG91WhatsAppInvoiceService::class)->send($notification, $url));
        $notification->refresh();
        $this->assertSame('accepted', $notification->status);
        $this->assertSame('request-1', $notification->provider_request_id);
        Http::assertSent(function ($request) use ($url): bool {
            $data = $request->data();
            $dynamicValue = data_get($data, 'payload.template.to_and_components.0.components.button_1.value');
            return $request->hasHeader('authkey', 'test-auth-key')
                && data_get($data, 'integrated_number') === '918072617168'
                && data_get($data, 'payload.template.name') === 'salon_billing_booking'
                && data_get($data, 'payload.template.namespace') === '9e4f0796_3b7e_48fb_82a7_fea43b258eac'
                && data_get($data, 'payload.template.to_and_components.0.components.body_1.value') === 'A Customer'
                && data_get($data, 'payload.template.to_and_components.0.components.body_2.value') === 'INV-TEST-1'
                && filled(data_get($data, 'payload.template.to_and_components.0.components.body_3.value'))
                && data_get($data, 'payload.template.to_and_components.0.components.body_4.value') === '125.00'
                && data_get($data, 'payload.template.to_and_components.0.components.body_5.value') === 'Paid'
                && data_get($data, 'payload.template.to_and_components.0.to.0') === '919876543210'
                && data_get($data, 'payload.template.to_and_components.0.components.button_1.subtype') === 'url'
                && config('services.msg91.invoice_url_prefix').$dynamicValue === $url;
        });
    }

    public function test_unapproved_template_url_component_blocks_submission(): void
    {
        Http::fake();
        config(['services.msg91.invoice_url_button_approved' => false]);
        $bill = $this->bill();
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);

        $this->assertFalse(app(MSG91WhatsAppInvoiceService::class)->send($notification, $url));
        $this->assertSame('failed', $notification->fresh()->status);
        $this->assertStringContainsString('not been approved', $notification->fresh()->failure_reason);
        Http::assertNothingSent();
    }

    public function test_two_invoices_are_sent_only_to_their_own_customers_with_their_own_links(): void
    {
        Http::fake(['api.msg91.com/*' => Http::sequence()
            ->push(['status' => 'success', 'hasError' => false, 'request_id' => 'invoice-a-ref'], 200)
            ->push(['status' => 'success', 'hasError' => false, 'request_id' => 'invoice-b-ref'], 200)]);

        $first = $this->bill('9876543210', 'INV-A');
        $second = $this->bill('9123456789', 'INV-B');
        Storage::disk('local')->put($first->invoice_pdf_path, '%PDF-1.7 A');
        Storage::disk('local')->put($second->invoice_pdf_path, '%PDF-1.7 B');
        $firstUrl = app(InvoiceAccessLinkService::class)->issueOrRetrieve($first);
        $secondUrl = app(InvoiceAccessLinkService::class)->issueOrRetrieve($second);
        $firstNotice = $this->notification($first);
        $secondNotice = $this->notification($second);

        $service = app(MSG91WhatsAppInvoiceService::class);
        $this->assertTrue($service->send($firstNotice, $firstUrl));
        $this->assertTrue($service->send($secondNotice, $secondUrl));

        $this->assertSame('919876543210', $firstNotice->fresh()->recipient);
        $this->assertSame('919123456789', $secondNotice->fresh()->recipient);
        $this->assertSame('invoice-a-ref', $firstNotice->fresh()->provider_request_id);
        $this->assertSame('invoice-b-ref', $secondNotice->fresh()->provider_request_id);
        $this->assertSame('accepted', $firstNotice->fresh()->status);
        $this->assertSame('accepted', $secondNotice->fresh()->status);
        $this->assertSame($first->id, $firstNotice->fresh()->bill_id);
        $this->assertSame($first->customer_id, $firstNotice->fresh()->customer_id);
        $this->assertSame($second->id, $secondNotice->fresh()->bill_id);
        $this->assertSame($second->customer_id, $secondNotice->fresh()->customer_id);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => data_get($request->data(), 'integrated_number') === '918072617168'
            && data_get($request->data(), 'payload.template.to_and_components.0.to.0') === '919876543210'
            && config('services.msg91.invoice_url_prefix').data_get($request->data(), 'payload.template.to_and_components.0.components.button_1.value') === $firstUrl);
        Http::assertSent(fn ($request) => data_get($request->data(), 'integrated_number') === '918072617168'
            && data_get($request->data(), 'payload.template.to_and_components.0.to.0') === '919123456789'
            && config('services.msg91.invoice_url_prefix').data_get($request->data(), 'payload.template.to_and_components.0.components.button_1.value') === $secondUrl);
    }

    public function test_ambiguous_provider_outcome_is_not_resubmitted_by_the_job(): void
    {
        Http::fake(['api.msg91.com/*' => Http::failedConnection()]);
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $notification = $this->notification($bill);

        $job = new SendWhatsAppInvoiceJob($notification->id);
        $job->handle(app(MSG91WhatsAppInvoiceService::class), app(InvoiceAccessLinkService::class));
        $job->handle(app(MSG91WhatsAppInvoiceService::class), app(InvoiceAccessLinkService::class));

        $this->assertSame('unknown', $notification->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_invalid_recipient_is_rejected(): void
    {
        $this->assertSame('919876543210', MSG91PhoneNumber::normalize('+91 98765 43210'));
        $this->assertSame('919876543210', MSG91PhoneNumber::normalize('09876543210'));
        $this->assertNull(MSG91PhoneNumber::normalize('1234567890'));
        $this->assertNull(MSG91PhoneNumber::normalize('91919876543210'));
    }

    public function test_other_customer_cannot_use_this_invoice_token(): void
    {
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $token = basename($url);

        $this->get(route('invoice.public', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('invoice.public', str_repeat('a', 64)))->assertNotFound();
    }

    public function test_existing_legacy_uuid_invoice_links_remain_valid_after_token_schema_is_installed(): void
    {
        $bill = $this->bill();
        $legacyToken = (string) \Illuminate\Support\Str::uuid();
        $bill->forceFill(['invoice_public_token' => $legacyToken])->save();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 legacy');

        $this->get('/invoices/'.$legacyToken)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    private function bill(string $mobile = '9876543210', string $invoiceNumber = 'INV-TEST-1'): Bill
    {
        $customer = Customer::factory()->create(['name' => 'A Customer', 'mobile' => $mobile, 'whatsapp_invoice_opt_in' => true]);
        $user = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        return Bill::query()->create([
            'invoice_number' => $invoiceNumber, 'customer_id' => $customer->id,
            'billed_by' => $user->id, 'created_by' => $user->id,
            'subtotal' => '125.00', 'grand_total' => '125.00',
            'payment_status' => 'paid', 'status' => 'completed',
            'idempotency_key' => 'test-invoice-'.$invoiceNumber, 'invoice_public_token' => (string) \Illuminate\Support\Str::uuid(),
            'invoice_pdf_path' => 'invoices/'.strtolower($invoiceNumber).'.pdf', 'billed_at' => now(),
        ]);
    }

    private function notification(Bill $bill): WhatsAppInvoiceNotification
    {
        return WhatsAppInvoiceNotification::query()->create([
            'bill_id' => $bill->id, 'customer_id' => $bill->customer_id,
            'action_type' => 'automatic', 'provider' => 'msg91',
            'recipient' => MSG91PhoneNumber::normalize((string) $bill->customer->mobile), 'template' => 'salon_billing_booking',
            'template_id' => 'test-template-id', 'template_language' => 'en',
            'template_namespace' => '9e4f0796_3b7e_48fb_82a7_fea43b258eac',
            'invoice_url_prefix' => 'https://5star.sushako.in/invoices/',
            'idempotency_key' => 'automatic:invoice:'.$bill->id,
            'status' => 'queued', 'queued_at' => now(), 'status_at' => now(),
        ]);
    }

    private function service(): \App\Models\Service
    {
        $category = ServiceCategory::query()->create(['name' => 'Hair', 'slug' => 'hair-test', 'is_active' => true]);
        return \App\Models\Service::query()->create([
            'category_id' => $category->id,
            'name' => 'Hair Cut', 'slug' => 'hair-cut-test', 'service_code' => 'SVC-HAIR-CUT-TEST',
            'short_description' => 'Test service', 'price_type' => 'fixed', 'price' => '125.00',
            'duration_minutes' => 30, 'status' => 'active', 'is_salon_service_available' => true,
        ]);
    }
}
