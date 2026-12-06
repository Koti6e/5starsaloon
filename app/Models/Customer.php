<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @use HasFactory<\Database\Factories\CustomerFactory> */
class Customer extends Model
{
    use HasFactory, SoftDeletes;

    private ?string $mobileBeforeConsentInvalidation = null;

    protected static function booted(): void
    {
        static::updating(function (Customer $customer): void {
            if (! $customer->isDirty('mobile')) {
                return;
            }

            $previousMobile = self::normalizeMobile((string) $customer->getOriginal('mobile'));
            $currentMobile = self::normalizeMobile((string) $customer->mobile);
            if ($previousMobile === $currentMobile || ! $customer->hasWhatsAppInvoiceConsentForMobile($previousMobile)) {
                return;
            }

            $customer->mobileBeforeConsentInvalidation = $previousMobile;
            $customer->forceFill([
                'whatsapp_invoice_opt_in' => false,
                'whatsapp_invoice_consent_at' => now(),
                'whatsapp_invoice_consent_mobile' => $previousMobile,
                'whatsapp_invoice_consent_source' => 'number_changed',
            ]);
        });

        static::updated(function (Customer $customer): void {
            if ($customer->mobileBeforeConsentInvalidation === null) {
                return;
            }

            $customer->whatsappInvoiceConsentEvents()->create([
                'recorded_by' => null,
                'mobile' => $customer->mobileBeforeConsentInvalidation,
                'consented' => false,
                'source' => 'number_changed',
                'recorded_at' => $customer->whatsapp_invoice_consent_at ?? now(),
            ]);
            $customer->mobileBeforeConsentInvalidation = null;
        });
    }

    protected $fillable = [
        'customer_code',
        'name',
        'mobile',
        'membership_id',
        'branch',
        'alternate_mobile',
        'email',
        'gender',
        'date_of_birth',
        'anniversary_date',
        'address_line_1',
        'address_line_2',
        'landmark',
        'area',
        'city',
        'state',
        'pincode',
        'notes',
        'total_visits',
        'total_spent',
        'last_visit_at',
        'status',
        'whatsapp_status',
        'whatsapp_invoice_opt_in',
        'whatsapp_invoice_consent_at',
        'whatsapp_invoice_consent_mobile',
        'whatsapp_invoice_consent_source',
        'source',
        'source_reference',
        'imported_at',
    ];

    public static function normalizeMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?: '';

        if (strlen($digits) > 10 && str_starts_with($digits, '91')) {
            $digits = substr($digits, -10);
        }

        return $digits;
    }

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'anniversary_date' => 'date',
            'last_visit_at' => 'datetime',
            'total_spent' => 'decimal:2',
            'imported_at' => 'datetime',
            'whatsapp_invoice_opt_in' => 'boolean',
            'whatsapp_invoice_consent_at' => 'datetime',
        ];
    }

    public function whatsappInvoiceConsentEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CustomerWhatsAppInvoiceConsentEvent::class)->latest('recorded_at');
    }

    public function hasCurrentWhatsAppInvoiceConsent(): bool
    {
        return $this->hasWhatsAppInvoiceConsentForMobile(self::normalizeMobile((string) $this->mobile));
    }

    private function hasWhatsAppInvoiceConsentForMobile(string $mobile): bool
    {
        $source = (string) $this->whatsapp_invoice_consent_source;
        $hasRecordedDate = $this->whatsapp_invoice_consent_at !== null;
        $dateIsConsistent = $source === 'legacy_preserved' ? ! $hasRecordedDate : $hasRecordedDate;

        return (bool) $this->whatsapp_invoice_opt_in
            && $dateIsConsistent
            && $source !== ''
            && $this->whatsapp_invoice_consent_mobile !== null
            && hash_equals(
                $mobile,
                self::normalizeMobile((string) $this->whatsapp_invoice_consent_mobile),
            );
    }

    public function recordWhatsAppInvoiceConsent(bool $consented, string $source, ?int $recordedBy = null): void
    {
        $at = now();
        $mobile = self::normalizeMobile((string) $this->mobile);
        \Illuminate\Support\Facades\DB::transaction(function () use ($consented, $source, $recordedBy, $at, $mobile): void {
            $this->forceFill([
                'whatsapp_invoice_opt_in' => $consented,
                'whatsapp_invoice_consent_at' => $at,
                'whatsapp_invoice_consent_mobile' => $mobile,
                'whatsapp_invoice_consent_source' => $source,
            ])->save();

            $this->whatsappInvoiceConsentEvents()->create([
                'recorded_by' => $recordedBy,
                'mobile' => $mobile,
                'consented' => $consented,
                'source' => $source,
                'recorded_at' => $at,
            ]);
        });
    }
}
