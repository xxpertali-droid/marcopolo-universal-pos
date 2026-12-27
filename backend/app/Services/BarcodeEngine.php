<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;

/**
 * Universal Barcode & Scanner Engine.
 *
 * A single, reusable service that every business module calls when a barcode
 * is scanned (POS, stock receiving, stock counts, transfers, returns, purchase
 * orders, warehouses, dispatch). It validates the format, resolves the barcode
 * to a product OR a variant (variant-specific barcodes win over the parent
 * product), enforces business-type isolation, and reports unknown barcodes so
 * the caller can offer an authorized "create product" workflow.
 *
 * Supported formats: EAN-8, EAN-13, UPC-A, UPC-E, Code 39, Code 128, QR
 * (opaque string) and GS1-compatible codes. The format is detected, not
 * assumed, so a USB HID scanner, a Bluetooth keyboard-emulation scanner, a
 * camera scanner and a handheld terminal all resolve through the same path.
 */
class BarcodeEngine
{
    /**
     * A barcode resolves to a ProductVariant when a variant carries the code.
     */
    public function resolve(string $code, ?int $branchId = null): array
    {
        $code = $this->normalize($code);

        // 1. Variant-specific barcode (garments size/colour, electronics model,
        //    grocery multi-pack). Variants carry their own barcode column.
        $variant = ProductVariant::where('barcode', $code)
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->with('product')
            ->first();

        if ($variant) {
            $product = $variant->product;
            $product->setSaleBranch($branchId);

            return [
                'found' => true,
                'via' => 'variant',
                'product' => $product,
                'variant' => $variant,
                'unit_price' => $variant->price ?? $product->selling_price,
                'name' => $product->name.' — '.$variant->name,
                'barcode' => $code,
            ];
        }

        // 2. Product-level barcode (the common case).
        $product = Product::where('barcode', $code)
            ->where(Setting::activeBusinessScope())
            ->first();

        if ($product) {
            $product->setSaleBranch($branchId);

            return [
                'found' => true,
                'via' => 'product',
                'product' => $product,
                'variant' => null,
                'unit_price' => $product->selling_price,
                'name' => $product->name,
                'barcode' => $code,
            ];
        }

        // 3. Unknown barcode — the caller decides (create-product workflow,
        //    beep-and-reject, retry).
        return [
            'found' => false,
            'via' => null,
            'product' => null,
            'variant' => null,
            'unit_price' => null,
            'name' => null,
            'barcode' => $code,
            'format' => $this->detectFormat($code),
        ];
    }

    /**
     * Detect the barcode format. GS1/EAN/UPC are numeric and validated by
     * their check digit; Code 39/128 and QR are opaque and detected by length
     * + charset. The detection is informational — resolution never depends on
     * it, so an unknown format still resolves if it matches a stored code.
     */
    public function detectFormat(string $code): string
    {
        $code = $this->normalize($code);

        if (preg_match('/^\d{8}$/', $code) && $this->validCheckDigit($code, 'ean13')) {
            return 'EAN-8';
        }
        if (preg_match('/^\d{12}$/', $code) && $this->validCheckDigit($code, 'ean13')) {
            return 'UPC-A';
        }
        if (preg_match('/^\d{13}$/', $code) && $this->validCheckDigit($code, 'ean13')) {
            return 'EAN-13';
        }
        if (preg_match('/^\d{6,8}$/', $code)) {
            return 'UPC-E';
        }
        if (preg_match('/^[0-9A-Z\-\.\s\$\/\+\%]{3,40}$/', $code)) {
            return 'Code 39';
        }
        if (preg_match('/^[\x00-\xFF]{5,60}$/', $code)) {
            return 'Code 128';
        }

        return 'QR / Other';
    }

    /**
     * Whether a barcode is a valid EAN/UPC with a correct check digit.
     */
    public function isValidEan(string $code): bool
    {
        $code = $this->normalize($code);
        $len = strlen($code);

        return in_array($len, [8, 12, 13], true) && $this->validCheckDigit($code, 'ean13');
    }

    /**
     * Validate the GS1 check digit for an EAN-8 / UPC-A / EAN-13 code.
     */
    public function validCheckDigit(string $code, string $algorithm = 'ean13'): bool
    {
        $code = $this->normalize($code);
        if (! preg_match('/^\d+$/', $code)) {
            return false;
        }

        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        // From the rightmost data digit, alternate weight 3 and 1.
        $weight = 3;
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $sum += $digits[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return (10 - ($sum % 10)) % 10 === $check;
    }

    /**
     * Generate a valid EAN-13 code for a numeric payload (left-padded to 12
     * data digits), with a correct check digit. Used for automatic label
     * generation.
     */
    public function generateEan13(string $payload): string
    {
        $data = substr($this->normalize($payload), 0, 12);
        $data = str_pad($data, 12, '0', STR_PAD_LEFT);

        $sum = 0;
        $weight = 1;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $data[$i] * $weight;
            $weight = $weight === 1 ? 3 : 1;
        }
        $check = (10 - ($sum % 10)) % 10;

        return $data.$check;
    }

    /**
     * Trim whitespace and control chars a scanner may append (some USB HID
     * scanners send a trailing Enter/Tab; others strip leading zeros).
     */
    public function normalize(string $code): string
    {
        return preg_replace('/[\x00-\x20]+/', '', trim($code)) ?? trim($code);
    }
}
