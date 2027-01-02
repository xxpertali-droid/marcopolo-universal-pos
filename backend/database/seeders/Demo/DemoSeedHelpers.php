<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Shared idempotent-insert helpers for the additive demo enrichment seeders.
 * Every helper keys on a natural identifier so rerunning never duplicates rows.
 */
trait DemoSeedHelpers
{
    /**
     * Insert a row only when no row matches $where. Returns the row id.
     *
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $values
     */
    protected function ensure(string $table, array $where, array $values = []): int
    {
        $existing = DB::table($table)->where($where)->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $now = now();
        $payload = $values + $where;
        if (! array_key_exists('created_at', $payload)) {
            $payload['created_at'] = $now;
        }
        if (! array_key_exists('updated_at', $payload)) {
            $payload['updated_at'] = $now;
        }

        return (int) DB::table($table)->insertGetId($payload);
    }

    protected function adminId(string $type): int
    {
        return (int) (DB::table('users')->where('email', $type.'.admin@demo.marcopolo.pk')->value('id')
            ?? DB::table('users')->where('business_type', $type)->where('role', 'admin')->value('id')
            ?? 1);
    }

    protected function demoUserId(string $type, string $key): ?int
    {
        $id = DB::table('users')->where('email', str_replace('_', '.', $key).'.'.$type.'@demo.marcopolo.pk')->value('id');

        return $id ? (int) $id : null;
    }

    /** @return Collection<int, Product> keyed by sku */
    protected function seededProducts(string $type, string $token): Collection
    {
        return Product::where('business_type', $type)
            ->whereRaw('sku REGEXP ?', ['^'.$token.'-[0-9]{4}$'])
            ->orderBy('sku')
            ->get()
            ->keyBy('sku');
    }

    protected function productBySku(string $type, string $token, string $sku): ?Product
    {
        return Product::where('business_type', $type)->where('sku', $sku)->first();
    }

    /** @return Collection<int, object> */
    protected function customersOf(string $type): Collection
    {
        return DB::table('customers')->where('business_type', $type)->orderBy('id')->get();
    }

    /** @return Collection<int, object> */
    protected function suppliersOf(string $type): Collection
    {
        return DB::table('suppliers')->where('business_type', $type)->orderBy('id')->get();
    }

    protected function branchId(): int
    {
        return (int) DB::table('branches')->orderBy('id')->value('id');
    }

    protected function secondBranchId(): int
    {
        return (int) (DB::table('branches')->orderBy('id')->skip(1)->value('id') ?: $this->branchId());
    }

    protected function seedPhone(int $n): string
    {
        return '+92310'.str_pad((string) $n, 7, '0', STR_PAD_LEFT);
    }

    protected function ensureBrand(string $name): int
    {
        $existing = DB::table('brands')->where('name', $name)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('brands')->insertGetId([
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
