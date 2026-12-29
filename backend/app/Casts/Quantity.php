<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Quantity cast for fractional-capable stock fields.
 *
 * Whole quantities come back as int (so existing strict `assertSame(4, …)`
 * contracts and integer JSON stay unchanged) while fractional quantities
 * (kg / g / L / ml) come back as float. The value is always rounded to 3
 * decimal places — the precision of every widened quantity column.
 */
class Quantity implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $float = round((float) $value, 3);

        return floor($float) === $float
            ? (int) $float
            : $float;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        $float = round((float) $value, 3);

        return floor($float) === $float ? (int) $float : $float;
    }
}
