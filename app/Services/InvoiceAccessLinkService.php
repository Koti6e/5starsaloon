<?php

namespace App\Services;

use App\Models\Bill;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class InvoiceAccessLinkService
{
    public function issueOrRetrieve(Bill $bill): string
    {
        if (! Schema::hasColumn('bills', 'invoice_access_token_encrypted')) {
            throw new RuntimeException('Secure reusable invoice-link storage is not installed.');
        }

        if ($bill->invoice_access_revoked_at) {
            throw new RuntimeException('The invoice link has been revoked.');
        }

        if ($bill->invoice_access_token_encrypted && $bill->invoice_access_expires_at?->isFuture()) {
            try {
                $token = Crypt::decryptString($bill->invoice_access_token_encrypted);
            } catch (\Throwable $exception) {
                throw new RuntimeException('The saved invoice link cannot be recovered.', previous: $exception);
            }
        } elseif (filled($bill->invoice_access_token_hash)) {
            throw new RuntimeException('This legacy invoice link cannot be recovered; do not rotate it automatically.');
        } else {
            $token = bin2hex(random_bytes(32));
            $bill->forceFill([
                'invoice_access_token_hash' => hash('sha256', $token),
                'invoice_access_token_encrypted' => Crypt::encryptString($token),
                'invoice_access_expires_at' => now()->addDays((int) config('services.msg91.invoice_link_lifetime_days', 3650)),
                'invoice_access_revoked_at' => null,
            ])->save();
        }

        return rtrim((string) config('app.url'), '/').route('invoice.public', $token, false);
    }

    public function urlForExisting(Bill $bill): ?string
    {
        if ($bill->invoice_access_token_encrypted && $bill->invoice_access_expires_at?->isFuture() && ! $bill->invoice_access_revoked_at) {
            try {
                $token = Crypt::decryptString($bill->invoice_access_token_encrypted);
                return rtrim((string) config('app.url'), '/').route('invoice.public', $token, false);
            } catch (\Throwable) {
                return null;
            }
        }

        if (filled($bill->invoice_public_token) && ! $bill->invoice_access_revoked_at) {
            return rtrim((string) config('app.url'), '/').route('invoice.public', $bill->invoice_public_token, false);
        }

        return null;
    }

    public function urlButtonValue(string $invoiceUrl, ?string $configuredPrefix = null): string
    {
        $prefix = $configuredPrefix ?? (string) config('services.msg91.invoice_url_prefix');
        if ($prefix === '' || ! str_starts_with($invoiceUrl, $prefix)) {
            throw new RuntimeException('MSG91 invoice URL button prefix is missing or does not match the secure invoice URL.');
        }

        $value = substr($invoiceUrl, strlen($prefix));
        if (! preg_match('/^[a-f0-9]{64}$/', $value)) {
            throw new RuntimeException('Invoice URL does not match the configured dynamic URL button format.');
        }

        return $value;
    }
}
