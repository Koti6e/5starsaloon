<?php

namespace App\Services;

use App\Models\Customer;

class MSG91PhoneNumber
{
    public static function normalize(string $mobile): ?string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?: '';
        if (str_starts_with($digits, '0091')) $digits = substr($digits, 2);
        if (str_starts_with($digits, '91') && strlen($digits) === 12) $digits = substr($digits, 2);
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) $digits = substr($digits, 1);

        return preg_match('/^[6-9][0-9]{9}$/', $digits) ? '91'.$digits : null;
    }
}
