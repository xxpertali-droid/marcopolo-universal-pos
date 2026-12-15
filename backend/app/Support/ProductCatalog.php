<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Canonical product catalog for every business vertical.
 *
 * This is the single source of truth for the demo catalog. Each vertical has a
 * dedicated data file in `database/seeders/catalog/<type>.php` that returns
 * exactly 10 categories x 10 products = 100 products. Both the demo seeder and
 * the `products:repair` command read from here, so seeding and repairing can
 * never drift apart.
 *
 * A vertical's catalog is ISOLATED: it contains ONLY that vertical's products
 * (clothing for garments, medicines for medical, …). No vertical falls back to
 * a generic grocery catalog.
 */
class ProductCatalog
{
    /** Directory holding one PHP file per vertical. */
    private const DIR = __DIR__.'/../../database/seeders/catalog';

    /**
     * The full validated catalog for a business type.
     *
     * @return array<int, array{0:string, 1:array<int,array{0:string,1:float,2:int,3:string,4:string,5:array}>}>
     *         list of [categoryName, [ [name, price, stock, unitSymbol, desc, attrs], … x10 ]]
     *
     * @throws InvalidArgumentException when the file is missing or malformed
     */
    public static function catalogFor(string $type): array
    {
        $path = self::pathFor($type);

        if (! is_file($path)) {
            throw new InvalidArgumentException("Product catalog file missing for '{$type}' ({$path}).");
        }

        $catalog = require $path;

        if (! is_array($catalog)) {
            throw new InvalidArgumentException("Product catalog for '{$type}' must return an array.");
        }

        return self::validate($type, $catalog);
    }

    /** All supported verticals (keys of BusinessType::all()). @return list<string> */
    public static function types(): array
    {
        return array_keys(BusinessType::all());
    }

    public static function fileExists(string $type): bool
    {
        return is_file(self::pathFor($type));
    }

    /**
     * True when a catalog entry is a non-inventory service rather than a
     * countable physical good.
     *
     * A service is sold per-head / per-visit / per-hour and never consumes a
     * countable unit, so its on-hand stock is meaningless and it must be
     * excluded from stock validation, stock decrement and low/out-of-stock UI.
     *
     * Discriminator: a per-person/service unit symbol (`pax`, `svc`) seeded
     * with zero catalog stock. Physical per-head consumables (e.g. "Chai (per
     * head)" with stock 200) keep stock tracking — only a genuinely
     * stock-less service is excluded.
     *
     * @param array<int, mixed> $entry a single catalog product row
     */
    public static function isServiceEntry(array $entry): bool
    {
        [, , $stock, $unit] = $entry;

        return (int) $stock === 0 && in_array($unit, ['pax', 'svc'], true);
    }

    /**
     * The unit NAME (e.g. "Kg") for a catalog unit symbol (e.g. "kg") within a
     * vertical, or null when the symbol is not recommended for that vertical.
     */
    public static function unitNameForSymbol(string $type, string $symbol): ?string
    {
        foreach (BusinessType::defaultUnits()[$type] ?? [] as [$name, $sym]) {
            if ($sym === $symbol) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The attribute keys a vertical may carry on a product. Medical additionally
     * permits the two genuine pharmacy-only fields.
     *
     * @return list<string>
     */
    public static function allowedAttrs(string $type): array
    {
        $allowed = BusinessType::productAttributesFor($type);

        if ($type === BusinessType::MEDICAL) {
            $allowed = array_merge($allowed, ['is_controlled', 'prescription_required']);
        }

        return array_values(array_unique($allowed));
    }

    /**
     * Strict structural validation so a malformed catalog fails loudly (repair
     * and seeding refuse to run rather than silently writing bad data).
     *
     * @param array $catalog raw array from the catalog file
     * @return array the same array, normalized/validated
     */
    public static function validate(string $type, array $catalog): array
    {
        if (count($catalog) !== 10) {
            throw new InvalidArgumentException("Catalog '{$type}' must have exactly 10 categories, got ".count($catalog).'.');
        }

        $allowedUnits = array_column(BusinessType::defaultUnits()[$type] ?? [], 1);
        $allowedAttrs = self::allowedAttrs($type);
        $seen = [];

        foreach ($catalog as $ci => [$catName, $products]) {
            if (! is_string($catName) || $catName === '') {
                throw new InvalidArgumentException("Catalog '{$type}' category #".($ci + 1).' has an empty name.');
            }
            if (! is_array($products) || count($products) !== 10) {
                throw new InvalidArgumentException("Catalog '{$type}' category '{$catName}' must have exactly 10 products, got ".(is_array($products) ? count($products) : 'non-array').'.');
            }

            foreach ($products as $pi => $p) {
                if (! is_array($p) || count($p) < 6) {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$catName}' product #".($pi + 1).' is malformed (expected [name, price, stock, unit, desc, attrs]).');
                }
                [$name, $price, $stock, $unit, $desc, $attrs] = $p;

                if (! is_string($name) || trim($name) === '') {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$catName}' product #".($pi + 1).' has an empty name.');
                }
                $key = strtolower($name);
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException("Catalog '{$type}' has a duplicate product name: '{$name}'.");
                }
                $seen[$key] = true;

                if (! is_numeric($price) || (float) $price <= 0) {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$name}' has an invalid price ({$price}).");
                }
                if (! is_numeric($stock) || (int) $stock < 0) {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$name}' has an invalid stock ({$stock}).");
                }
                if (! in_array($unit, $allowedUnits, true)) {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$name}' uses unit '{$unit}' which is not allowed for '{$type}'. Allowed: ".implode(', ', $allowedUnits).'.');
                }
                if (! is_string($desc) || trim($desc) === '') {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$name}' has an empty description.");
                }
                if (! is_array($attrs)) {
                    throw new InvalidArgumentException("Catalog '{$type}' '{$name}' attrs must be an array.");
                }
                foreach ($attrs as $k => $v) {
                    if (! in_array($k, $allowedAttrs, true)) {
                        throw new InvalidArgumentException("Catalog '{$type}' '{$name}' has disallowed attribute '{$k}'. Allowed: ".implode(', ', $allowedAttrs).'.');
                    }
                }
            }
        }

        return $catalog;
    }

    private static function pathFor(string $type): string
    {
        return self::DIR.'/'.$type.'.php';
    }
}
