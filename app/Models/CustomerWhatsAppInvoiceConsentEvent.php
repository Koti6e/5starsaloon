<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerWhatsAppInvoiceConsentEvent extends Model
{
    protected $table = 'customer_whatsapp_invoice_consent_events';

    protected $fillable = ['customer_id', 'recorded_by', 'mobile', 'consented', 'source', 'recorded_at'];

    protected function casts(): array
    {
        return ['consented' => 'boolean', 'recorded_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
