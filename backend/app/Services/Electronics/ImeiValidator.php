<?php

namespace App\Services\Electronics;

/**
 * IMEI validation.
 *
 * A device IMEI is 15 digits; the last digit is a Luhn check digit. Some
 * regional formats carry 14 digits (without the check digit) or 16 digits
 * (with a software-version digit) — both are accepted only when their first
 * 15 digits pass the Luhn check.
 */
class ImeiValidator
{
    public static function normalize(?string $imei): ?string
    {
        if ($imei === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $imei);

        return $digits === '' ? null : $digits;
    }

    public static function isValid(?string $imei): bool
    {
        $digits = self::normalize($imei);
        if ($digits === null) {
            return false;
        }
        if (strlen($digits) < 14 || strlen($digits) > 16) {
            return false;
        }
        // Validate the 15-digit core (first 15 digits) with the Luhn algorithm.
        $core = substr($digits, 0, 15);

        return self::luhn($core);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $length = strlen($digits);
        for ($i = 0; $i < $length; $i++) {
            $d = (int) $digits[$length - 1 - $i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }
}
