<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentMarkdown;
use App\Models\GarmentSeasonalPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Garments pricing: seasonal price rules and markdown management.
 *
 * Applying a rule writes the discount onto the matched products (or variant) so
 * the POS bills the marked-down price; ending a rule clears only the discount
 * it wrote (a product whose discount was changed in the meantime is left alone).
 */
class GarmentsPricingController extends Controller
{
    use GuardsBusinessType;

    // ---- Seasonal pricing ----------------------------------------------------

    public function seasonalPrices()
    {
        $rows = GarmentSeasonalPrice::with('collection:id,name')
            ->where(Setting::activeBusinessScope())
            ->latest()
            ->get()
            ->map(fn ($r) => array_merge($r->toArray(), ['is_live' => $r->isLive()]));

        return response()->json(['success' => true, 'message' => 'Seasonal prices retrieved', 'data' => $rows]);
    }

    public function storeSeasonalPrice(Request $request)
    {
        $data = $this->validateSeasonalPrice($request);
        $data['business_type'] = Setting::activeBusinessType();
        $rule = GarmentSeasonalPrice::create($data);

        return response()->json(['success' => true, 'message' => 'Seasonal price created', 'data' => $rule], 201);
    }

    public function updateSeasonalPrice(Request $request, GarmentSeasonalPrice $seasonalPrice)
    {
        $this->assertInActiveBusiness($seasonalPrice);
        $seasonalPrice->update($this->validateSeasonalPrice($request, true));

        return response()->json(['success' => true, 'message' => 'Seasonal price updated', 'data' => $seasonalPrice->fresh()]);
    }

    public function destroySeasonalPrice(GarmentSeasonalPrice $seasonalPrice)
    {
        $this->assertInActiveBusiness($seasonalPrice);
        $seasonalPrice->delete();

        return response()->json(['success' => true, 'message' => 'Seasonal price removed']);
    }

    public function applySeasonalPrice(GarmentSeasonalPrice $seasonalPrice)
    {
        $this->assertInActiveBusiness($seasonalPrice);
        $percent = (float) $seasonalPrice->discount_percent;

        $query = Product::where(Setting::activeBusinessScope());
        if ($seasonalPrice->collection_id) {
            $query->where('collection_id', $seasonalPrice->collection_id);
        } elseif ($seasonalPrice->season) {
            $query->where('season', $seasonalPrice->season);
        }
        $count = $query->update(['discount_percent' => $percent]);
        $seasonalPrice->update(['status' => 'active']);

        return response()->json([
            'success' => true,
            'message' => "Seasonal price applied to {$count} product(s)",
            'data' => ['updated' => $count, 'discount_percent' => $percent, 'status' => 'active'],
        ]);
    }

    public function endSeasonalPrice(GarmentSeasonalPrice $seasonalPrice)
    {
        $this->assertInActiveBusiness($seasonalPrice);
        $percent = (float) $seasonalPrice->discount_percent;

        $query = Product::where(Setting::activeBusinessScope())->where('discount_percent', $percent);
        if ($seasonalPrice->collection_id) {
            $query->where('collection_id', $seasonalPrice->collection_id);
        } elseif ($seasonalPrice->season) {
            $query->where('season', $seasonalPrice->season);
        }
        $count = $query->update(['discount_percent' => 0]);
        $seasonalPrice->update(['status' => 'ended']);

        return response()->json([
            'success' => true,
            'message' => "Seasonal price ended ({$count} product(s) restored)",
            'data' => ['updated' => $count, 'status' => 'ended'],
        ]);
    }

    // ---- Markdowns -----------------------------------------------------------

    public function markdowns()
    {
        $rows = GarmentMarkdown::where(Setting::activeBusinessScope())
            ->latest()
            ->get()
            ->map(fn ($r) => array_merge($r->toArray(), ['is_live' => $r->isLive()]));

        return response()->json(['success' => true, 'message' => 'Markdowns retrieved', 'data' => $rows]);
    }

    public function storeMarkdown(Request $request)
    {
        $data = $this->validateMarkdown($request);
        $data['business_type'] = Setting::activeBusinessType();
        $markdown = GarmentMarkdown::create($data);

        return response()->json(['success' => true, 'message' => 'Markdown created', 'data' => $markdown], 201);
    }

    public function updateMarkdown(Request $request, GarmentMarkdown $markdown)
    {
        $this->assertInActiveBusiness($markdown);
        $markdown->update($this->validateMarkdown($request, true));

        return response()->json(['success' => true, 'message' => 'Markdown updated', 'data' => $markdown->fresh()]);
    }

    public function destroyMarkdown(GarmentMarkdown $markdown)
    {
        $this->assertInActiveBusiness($markdown);
        $markdown->delete();

        return response()->json(['success' => true, 'message' => 'Markdown removed']);
    }

    public function applyMarkdown(GarmentMarkdown $markdown)
    {
        $this->assertInActiveBusiness($markdown);
        $percent = (float) $markdown->discount_percent;
        $updated = 0;

        // Product discount writes + rule status flip commit together.
        DB::transaction(function () use ($markdown, $percent, &$updated) {
            if ($markdown->scope === 'variant' && $markdown->variant_id) {
                $variant = ProductVariant::findOrFail($markdown->variant_id);
                $this->assertProductInActiveBusiness($variant->product);
                $variant->update(['discount_percent' => $percent]);
                $updated = 1;
            } else {
                $query = Product::where(Setting::activeBusinessScope());
                match ($markdown->scope) {
                    'product' => $markdown->product_id ? $query->whereKey($markdown->product_id) : null,
                    'category' => $markdown->category_id ? $query->where('category_id', $markdown->category_id) : null,
                    'season' => $markdown->season ? $query->where('season', $markdown->season) : null,
                    'collection' => $markdown->collection_id ? $query->where('collection_id', $markdown->collection_id) : null,
                    'clearance' => $query->where('is_clearance', true),
                    default => null,
                };
                $updated = $query->update(['discount_percent' => $percent]);
            }

            $markdown->update(['status' => 'active']);
        });

        return response()->json([
            'success' => true,
            'message' => "Markdown applied to {$updated} item(s)",
            'data' => ['updated' => $updated, 'discount_percent' => $percent, 'status' => 'active'],
        ]);
    }

    public function endMarkdown(GarmentMarkdown $markdown)
    {
        $this->assertInActiveBusiness($markdown);
        $percent = (float) $markdown->discount_percent;
        $updated = 0;

        if ($markdown->scope === 'variant' && $markdown->variant_id) {
            $variant = ProductVariant::find($markdown->variant_id);
            if ($variant && $variant->product) {
                $this->assertProductInActiveBusiness($variant->product);
            }
        }

        DB::transaction(function () use ($markdown, $percent, &$updated) {
            if ($markdown->scope === 'variant' && $markdown->variant_id) {
                $updated = ProductVariant::whereKey($markdown->variant_id)
                    ->where('discount_percent', $percent)
                    ->update(['discount_percent' => 0]);
            } else {
                $query = Product::where(Setting::activeBusinessScope())->where('discount_percent', $percent);
                match ($markdown->scope) {
                    'product' => $markdown->product_id ? $query->whereKey($markdown->product_id) : null,
                    'category' => $markdown->category_id ? $query->where('category_id', $markdown->category_id) : null,
                    'season' => $markdown->season ? $query->where('season', $markdown->season) : null,
                    'collection' => $markdown->collection_id ? $query->where('collection_id', $markdown->collection_id) : null,
                    'clearance' => $query->where('is_clearance', true),
                    default => null,
                };
                $updated = $query->update(['discount_percent' => 0]);
            }

            $markdown->update(['status' => 'ended']);
        });

        return response()->json([
            'success' => true,
            'message' => "Markdown ended ({$updated} item(s) restored)",
            'data' => ['updated' => $updated, 'status' => 'ended'],
        ]);
    }

    // ---- Helpers -------------------------------------------------------------

    private function validateSeasonalPrice(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'name' => "{$req}|string|max:120",
            'season' => 'nullable|string|max:40',
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'discount_percent' => 'required|numeric|gt:0|lte:90',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => ['nullable', Rule::in(['draft', 'active', 'ended'])],
        ]);
    }

    private function validateMarkdown(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes|required' : 'required';

        $data = $request->validate([
            'name' => "{$req}|string|max:120",
            'scope' => ['required', Rule::in(GarmentMarkdown::SCOPES)],
            'product_id' => 'nullable|integer|exists:products,id',
            'category_id' => 'nullable|integer|exists:categories,id',
            'season' => 'nullable|string|max:40',
            'collection_id' => 'nullable|integer|exists:garment_collections,id',
            'variant_id' => 'nullable|integer|exists:product_variants,id',
            'discount_percent' => 'required|numeric|gt:0|lte:90',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => ['nullable', Rule::in(['draft', 'active', 'ended'])],
            'notes' => 'nullable|string|max:255',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }
        $this->assertCategoryIdInActiveBusiness(isset($data['category_id']) ? (int) $data['category_id'] : null);
        if (! empty($data['variant_id'])) {
            $this->assertProductVariantInActiveBusiness((int) $data['variant_id']);
        }

        return $data;
    }
}
