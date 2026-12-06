<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppInvoiceNotification extends Model
{
    protected $table = 'whatsapp_invoice_notifications';
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'provider_response' => 'array',
            'queued_at' => 'datetime',
            'submitted_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'status_at' => 'datetime',
        ];
    }

    public function bill(): BelongsTo { return $this->belongsTo(Bill::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function initiatedBy(): BelongsTo { return $this->belongsTo(User::class, 'initiated_by'); }
    public function events(): HasMany { return $this->hasMany(WhatsAppInvoiceNotificationEvent::class, 'notification_id'); }

    /** Atomically claim a queued notification so stale/concurrent jobs cannot send twice. */
    public function claimForSending(): bool
    {
        $claimed = \Illuminate\Support\Facades\DB::table($this->getTable())
            ->where('id', $this->getKey())
            ->where('status', 'queued')
            ->update([
                'status' => 'sending',
                'attempt_count' => \Illuminate\Support\Facades\DB::raw('attempt_count + 1'),
                'status_at' => now(),
                'failure_reason' => null,
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) return false;

        $this->refresh();
        $this->recordEvent('sending');
        $this->syncBill();
        return true;
    }

    public function recordEvent(string $event, ?string $providerStatus = null, ?\DateTimeInterface $at = null, array $metadata = []): void
    {
        $query = $this->events()->where('event', $event)->where('provider_status', $providerStatus);
        if ($at) $query->where('occurred_at', $at);
        else $query->whereNull('occurred_at');
        if ($query->exists()) return;

        $this->events()->create([
            'event' => $event,
            'provider_status' => $providerStatus,
            'occurred_at' => $at,
            'metadata' => $metadata ?: null,
        ]);
    }

    public function syncBill(): void
    {
        $this->bill?->forceFill([
            'whatsapp_invoice_status' => $this->status,
            'whatsapp_invoice_sent_at' => $this->sent_at ?? $this->delivered_at ?? $this->read_at,
            'whatsapp_invoice_message_id' => $this->provider_message_id ?? $this->provider_request_id,
            'whatsapp_invoice_error' => $this->failure_reason,
            'whatsapp_invoice_status_at' => $this->status_at,
        ])->save();
    }
}
