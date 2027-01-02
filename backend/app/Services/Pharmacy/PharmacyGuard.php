<?php

namespace App\Services\Pharmacy;

use App\Models\DrugInteraction;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Support\BusinessType;
use Illuminate\Support\Collection;

/**
 * Pharmacy dispensing safety rules — the single enforcement point for the
 * medical vertical.
 *
 * Every rule is gated by the ACTIVE business type being `medical`, so no other
 * vertical's sale flow is ever affected. The rules are intentionally
 * conservative:
 *
 *  - prescription-only medicines need a valid, verified prescription that
 *    includes the medicine;
 *  - a controlled medicine needs the patient identity + prescriber AND a
 *    prescription that includes it;
 *  - an expired batch is never sold (unless the explicit override setting is
 *    turned off by the admin — `pharmacy_block_expired_sales`);
 *  - a recalled or quarantined lot is never sold;
 *  - an active but unverified prescription requires a pharmacist;
 *  - drug-interaction warnings are surfaced as REFERENCE INFORMATION only and
 *    never block a sale on their own.
 */
class PharmacyGuard
{
    /** Whether the pharmacy safety rules apply to the current request. */
    public static function active(): bool
    {
        return Setting::activeBusinessType() === BusinessType::MEDICAL;
    }

    /**
     * Whether expired stock is blocked from sale. The pharmacy default is
     * strict (block); an admin can relax it via the `pharmacy_block_expired_sales`
     * setting, which is the documented "configured safety rule".
     */
    public static function blocksExpiredSales(): bool
    {
        $stored = Setting::value('pharmacy_block_expired_sales');

        return $stored === null ? true : $stored === '1';
    }

    /**
     * Whether a sale requires a pharmacist to be authorised (the acting user
     * marked as a pharmacist, or an admin). Only enforced when the
     * `pharmacy_require_pharmacist` setting is on (default off so existing
     * installs keep working).
     */
    public static function requiresPharmacist(): bool
    {
        return (string) Setting::value('pharmacy_require_pharmacist', '0') === '1';
    }

    /**
     * Whether the acting user is an authorised pharmacist. An admin/super_owner
     * is always authorised; otherwise the user must carry the `is_pharmacist`
     * flag (set by an admin on the staff record).
     */
    public static function userIsPharmacist(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if (in_array($user->role, ['admin', 'super_owner'], true)) {
            return true;
        }

        return (bool) ($user->is_pharmacist ?? false);
    }

    /**
     * Validate a prescription for dispensing a set of products.
     *
     * Returns a list of human-readable errors (empty when the prescription is
     * valid for the sale). A prescription is valid when it exists, belongs to
     * the active business, has not been rejected, is within its validity window
     * and — when the `pharmacy_require_verified_rx` setting is on — has been
     * verified by a pharmacist.
     *
     * @param array<int, Product> $products
     * @return array<int, string>
     */
    public function validatePrescription(?Prescription $prescription, array $products): array
    {
        $errors = [];

        $needsPrescription = collect($products)->contains(
            fn (Product $p) => (bool) $p->prescription_required || (bool) $p->is_controlled
        );

        if (! $needsPrescription) {
            return $errors;
        }

        if (! $prescription) {
            $errors[] = 'A prescription is required for this medicine.';

            return $errors;
        }

        if ($prescription->verification_status === 'rejected') {
            $errors[] = 'This prescription was rejected and cannot be dispensed.';

            return $errors;
        }

        if ($prescription->valid_until && $prescription->valid_until->isBefore(now()->startOfDay())) {
            $errors[] = 'This prescription has expired (valid until '.$prescription->valid_until->toDateString().').';
        }

        $requireVerified = (string) Setting::value('pharmacy_require_verified_rx', '1') === '1';
        if ($requireVerified && $prescription->verification_status !== 'verified') {
            $errors[] = 'This prescription must be verified by a pharmacist before dispensing.';
        }

        // A prescription that has already been fully dispensed cannot be reused
        // unless an authorised repeat remains.
        if ($prescription->pos_order_id && ! $prescription->canRepeat()) {
            $errors[] = 'This prescription has already been dispensed and has no authorised repeats left.';
        }

        return $errors;
    }

    /**
     * Check that each prescription-required / controlled product on the sale is
     * actually included in the prescription's line items.
     *
     * @param array<int, Product> $products
     * @return array<int, string>
     */
    public function validatePrescriptionCoverage(?Prescription $prescription, array $products): array
    {
        $errors = [];
        if (! $prescription) {
            return $errors;
        }

        $coveredIds = collect($prescription->items ?? [])
            ->map(fn ($it) => (int) ($it['product_id'] ?? 0))
            ->filter()
            ->all();

        foreach ($products as $product) {
            if (($product->prescription_required || $product->is_controlled) && ! in_array((int) $product->id, $coveredIds, true)) {
                $errors[] = "\"{$product->name}\" requires a prescription that includes it.";
            }
        }

        return $errors;
    }

    /**
     * Interaction warnings for the medicines on a sale. Reference information
     * only — the caller surfaces it as a warning and NEVER blocks the sale.
     *
     * @param array<int, Product> $products
     * @return array<int, array{ingredient_a:string,ingredient_b:string,severity:string,description:?string,management:?string,source:?string}>
     */
    public function interactionWarnings(array $products): array
    {
        $ingredients = collect($products)
            ->flatMap(function (Product $p) {
                $names = [];
                if ($p->active_ingredient_id) {
                    $ing = $p->activeIngredient;
                    if ($ing) {
                        $names[] = mb_strtolower(trim($ing->name));
                    }
                }
                if ($p->generic_name) {
                    // Split combination generics ("Paracetamol + Caffeine").
                    foreach (preg_split('/\s*\+\s*/', $p->generic_name) as $part) {
                        $part = mb_strtolower(trim($part));
                        if ($part !== '') {
                            $names[] = $part;
                        }
                    }
                }

                return $names;
            })
            ->unique()
            ->values()
            ->all();

        if (count($ingredients) < 2) {
            return [];
        }

        $warnings = [];
        foreach (DrugInteraction::query()->where(Setting::activeBusinessScope())->get() as $interaction) {
            $a = mb_strtolower(trim($interaction->ingredient_a));
            $b = mb_strtolower(trim($interaction->ingredient_b));
            $pair = ($this->matches($ingredients, $a) && $this->matches($ingredients, $b))
                || ($this->matches($ingredients, $b) && $this->matches($ingredients, $a));

            if ($pair && $a !== $b) {
                $warnings[] = [
                    'ingredient_a' => $interaction->ingredient_a,
                    'ingredient_b' => $interaction->ingredient_b,
                    'severity' => $interaction->severity,
                    'description' => $interaction->description,
                    'management' => $interaction->management,
                    'source' => $interaction->source,
                ];
            }
        }

        return $warnings;
    }

    /**
     * @param array<int, string> $ingredients
     */
    private function matches(array $ingredients, string $needle): bool
    {
        foreach ($ingredients as $ing) {
            if ($ing === $needle || str_contains($ing, $needle) || str_contains($needle, $ing)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reference alternatives for a product (same generic / active ingredient),
     * restricted to the active business. Reference data only.
     *
     * @return Collection<int, Product>
     */
    public function alternativesFor(Product $product): Collection
    {
        $ids = \App\Models\MedicineAlternative::query()
            ->where('product_id', $product->id)
            ->where(Setting::activeBusinessScope())
            ->pluck('alternative_product_id')
            ->all();

        if (empty($ids)) {
            return collect();
        }

        return Product::query()
            ->whereIn('id', $ids)
            ->where(Setting::activeBusinessScope())
            ->where('is_active', true)
            ->get();
    }
}
