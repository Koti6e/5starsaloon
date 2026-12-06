<?php

namespace App\Jobs;

use App\Models\WhatsAppInvoiceNotification;
use App\Services\InvoiceAccessLinkService;
use App\Services\MSG91WhatsAppInvoiceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class SendWhatsAppInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public array $backoff = [10, 30, 90, 300, 900];

    public function __construct(public int $notificationId) {}

    public function handle(MSG91WhatsAppInvoiceService $service, InvoiceAccessLinkService $links): void
    {
        $notification = WhatsAppInvoiceNotification::query()->with(['bill', 'customer'])->find($this->notificationId);
        if (! $notification || $notification->status !== 'queued') return;

        if (! $notification->customer?->hasCurrentWhatsAppInvoiceConsent()) {
            $notification->forceFill(['status' => 'skipped', 'status_at' => now(), 'failure_reason' => 'Customer WhatsApp consent is not active.'])->save();
            $notification->recordEvent('skipped', 'consent_revoked');
            $notification->syncBill();
            return;
        }

        if (! $notification->bill || blank($notification->bill->invoice_pdf_path)
            || ! Storage::disk('local')->exists($notification->bill->invoice_pdf_path)) {
            $notification->forceFill(['status' => 'failed', 'status_at' => now(), 'failure_reason' => 'Saved invoice PDF is unavailable.'])->save();
            $notification->recordEvent('failed', 'pdf_missing');
            $notification->syncBill();
            return;
        }

        try {
            $invoiceUrl = $links->issueOrRetrieve($notification->bill);
        } catch (\Throwable $exception) {
            $notification->forceFill(['status' => 'failed', 'status_at' => now(), 'failure_reason' => 'Saved secure invoice link is unavailable.'])->save();
            $notification->recordEvent('failed', 'invoice_link_unavailable');
            $notification->syncBill();
            return;
        }

        $service->send($notification, $invoiceUrl);
    }

    public function failed(\Throwable $exception): void
    {
        $notification = WhatsAppInvoiceNotification::query()->find($this->notificationId);
        if (! $notification || $notification->status !== 'queued') return;
        $notification->forceFill(['status' => 'failed', 'status_at' => now(), 'failure_reason' => 'Queue retries were exhausted before submission.'])->save();
        $notification->recordEvent('failed', 'queue_retries_exhausted');
        $notification->syncBill();
    }
}
