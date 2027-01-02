<?php

namespace App\Services;

use App\Models\ProductUnit;
use App\Models\Unit;
use InvalidArgumentException;

/**
 * Deterministic measurement-unit conversion.
 *
 * Uses bcmath when available and integer scaled arithmetic otherwise. The goal
 * is to avoid binary floating-point drift in fractional grocery quantities.
 */
class UnitConversionService
{
    private const SCALE = 9;

    private const DIMENSION_BASES = [
        'mass' => ['base' => 'kg', 'units' => ['kg' => '1', 'g' => '0.001', 'mg' => '0.000001']],
        'volume' => ['base' => 'l', 'units' => ['l' => '1', 'ml' => '0.001']],
        'count' => ['base' => 'pc', 'units' => ['pc' => '1', 'dozen' => '12', 'box' => '1', 'carton' => '1']],
    ];

    public static function precision(): int
    {
        return max(0, min(6, (int) \App\Models\Setting::value('quantity_precision', 3)));
    }

    /**
     * Normalise a unit to a canonical key: kg, g, l, ml, pc, dozen, box, carton.
     */
    public function normalizeKey(?string $unit): string
    {
        $raw = strtolower(trim((string) $unit));
        $raw = str_replace([' ', '.', '_', '-'], '', $raw);

        return match ($raw) {
            'kg', 'kgs', 'kilogram', 'kilograms' => 'kg',
            'g', 'gm', 'gram', 'grams' => 'g',
            'mg', 'milligram', 'milligrams' => 'mg',
            'l', 'lt', 'ltr', 'litre', 'liter', 'litres', 'liters' => 'l',
            'ml', 'millilitre', 'milliliter', 'millilitres', 'milliliters' => 'ml',
            'pc', 'pcs', 'piece', 'pieces', 'unit', 'units', 'each' => 'pc',
            'doz', 'dozen', 'dozens' => 'dozen',
            'box', 'boxes' => 'box',
            'carton', 'cartons', 'ctn', 'case', 'cases' => 'carton',
            default => $raw,
        };
    }

    /**
     * Convert a value from one unit to another. Supports standard dimensions
     * plus custom/ratio units supplied by the caller (e.g. one carton = 24 pc).
     *
     * @param array<string, float|int|string> $customFactors unit => factor to its dimension base
     */
    public function convert(float|int|string $value, ?string $fromUnit, ?string $toUnit, array $customFactors = []): float
    {
        $from = $this->normalizeKey($fromUnit);
        $to = $this->normalizeKey($toUnit);
        $numeric = $this->toDecimal($value);

        if ($from === '' || $to === '' || $from === $to) {
            return $this->rounded($numeric);
        }

        $fromMeta = $this->factorFor($from, $customFactors);
        $toMeta = $this->factorFor($to, $customFactors);

        if ($fromMeta['dimension'] !== $toMeta['dimension']) {
            throw new InvalidArgumentException("Cannot convert {$fromUnit} to {$toUnit}: incompatible measurement dimensions.");
        }

        $inBase = bcmul($numeric, $fromMeta['factor'], self::SCALE + 3);
        $result = bcdiv($inBase, $toMeta['factor'], self::SCALE + 3);

        return $this->rounded($result);
    }

    public function factor(string $unit, array $customFactors = []): array
    {
        return $this->factorFor($this->normalizeKey($unit), $customFactors);
    }

    public function toBase(float|int|string $value, ?string $unit, array $customFactors = []): float
    {
        $key = $this->normalizeKey($unit);
        $meta = $this->factorFor($key, $customFactors);
        $base = $this->baseKeyForDimension($meta['dimension']);

        return $this->convert($value, $key, $base, $customFactors);
    }

    public function fromBase(float|int|string $value, ?string $unit, array $customFactors = []): float
    {
        $key = $this->normalizeKey($unit);
        $meta = $this->factorFor($key, $customFactors);
        $base = $this->baseKeyForDimension($meta['dimension']);

        return $this->convert($value, $base, $key, $customFactors);
    }

    private function baseKeyForDimension(string $dimension): string
    {
        return self::DIMENSION_BASES[$dimension]['base'] ?? $dimension;
    }

    public function format(float|int|string $value, ?string $unit = null): string
    {
        $precision = self::precision();
        $num = $this->rounded($value, $precision);

        return trim(rtrim(rtrim(number_format($num, $precision, '.', ''), '0'), '.')) . ($unit ? ' ' . $unit : '');
    }

    public function toDecimal(float|int|string $value): string
    {
        if (is_string($value)) {
            $value = trim($value);
            if (! is_numeric($value)) {
                throw new InvalidArgumentException('Quantity must be numeric.');
            }

            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        // %F avoids the thousands separators of number_format() and stays exact
        // for the magnitudes used by stock/price arithmetic.
        return rtrim(rtrim(sprintf('%.'.self::SCALE.'F', $value), '0'), '.') ?: '0';
    }

    public function rounded(float|int|string $value, ?int $scale = null): float
    {
        $scale = $scale ?? self::precision();
        $decimal = $this->toDecimal($value);

        return (float) bcadd($decimal, '0', $scale);
    }

    /**
     * Resolve a product unit into its canonical selling-unit conversion.
     *
     * @return array{unit:string, factor:float, price:float}
     */
    public function resolveProductUnit(\App\Models\Product $product, ?int $productUnitId = null, ?float $basePrice = null): array
    {
        $basePrice ??= (float) $product->selling_price;
        $baseKey = $this->unitKeyFromProduct($product);

        if ($productUnitId) {
            $pu = $product->productUnits()->with('unit')->find($productUnitId);
            if ($pu) {
                $factor = (float) $pu->conversion_factor;
                $unitKey = $this->normalizeKey($pu->unit?->symbol ?: $pu->unit?->name);

                // If the stored factor is not explicitly given, derive from dimensions
                // when the chosen unit is compatible with the product base.
                if ($factor <= 0) {
                    $factor = $this->factorRatio($unitKey, $baseKey);
                }

                $price = $pu->price !== null && $pu->price !== ''
                    ? (float) $pu->price
                    : $this->rounded($basePrice * $factor, 2);

                return ['unit' => $unitKey ?: $baseKey, 'factor' => $factor, 'price' => $price];
            }
        }

        return ['unit' => $baseKey, 'factor' => 1.0, 'price' => $basePrice];
    }

    public function unitKeyFromProduct(\App\Models\Product $product): string
    {
        $product->loadMissing('unit');
        $symbol = $product->unit?->symbol;
        $name = $product->unit?->name;

        return $this->normalizeKey($symbol ?: $name) ?: 'pc';
    }

    /**
     * Return the factor of one `from` unit in `to` units.
     */
    public function factorRatio(?string $fromUnit, ?string $toUnit, array $customFactors = []): float
    {
        $from = $this->factorFor($this->normalizeKey($fromUnit), $customFactors);
        $to = $this->factorFor($this->normalizeKey($toUnit), $customFactors);

        if ($from['dimension'] !== $to['dimension']) {
            throw new InvalidArgumentException('Incompatible units for conversion.');
        }

        return (float) bcdiv($from['factor'], $to['factor'], self::SCALE);
    }

    /**
     * Seed/update canonical units in the database. Existing custom units are
     * preserved; only missing system units are created.
     */
    public function ensureSystemUnits(): int
    {
        $created = 0;
        foreach (self::DIMENSION_BASES as $dimension => $definition) {
            foreach ($definition['units'] as $key => $factor) {
                $name = match ($key) {
                    'kg' => 'Kilogram',
                    'g' => 'Gram',
                    'mg' => 'Milligram',
                    'l' => 'Litre',
                    'ml' => 'Millilitre',
                    'pc' => 'Piece',
                    'dozen' => 'Dozen',
                    'box' => 'Box',
                    'carton' => 'Carton',
                    default => $key,
                };
                // Check BOTH the symbol and the (unique) name so a pre-existing
                // unit such as "Piece" (symbol pc) is never inserted a second
                // time under an alias (e.g. a "piece" symbol) — that used to
                // hit the units_name_unique index and 500.
                $exists = Unit::whereRaw('LOWER(REPLACE(REPLACE(symbol, " ", ""), "-", "")) = ?', [$key])
                    ->orWhereRaw('LOWER(name) = ?', [strtolower($name)])
                    ->exists();
                if ($exists) {
                    continue;
                }
                Unit::create([
                    'name' => $name,
                    'symbol' => $key,
                    'dimension' => $dimension,
                    'base_factor' => $factor,
                    'is_system' => true,
                    'business_type' => 'grocery',
                ]);
                $created++;
            }
        }

        return $created;
    }

    private function factorFor(string $key, array $customFactors = []): array
    {
        // A caller-supplied custom factor (e.g. 1 carton = 24 pc) overrides the
        // numeric factor but keeps the unit's known dimension, so it converts
        // cleanly against standard units (kg/g, L/ml, pc/dozen/carton).
        $known = $this->knownFactor($key);
        if (isset($customFactors[$key])) {
            return [
                'dimension' => $known['dimension'],
                'factor' => (string) $customFactors[$key],
            ];
        }

        return $known;
    }

    /**
     * Resolve a unit's dimension + factor from the DB (admin-defined units) or
     * the built-in standard table. Unknown units get their own dimension.
     */
    private function knownFactor(string $key): array
    {
        $custom = Unit::whereRaw('LOWER(REPLACE(REPLACE(symbol, " ", ""), "-", "")) = ?', [$key])->first();
        if ($custom && $custom->dimension && (float) $custom->base_factor > 0) {
            return ['dimension' => (string) $custom->dimension, 'factor' => (string) $custom->base_factor];
        }

        foreach (self::DIMENSION_BASES as $dimension => $definition) {
            if (isset($definition['units'][$key])) {
                return ['dimension' => $dimension, 'factor' => $definition['units'][$key]];
            }
        }

        return ['dimension' => 'custom:' . $key, 'factor' => '1'];
    }
}
