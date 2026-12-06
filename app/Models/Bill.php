<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bill extends Model
{
    protected static function booted(): void
    {
        static::creating(function (Bill $bill): void {
            if (blank($bill->billing_date) && filled($bill->billed_at)) {
                $bill->billing_date = $bill->billed_at->timezone('Asia/Kolkata')->toDateString();
            }
        });
    }

    protected $fillable = [
        'invoice_number',
        'customer_id',
        'appointment_id',
        'appointment_booking_number',
        'billed_by',
        'created_by',
        'subtotal',
        'discount_amount',
        'home_visit_charge',
        'grand_total',
        'payment_status',
        'status',
        'idempotency_key',
        'invoice_access_token_hash',
        'invoice_access_token_encrypted',
        'invoice_access_expires_at',
        'invoice_access_revoked_at',
        'invoice_pdf_path',
        'whatsapp_invoice_status',
        'whatsapp_invoice_sent_at',
        'whatsapp_invoice_message_id',
        'whatsapp_invoice_error',
        'whatsapp_invoice_status_at',
        'notes',
        'billed_at',
        'billing_date',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'home_visit_charge' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'billed_at' => 'datetime',
            'billing_date' => 'date',
            'whatsapp_invoice_sent_at' => 'datetime',
            'whatsapp_invoice_status_at' => 'datetime',
            'invoice_access_expires_at' => 'datetime',
            'invoice_access_revoked_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function billedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billed_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function whatsappInvoiceNotifications(): HasMany
    {
        return $this->hasMany(WhatsAppInvoiceNotification::class);
    }
}
