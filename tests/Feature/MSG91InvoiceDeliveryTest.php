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
use Illuminate\Support\Facades\Artisan;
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
            'services.msg91.invoice_url_button_approved' => false,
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

        $response = $this->actingAsStaffWithSelfie($staff)->post(route('staff.billing.store'), [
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
        $this->assertDatabaseHas('customer_whatsapp_invoice_consent_events', [
            'customer_id' => $bill->customer_id,
            'mobile' => '9876543210',
            'consented' => 1,
            'source' => 'billing',
            'recorded_by' => $staff->id,
        ]);
        Queue::assertPushed(SendWhatsAppInvoiceJob::class, 1);

        $invoiceUrl = app(InvoiceAccessLinkService::class)->urlForExisting($bill->fresh());
        $this->assertNotNull($invoiceUrl);
        $this->actingAsStaffWithSelfie($staff)->get(route('staff.billing.success', $bill))->assertOk()->assertSee($invoiceUrl);
    }

    public function test_pdf_failure_prevents_whatsapp_notification(): void
    {
        Queue::fake();
        Pdf::shouldReceive('loadView')->once()->andThrow(new \RuntimeException('PDF generation failed'));
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $service = $this->service();

        $response = $this->actingAsStaffWithSelfie($staff)->post(route('staff.billing.store'), [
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
        $this->actingAsStaffWithSelfie($staff)->post(route('staff.billing.store'), [
            'customer_mobile' => '9876543210', 'customer_name' => 'A Customer',
            'items' => [['service_id' => $service->id, 'quantity' => 1]], 'payment_method' => 'cash', 'idempotency_key' => 'opt-out',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $bill = Bill::query()->where('idempotency_key', 'opt-out')->firstOrFail();
        $this->assertSame('skipped', $bill->whatsapp_invoice_status);
        $this->assertDatabaseCount('whatsapp_invoice_notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_unchecked_billing_checkbox_preserves_existing_customer_consent(): void
    {
        Queue::fake();
        $customer = Customer::factory()->create(['name' => 'A Customer', 'mobile' => '9876543210']);
        $customer->recordWhatsAppInvoiceConsent(true, 'customer_profile');
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);
        $service = $this->service();

        $this->actingAsStaffWithSelfie($staff)->post(route('staff.billing.store'), [
            'customer_mobile' => '9876543210',
            'customer_name' => 'A Customer',
            'whatsapp_invoice_opt_in' => '0',
            'items' => [['service_id' => $service->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'idempotency_key' => 'preserve-existing-consent',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());
        $this->assertDatabaseCount('customer_whatsapp_invoice_consent_events', 1);
        $this->assertDatabaseHas('whatsapp_invoice_notifications', [
            'idempotency_key' => 'automatic:invoice:'.Bill::query()->where('idempotency_key', 'preserve-existing-consent')->value('id'),
            'status' => 'queued',
        ]);
        Queue::assertPushed(SendWhatsAppInvoiceJob::class, 1);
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

    public function test_unconfirmed_dynamic_url_payload_fails_closed_without_inventing_components(): void
    {
        Http::fake();
        config(['services.msg91.invoice_url_button_approved' => true]);
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);

        $this->assertFalse(app(MSG91WhatsAppInvoiceService::class)->send($notification, $url));
        $notification->refresh();
        $this->assertSame('failed', $notification->status);
        $this->assertStringContainsString('payload has not been confirmed', $notification->failure_reason);
        Http::assertNothingSent();

        $components = app(MSG91WhatsAppInvoiceService::class)->invoiceBodyComponents($bill->customer, $bill);
        $this->assertSame(['body_1', 'body_2', 'body_3', 'body_4', 'body_5'], array_keys($components));
        $this->assertSame('A Customer', $components['body_1']['value']);
        $this->assertSame('INV-TEST-1', $components['body_2']['value']);
        $this->assertNotSame('', $components['body_3']['value']);
        $this->assertSame('125.00', $components['body_4']['value']);
        $this->assertSame('Paid', $components['body_5']['value']);
        $this->assertNotSame('', $url);
    }

    public function test_msg91_endpoint_remains_configurable_but_unconfirmed_template_stays_blocked(): void
    {
        $endpoint = 'https://msg91-account-confirmed.example.test/template-send';
        config(['services.msg91.endpoint' => $endpoint]);
        Http::fake();

        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);

        $this->assertSame($endpoint, config('services.msg91.endpoint'));
        $this->assertFalse(app(MSG91WhatsAppInvoiceService::class)->send($notification, $url));
        Http::assertNothingSent();
    }

    public function test_atomic_claim_prevents_stale_concurrent_jobs_from_submitting_twice(): void
    {
        Http::fake();
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);
        $concurrentCopy = $notification->fresh();
        $this->assertTrue($notification->claimForSending());
        $this->assertFalse($concurrentCopy->claimForSending());
        $this->assertSame('sending', $notification->fresh()->status);
        $this->assertSame(1, $notification->fresh()->attempt_count);
        $this->assertSame(1, $notification->fresh()->events()->where('event', 'sending')->count());
        Http::assertNothingSent();
    }

    public function test_provider_submission_remains_disabled_until_url_payload_is_confirmed(): void
    {
        Http::fake();
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $notification = $this->notification($bill);
        $job = new SendWhatsAppInvoiceJob($notification->id);

        $this->assertFalse(app(MSG91WhatsAppInvoiceService::class)->send($notification, app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill)));
        $this->assertSame('failed', $notification->fresh()->status);
        $this->assertSame(0, $notification->fresh()->attempt_count);
        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 90, 300, 900], $job->backoff);
        Http::assertNothingSent();
    }

    public function test_rate_limit_requeues_for_bounded_queue_retry_without_resubmitting_automatically(): void
    {
        $notification = $this->notification($this->bill());
        $notification->forceFill(['status' => 'sending', 'attempt_count' => 1])->save();
        $service = new class extends MSG91WhatsAppInvoiceService
        {
            public function simulateRateLimit(WhatsAppInvoiceNotification $notification): void
            {
                $this->requeueAfterRateLimit($notification);
            }
        };

        try {
            $service->simulateRateLimit($notification);
            $this->fail('Rate limiting must return work to the bounded queue retry policy.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('rate limited', $exception->getMessage());
        }

        $this->assertSame('queued', $notification->fresh()->status);
        $this->assertSame(1, $notification->fresh()->attempt_count);
        $this->assertDatabaseHas('whatsapp_invoice_notification_events', [
            'notification_id' => $notification->id,
            'event' => 'rate_limited',
            'provider_status' => '429',
        ]);
        $job = new SendWhatsAppInvoiceJob($notification->id);
        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 90, 300, 900], $job->backoff);
    }

    public function test_delivery_reconciliation_maps_provider_request_id_to_accepted_status(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['data' => [[
            'requestId' => 'accepted-request', 'uuid' => 'accepted-message', 'status' => 'accepted',
        ]]], 200)]);
        $notification = $this->notification($this->bill());
        $notification->forceFill(['status' => 'unknown', 'provider_request_id' => 'accepted-request', 'submitted_at' => now()])->save();
        Artisan::call('whatsapp:reconcile-invoices');
        $this->assertSame('accepted', $notification->fresh()->status);
        $this->assertSame('accepted-message', $notification->fresh()->provider_message_id);
    }

    public function test_provider_unknown_status_does_not_invent_crqid_or_change_delivery_state(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['data' => [[
            'requestId' => 'unknown-request', 'uuid' => 'unknown-message', 'status' => 'provider_pending_unknown',
        ]]], 200)]);
        $notification = $this->notification($this->bill());
        $notification->forceFill(['status' => 'unknown', 'provider_request_id' => 'unknown-request', 'submitted_at' => now()])->save();
        Artisan::call('whatsapp:reconcile-invoices');
        $this->assertSame('unknown', $notification->fresh()->status);
        $this->assertNull($notification->fresh()->provider_message_id);
        $this->assertArrayNotHasKey('crqid', $notification->fresh()->getAttributes());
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

    public function test_unconfirmed_payload_schema_also_blocks_even_if_template_approval_flag_is_accidentally_enabled(): void
    {
        Http::fake();
        config(['services.msg91.invoice_url_button_approved' => true]);
        $bill = $this->bill();
        $url = app(InvoiceAccessLinkService::class)->issueOrRetrieve($bill);
        $notification = $this->notification($bill);

        $this->assertFalse(app(MSG91WhatsAppInvoiceService::class)->send($notification, $url));
        $this->assertStringContainsString('payload has not been confirmed', $notification->fresh()->failure_reason);
        Http::assertNothingSent();
    }

    public function test_two_queued_invoices_are_bound_to_their_own_customers_and_secure_links(): void
    {
        Http::fake();

        $first = $this->bill('9876543210', 'INV-A');
        $second = $this->bill('9123456789', 'INV-B');
        Storage::disk('local')->put($first->invoice_pdf_path, '%PDF-1.7 A');
        Storage::disk('local')->put($second->invoice_pdf_path, '%PDF-1.7 B');
        $firstUrl = app(InvoiceAccessLinkService::class)->issueOrRetrieve($first);
        $secondUrl = app(InvoiceAccessLinkService::class)->issueOrRetrieve($second);
        $firstNotice = $this->notification($first);
        $secondNotice = $this->notification($second);

        $this->assertSame('919876543210', $firstNotice->fresh()->recipient);
        $this->assertSame('919123456789', $secondNotice->fresh()->recipient);
        $this->assertSame('queued', $firstNotice->fresh()->status);
        $this->assertSame('queued', $secondNotice->fresh()->status);
        $this->assertSame($first->id, $firstNotice->fresh()->bill_id);
        $this->assertSame($first->customer_id, $firstNotice->fresh()->customer_id);
        $this->assertSame($second->id, $secondNotice->fresh()->bill_id);
        $this->assertSame($second->customer_id, $secondNotice->fresh()->customer_id);
        $this->assertNotSame($firstUrl, $secondUrl);
        Http::assertNothingSent();
    }

    public function test_ambiguous_provider_outcome_is_not_resubmitted_by_the_job(): void
    {
        Http::fake();
        $bill = $this->bill();
        $notification = $this->notification($bill);
        $notification->forceFill(['status' => 'unknown', 'provider_request_id' => 'ambiguous-request', 'submitted_at' => now()])->save();

        $job = new SendWhatsAppInvoiceJob($notification->id);
        $job->handle(app(MSG91WhatsAppInvoiceService::class), app(InvoiceAccessLinkService::class));
        $job->handle(app(MSG91WhatsAppInvoiceService::class), app(InvoiceAccessLinkService::class));

        $this->assertSame('unknown', $notification->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_unknown_provider_response_with_request_id_can_be_reconciled_as_delivered(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['data' => [[
                'requestId' => 'uncertain-request',
                'uuid' => 'provider-message-uuid',
                'status' => 'delivered',
                'sentTime' => ['value' => now()->subMinute()->toIso8601String()],
                'deliveryTime' => ['value' => now()->toIso8601String()],
            ]]], 200)]);
        $bill = $this->bill();
        Storage::disk('local')->put($bill->invoice_pdf_path, '%PDF-1.7 test');
        $notification = $this->notification($bill);
        $notification->forceFill(['status' => 'unknown', 'provider_request_id' => 'uncertain-request', 'submitted_at' => now()])->save();

        Artisan::call('whatsapp:reconcile-invoices');

        $notification->refresh();
        $this->assertSame('delivered', $notification->status);
        $this->assertSame('provider-message-uuid', $notification->provider_message_id);
        $this->assertNotNull($notification->delivered_at);
        $this->assertDatabaseHas('whatsapp_invoice_notification_events', [
            'notification_id' => $notification->id,
            'event' => 'delivered',
            'provider_status' => 'delivered',
        ]);
    }

    public function test_reconciliation_records_failed_delivery_and_failure_reason(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response(['data' => [[
            'requestId' => 'failed-request',
            'uuid' => 'failed-message-uuid',
            'status' => 'failed',
            'failureReason' => 'Recipient unavailable',
        ]]], 200)]);
        $bill = $this->bill();
        $notification = $this->notification($bill);
        $notification->forceFill([
            'status' => 'accepted',
            'provider_request_id' => 'failed-request',
            'submitted_at' => now(),
        ])->save();

        Artisan::call('whatsapp:reconcile-invoices');

        $notification->refresh();
        $this->assertSame('failed', $notification->status);
        $this->assertSame('Recipient unavailable', $notification->failure_reason);
        $this->assertSame('failed-message-uuid', $notification->provider_message_id);
        $this->assertDatabaseHas('whatsapp_invoice_notification_events', [
            'notification_id' => $notification->id,
            'event' => 'failed',
            'provider_status' => 'failed',
        ]);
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
        $customer->recordWhatsAppInvoiceConsent(true, 'billing');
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

    public function test_legacy_boolean_without_audited_consent_is_not_valid_permission(): void
    {
        $customer = Customer::factory()->create(['mobile' => '9876543210', 'whatsapp_invoice_opt_in' => true]);
        $this->assertFalse($customer->hasCurrentWhatsAppInvoiceConsent());
    }

    public function test_withdrawal_and_number_change_revoke_current_consent_and_preserve_history(): void
    {
        $customer = Customer::factory()->create(['mobile' => '9876543210']);
        $customer->recordWhatsAppInvoiceConsent(true, 'billing');
        $this->assertTrue($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());

        $customer->update(['mobile' => '9123456789']);

        $this->assertFalse($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());
        $this->assertDatabaseCount('customer_whatsapp_invoice_consent_events', 2);
        $this->assertDatabaseHas('customer_whatsapp_invoice_consent_events', ['customer_id' => $customer->id, 'consented' => 0, 'source' => 'number_changed', 'mobile' => '9876543210']);
    }

    public function test_admin_consent_routes_require_confirmation_and_record_opt_in_and_withdrawal(): void
    {
        $customer = Customer::factory()->create(['mobile' => '9876543210']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'must_change_password' => false]);
        $url = route('admin.customers.whatsapp-invoice-consent', $customer);

        $this->actingAs($admin)->post($url, ['preference' => 'consented', 'customer_confirmed' => '1'])
            ->assertRedirect(route('admin.customers.show', $customer));
        $this->assertTrue($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());
        $this->assertDatabaseHas('customer_whatsapp_invoice_consent_events', [
            'customer_id' => $customer->id,
            'recorded_by' => $admin->id,
            'mobile' => '9876543210',
            'consented' => 1,
            'source' => 'customer_profile',
        ]);

        $withdrawResponse = $this->actingAs($admin)->post($url, ['preference' => 'withdrawn']);
        $withdrawResponse->assertRedirect(route('admin.customers.show', $customer));
        $this->assertFalse($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());
        $this->assertDatabaseCount('customer_whatsapp_invoice_consent_events', 2);
        $this->assertDatabaseHas('customer_whatsapp_invoice_consent_events', [
            'customer_id' => $customer->id,
            'recorded_by' => $admin->id,
            'mobile' => '9876543210',
            'consented' => 0,
            'source' => 'customer_profile',
        ]);
    }

    public function test_admin_cannot_record_opt_in_without_customer_confirmation(): void
    {
        $customer = Customer::factory()->create(['mobile' => '9876543210']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'must_change_password' => false]);

        $this->actingAs($admin)->post(route('admin.customers.whatsapp-invoice-consent', $customer), [
            'preference' => 'consented',
        ])->assertSessionHasErrors('customer_confirmed');

        $this->assertDatabaseCount('customer_whatsapp_invoice_consent_events', 0);
        $this->assertFalse($customer->fresh()->hasCurrentWhatsAppInvoiceConsent());
    }

    public function test_staff_cannot_change_customer_invoice_consent(): void
    {
        $customer = Customer::factory()->create(['mobile' => '9876543210']);
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active', 'must_change_password' => false]);

        $this->actingAsStaffWithSelfie($staff)->post(route('admin.customers.whatsapp-invoice-consent', $customer), [
            'preference' => 'consented',
            'customer_confirmed' => '1',
        ])->assertForbidden();

        $this->assertDatabaseCount('customer_whatsapp_invoice_consent_events', 0);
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
