<?php

namespace App\Console\Commands;

use App\Models\WhatsAppInvoiceNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReconcileWhatsAppInvoiceDeliveries extends Command
{
    protected $signature = 'whatsapp:reconcile-invoices';
    protected $description = 'Reconcile WhatsApp invoice delivery status from MSG91 delivery logs';

    public function handle(): int
    {
        $auth = (string) config('services.msg91.auth_key');
        if ($auth === '') {
            $this->warn('MSG91 credentials are not configured; reconciliation skipped.');
            return self::SUCCESS;
        }

        $records = WhatsAppInvoiceNotification::query()
            ->whereNotNull('provider_request_id')
            ->whereIn('status', ['accepted', 'sent', 'unknown'])
            ->where('submitted_at', '>=', now()->subDays(3))
            ->get();
        if ($records->isEmpty()) return self::SUCCESS;

        $start = $records->min('submitted_at')->copy()->startOfDay();
        $end = now()->startOfDay();
        if ($start->diffInDays($end) > 2) $start = $end->copy()->subDays(2);

        try {
            $response = Http::withHeaders(['authkey' => $auth, 'accept' => 'application/json'])
                ->connectTimeout(5)->timeout(25)
                ->get((string) config('services.msg91.logs_endpoint'), [
                    'startDate' => $start->toDateString(),
                    'endDate' => $end->toDateString(),
                    'fields' => 'requestId,uuid,status,sentTime,deliveryTime,readTime,failureReason',
                    'limit' => 10000,
                ]);
        } catch (\Throwable $exception) {
            Log::warning('MSG91 invoice status reconciliation failed before a response.', ['exception_class' => get_class($exception)]);
            $this->error('MSG91 delivery logs could not be reached.');
            return self::FAILURE;
        }

        if (! $response->successful()) {
            Log::warning('MSG91 invoice status reconciliation returned a failure.', ['http_status' => $response->status()]);
            $this->error('MSG91 delivery logs returned HTTP '.$response->status().'.');
            return self::FAILURE;
        }

        $byRequest = $records->keyBy('provider_request_id');
        $updated = 0;
        foreach ((array) data_get($response->json(), 'data', []) as $row) {
            if (! is_array($row)) continue;
            $requestId = (string) ($row['requestId'] ?? '');
            $notification = $byRequest->get($requestId);
            if (! $notification) continue;

            $status = strtolower((string) ($row['status'] ?? ''));
            $next = match ($status) {
                'queued', 'submitted', 'accepted', 'processing' => 'accepted',
                'sent' => 'sent',
                'delivered' => 'delivered',
                'read' => 'read',
                'failed', 'rejected', 'undelivered' => 'failed',
                default => null,
            };
            if (! $next) continue;
            $timeValue = match ($next) {
                'read' => data_get($row, 'readTime.value') ?? data_get($row, 'readTime'),
                'delivered' => data_get($row, 'deliveryTime.value') ?? data_get($row, 'deliveryTime'),
                'sent' => data_get($row, 'sentTime.value') ?? data_get($row, 'sentTime'),
                default => null,
            };
            $at = $timeValue ? Carbon::parse($timeValue) : now();
            $updated += $this->applyStatus($notification, $next, $status, $at, $row) ? 1 : 0;
        }

        $this->info("Reconciled {$updated} MSG91 invoice delivery records.");
        return self::SUCCESS;
    }

    private function applyStatus(WhatsAppInvoiceNotification $notification, string $next, string $providerStatus, Carbon $at, array $row): bool
    {
        $rank = ['queued' => 0, 'sending' => 0, 'accepted' => 1, 'sent' => 2, 'failed' => 3, 'delivered' => 4, 'read' => 5];
        $notification->refresh();
        $currentRank = $rank[$notification->status] ?? 0;
        $nextRank = $rank[$next] ?? 0;
        if ($nextRank < $currentRank) return false;
        if ($nextRank === $currentRank && $notification->status_at && $at->lt($notification->status_at)) return false;

        $notification->forceFill([
            'status' => $next,
            'status_at' => $at,
            'provider_message_id' => filled($row['uuid'] ?? null) ? (string) $row['uuid'] : $notification->provider_message_id,
            'sent_at' => in_array($next, ['sent', 'delivered', 'read'], true) ? ($notification->sent_at ?? $at) : $notification->sent_at,
            'delivered_at' => $next === 'delivered' || $next === 'read' ? ($notification->delivered_at ?? $at) : $notification->delivered_at,
            'read_at' => $next === 'read' ? ($notification->read_at ?? $at) : $notification->read_at,
            'failure_reason' => $next === 'failed' ? mb_substr((string) ($row['failureReason'] ?? 'MSG91 reported delivery failure.'), 0, 1000) : null,
        ])->save();
        $notification->recordEvent($next, $providerStatus, $at, ['failure_reason' => $row['failureReason'] ?? null]);
        $notification->syncBill();
        return true;
    }
}
