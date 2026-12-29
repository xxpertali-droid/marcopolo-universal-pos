<?php

namespace App\Services\Grocery;

use App\Models\Setting;

/**
 * Parse in-store (GS1 restricted-circulation) weight-embedded barcodes.
 *
 * Typical EAN-13 layout produced by a deli/grocery scale:
 *   [2-digit prefix][PLU digits][weight or price digits][check digit]
 * Example: 2 01234 00150 7  → PLU 01234, 150 g.
 *
 * All layout parameters are configurable so a store can match its scale's
 * label format. Codes that do not match the configured layout are returned as
 * non-weight barcodes (the caller then does a normal product lookup).
 */
class WeightBarcodeService
{
    public const DEFAULT_PREFIX = '20';

    public function enabled(): bool
    {
        return (string) Setting::value('weight_barcode_enabled', '1') !== '0';
    }

    public function prefix(): string
    {
        return (string) Setting::value('weight_barcode_prefix', self::DEFAULT_PREFIX);
    }

    public function pluLength(): int
    {
        return max(1, min(8, (int) Setting::value('weight_barcode_plu_length', 5)));
    }

    public function valueLength(): int
    {
        return max(1, min(8, (int) Setting::value('weight_barcode_value_length', 5)));
    }

    /**
     * weight_grams | price_cents | weight_kg
     */
    public function valueType(): string
    {
        $type = (string) Setting::value('weight_barcode_value_type', 'weight_grams');

        return in_array($type, ['weight_grams', 'price_cents', 'weight_kg'], true) ? $type : 'weight_grams';
    }

    public function weightUnit(): string
    {
        return (string) Setting::value('weight_barcode_unit', 'kg');
    }

    /**
     * @return array{is_weight_barcode:bool, code:string, plu:?string, weight:?float, weight_unit:?string, price:?float, value_type:?string}
     */
    public function parse(string $code): array
    {
        $code = preg_replace('/\D+/', '', trim($code)) ?? '';
        $result = [
            'is_weight_barcode' => false,
            'code' => $code,
            'plu' => null,
            'weight' => null,
            'weight_unit' => null,
            'price' => null,
            'value_type' => null,
        ];

        if (! $this->enabled() || $code === '') {
            return $result;
        }

        $prefix = preg_replace('/\D+/', '', $this->prefix()) ?? '';
        $pluLen = $this->pluLength();
        $valueLen = $this->valueLength();
        $expectedLen = strlen($prefix) + $pluLen + $valueLen + 1; // + check digit

        if ($prefix === '' || strlen($code) !== $expectedLen || ! str_starts_with($code, $prefix)) {
            return $result;
        }

        $data = substr($code, 0, -1); // drop check digit
        $plu = substr($data, strlen($prefix), $pluLen);
        $rawValue = substr($data, strlen($prefix) + $pluLen, $valueLen);
        if ($plu === '' || $rawValue === '' || ! ctype_digit($rawValue)) {
            return $result;
        }

        $value = (float) $rawValue;
        $result['is_weight_barcode'] = true;
        $result['plu'] = $plu;
        $result['value_type'] = $this->valueType();

        if ($this->valueType() === 'price_cents') {
            $result['price'] = round($value / 100, 2);
        } else {
            $weight = $this->valueType() === 'weight_kg' ? $value : $value / 1000;
            $result['weight'] = round($weight, 3);
            $result['weight_unit'] = $this->weightUnit();
        }

        return $result;
    }

    /**
     * Validate the GS1 check digit for a numeric code (EAN-13 / EAN-8 / UPC-A).
     */
    public function validCheckDigit(string $code): bool
    {
        $code = preg_replace('/\D+/', '', $code) ?? '';
        $len = strlen($code);
        if (! in_array($len, [8, 12, 13], true)) {
            return false;
        }
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        $weight = 3;
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $sum += $digits[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return (10 - ($sum % 10)) % 10 === $check;
    }
}
