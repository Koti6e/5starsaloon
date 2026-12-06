<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppInvoiceNotificationEvent extends Model
{
    protected $table = 'whatsapp_invoice_notification_events';
    protected $guarded = ['id'];
    protected function casts(): array { return ['metadata' => 'array', 'occurred_at' => 'datetime']; }
    public function notification(): BelongsTo { return $this->belongsTo(WhatsAppInvoiceNotification::class, 'notification_id'); }
}
