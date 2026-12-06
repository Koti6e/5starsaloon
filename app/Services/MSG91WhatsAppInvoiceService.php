<?php

namespace App\Services;

use App\Models\WhatsAppInvoiceNotification;
use App\Models\Bill;
use App\Models\Customer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MSG91WhatsAppInvoiceService
{
    private const SENDER_NUMBER = '918072617168';
    // MSG91's published template-send schema does not document the URL-button
    // component. Keep sending fail-closed until its account-specific cURL is confirmed.
    private const URL_BUTTON_SEND_SCHEMA_CONFIRMED = false;

    public function send(WhatsAppInvoiceNotification $notification, string $invoiceUrl): bool
    {
        $auth = (string) config('services.msg91.auth_key');
        $template = (string) $notification->template;
        $language = (string) $notification->template_language;
        $customer = $notification->customer;
        $bill = $notification->bill;

        if ($auth === '' || $template === '' || $language === '') {
            return $this->fail($notification, 'MSG91 invoice configuration is incomplete.');
        }
        if (! config('services.msg91.invoice_url_button_approved')) {
            return $this->fail($notification, 'MSG91 template URL component has not been approved for invoice links.');
        }
        if (! self::URL_BUTTON_SEND_SCHEMA_CONFIRMED) {
            return $this->fail($notification, 'MSG91 dynamic invoice URL button payload has not been confirmed; no message was submitted.');
        }
        if (! preg_match('/^91[6-9][0-9]{9}$/', $notification->recipient)) {
            return $this->fail($notification, 'Recipient number is invalid.');
        }
        if (! $customer || ! $bill || (int) $bill->customer_id !== (int) $customer->id || ! $customer->hasCurrentWhatsAppInvoiceConsent()) {
            return $this->fail($notification, 'Invoice, customer, or active WhatsApp consent is unavailable.');
        }
        if (MSG91PhoneNumber::normalize((string) $customer->mobile) !== $notification->recipient) {
            return $this->fail($notification, 'Stored recipient does not match the invoice customer mobile.');
        }

        try {
            if (app(InvoiceAccessLinkService::class)->urlForExisting($bill) !== $invoiceUrl) {
                return $this->fail($notification, 'Invoice URL does not belong to the associated bill.');
            }
            if (! filter_var($invoiceUrl, FILTER_VALIDATE_URL)) {
                return $this->fail($notification, 'Invoice URL is invalid.');
            }
        } catch (\Throwable $exception) {
            return $this->fail($notification, $exception->getMessage());
        }

        $components = $this->invoiceBodyComponents($customer, $bill);
        $templatePayload = [
            'name' => $template,
            'language' => ['code' => $language, 'policy' => 'deterministic'],
            'to_and_components' => [['to' => [$notification->recipient], 'components' => $components]],
        ];
        if (filled($notification->template_namespace)) {
            $templatePayload['namespace'] = (string) $notification->template_namespace;
        }

        if (! $notification->claimForSending()) {
            return false;
        }

        try {
            $response = Http::withHeaders(['authkey' => $auth, 'accept' => 'application/json'])
                ->connectTimeout(5)->timeout(20)
                ->post((string) config('services.msg91.endpoint'), [
                    'integrated_number' => self::SENDER_NUMBER,
                    'content_type' => 'template',
                    'payload' => [
                        'messaging_product' => 'whatsapp',
                        'type' => 'template',
                        'template' => $templatePayload,
                    ],
                ]);
        } catch (ConnectionException) {
            $notification->forceFill(['status' => 'unknown', 'status_at' => now(), 'failure_reason' => 'MSG91 submission outcome is unknown; reconcile provider logs before retrying.'])->save();
            $notification->recordEvent('unknown', 'network_error');
            $notification->syncBill();
            Log::warning('MSG91 invoice submission outcome is unknown.', ['notification_id' => $notification->id]);
            return false;
        }

        $body = $response->json() ?? [];
        $requestId = data_get($body, 'request_id');
        $messageId = data_get($body, 'data.message_uuid') ?? data_get($body, 'data.uuid');
        if ($response->status() === 429) {
            $this->requeueAfterRateLimit($notification);
        }
        if ($response->serverError()) {
            $notification->forceFill([
                'status' => 'unknown',
                'provider_request_id' => is_string($requestId) ? $requestId : null,
                'provider_message_id' => is_string($messageId) ? $messageId : null,
                'provider_response' => ['http_status' => $response->status(), 'status' => data_get($body, 'status'), 'hasError' => data_get($body, 'hasError')],
                'submitted_at' => is_string($requestId) ? now() : null,
                'status_at' => now(),
                'failure_reason' => 'MSG91 submission outcome is unknown; reconcile provider logs before retrying.',
            ])->save();
            $notification->recordEvent('unknown', 'server_error');
            $notification->syncBill();
            return false;
        }

        $accepted = $response->successful() && data_get($body, 'status') === 'success' && data_get($body, 'hasError') !== true;
        $notification->forceFill([
            'status' => $accepted ? 'accepted' : 'failed',
            'provider_request_id' => is_string($requestId) ? $requestId : null,
            'provider_message_id' => is_string($messageId) ? $messageId : null,
            'provider_response' => ['http_status' => $response->status(), 'status' => data_get($body, 'status'), 'hasError' => data_get($body, 'hasError')],
            'submitted_at' => $accepted ? now() : null,
            'status_at' => now(),
            'failure_reason' => $accepted ? null : 'MSG91 rejected the invoice template request (HTTP '.$response->status().').',
        ])->save();
        $notification->recordEvent($accepted ? 'accepted' : 'failed', (string) data_get($body, 'status'), now(), ['http_status' => $response->status()]);
        $notification->syncBill();

        return $accepted;
    }

    public function invoiceBodyComponents(Customer $customer, Bill $bill): array
    {
        return [
            'body_1' => ['type' => 'text', 'value' => $customer->name],
            'body_2' => ['type' => 'text', 'value' => $bill->invoice_number],
            'body_3' => ['type' => 'text', 'value' => $bill->billed_at?->timezone((string) config('app.timezone'))->format('d M Y') ?? ''],
            'body_4' => ['type' => 'text', 'value' => number_format((float) $bill->grand_total, 2, '.', '')],
            'body_5' => ['type' => 'text', 'value' => ucfirst((string) $bill->payment_status)],
        ];
    }

    protected function requeueAfterRateLimit(WhatsAppInvoiceNotification $notification): never
    {
        $notification->forceFill([
            'status' => 'queued',
            'status_at' => now(),
            'failure_reason' => 'MSG91 rate limited submission.',
        ])->save();
        $notification->recordEvent('rate_limited', '429');
        $notification->syncBill();

        throw new RuntimeException('MSG91 rate limited invoice submission.');
    }

    private function fail(WhatsAppInvoiceNotification $notification, string $reason): false
    {
        $notification->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 500), 'status_at' => now()])->save();
        $notification->recordEvent('failed', null, now(), ['reason' => mb_substr($reason, 0, 500)]);
        $notification->syncBill();
        return false;
    }
}
