<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Product;
use App\Models\Recipe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Additive, idempotent ingredient + recipe seeder for the kitchen verticals
 * (restaurant, bakery, catering).
 *
 * Creates real raw-ingredient products (tagged with the vertical, SKU
 * <TOKEN>-ING-NNN) in a dedicated "ingredients" category, then gives every
 * seeded finished product a real recipe whose ingredient lines point at those
 * raw ingredients. Recipe.cost is recomputed from ingredient purchase prices so
 * Recipe::unitCost() / food-cost reports are driven by real data.
 *
 * Existing bogus demo recipes (whose ingredients were finished goods) are
 * corrected in place — only for seeded SKU rows, never for QA/user rows.
 */
class DemoIngredientRecipeSeeder
{
    public const TOKENS = ['restaurant' => 'RST', 'bakery' => 'BAK', 'catering' => 'CAT'];

    private const CATEGORY_NAMES = [
        'restaurant' => 'Kitchen Ingredients',
        'bakery' => 'Bakery Ingredients',
        'catering' => 'Catering Bulk Ingredients',
    ];

    /** Products whose category is a service/package — they do not get a recipe. */
    private const NO_RECIPE_CATEGORIES = [
        'Set Menus', 'Services', 'Wedding Packages', 'Corporate Packages',
    ];

    /** @var array<string, array<string, array{id:int, price:float}>> */
    private array $ingredients = [];

    public function seed(): array
    {
        $stats = [];
        foreach (self::TOKENS as $type => $token) {
            $defs = $this->definitions($type);
            $map = $this->ensureIngredients($type, $token, $defs);
            $this->ingredients[$type] = $map;
            $stats[$type] = $this->seedRecipes($type, $token);
        }

        return $stats;
    }

    // ---------------------------------------------------------------------
    //  Ingredient products
    // ---------------------------------------------------------------------

    /**
     * @param  array<int, array{0:string,1:string,2:string,3:float,4:float,5:float}>  $defs  [key, name, unit, purchase, stock, low]
     * @return array<string, array{id:int, price:float}>
     */
    private function ensureIngredients(string $type, string $token, array $defs): array
    {
        $categoryId = $this->ensureCategory($type, $token);
        $unitIds = DB::table('units')->pluck('id', 'symbol');
        $map = [];

        foreach ($defs as $i => $def) {
            [$key, $name, $unitSymbol, $purchase, $stock, $low] = $def;
            $sku = $token.'-ING-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT);
            $unitId = $unitIds[$unitSymbol] ?? null;

            $product = Product::withTrashed()->where('sku', $sku)->first();
            if (! $product) {
                $product = new Product;
                $product->sku = $sku;
                $product->barcode = $this->uniqueBarcode($type, $i + 1);
                $product->category_id = $categoryId;
                $product->business_type = $type;
                $product->unit_id = $unitId;
                $product->name = $name;
                $product->description = 'Raw ingredient for '.($type).' recipes — stock is consumed by recipe sales and production.';
                $product->purchase_price = $purchase;
                $product->avg_cost = $purchase;
                $product->selling_price = round($purchase * 1.15, 2);
                $product->stock_quantity = $stock;
                $product->tracks_stock = true;
                $product->is_active = true;
                $product->low_stock_threshold = $low;
                $product->is_packaging = false;
                $product->save();
            }

            $map[$key] = ['id' => (int) $product->id, 'price' => (float) $product->purchase_price];
        }

        return $map;
    }

    private function ensureCategory(string $type, string $token): int
    {
        $name = self::CATEGORY_NAMES[$type];
        $existing = DB::table('categories')->where('business_type', $type)->where('name', $name)->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'business_type' => $type,
            'slug' => Str::slug($name).'-'.$token.'-ingredients',
            'description' => 'Raw ingredients tracked for '.$type.' recipes and kitchen inventory.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function uniqueBarcode(string $type, int $seq): string
    {
        $prefix = ['restaurant' => '21', 'bakery' => '22', 'catering' => '23'][$type] ?? '29';
        $candidate = $prefix.str_pad((string) $seq, 11, '0', STR_PAD_LEFT);
        $suffix = 0;
        while (DB::table('products')->where('barcode', $candidate)->exists()) {
            $suffix++;
            $candidate = $prefix.str_pad((string) ($seq + $suffix * 1000), 11, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    // ---------------------------------------------------------------------
    //  Recipes
    // ---------------------------------------------------------------------

    /**
     * @return array{created:int, updated:int, skipped:int}
     */
    private function seedRecipes(string $type, string $token): array
    {
        $products = Product::where('business_type', $type)
            ->whereRaw('sku REGEXP ?', ['^'.$token.'-[0-9]{4}$'])
            ->with('category:id,name')
            ->orderBy('sku')
            ->get();

        $ingredientIds = array_map(fn ($m) => $m['id'], $this->ingredients[$type]);
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($products as $product) {
            if (! $product->tracks_stock || in_array($product->category?->name, self::NO_RECIPE_CATEGORIES, true)) {
                $stats['skipped']++;

                continue;
            }

            $lines = $this->linesFor($type, $product->name);
            $cost = 0.0;
            $rows = [];
            foreach ($lines as [$key, $qty]) {
                if (! isset($this->ingredients[$type][$key])) {
                    throw new \RuntimeException("Unknown ingredient key '{$key}' for {$type} / {$product->name}");
                }
                $ing = $this->ingredients[$type][$key];
                // recipe_ingredients.qty is DECIMAL(10,2): keep tiny spices at
                // the smallest storable quantity instead of rounding to zero.
                $qty = max(0.01, round($qty, 2));
                $cost += $qty * $ing['price'];
                $rows[] = ['id' => $ing['id'], 'qty' => $qty, 'unit' => $this->unitFor($type, $key)];
            }
            $cost = round($cost, 2);

            $recipe = Recipe::where('product_id', $product->id)->orderBy('id')->first();
            $outdated = false;
            if ($recipe) {
                $current = DB::table('recipe_ingredients')->where('recipe_id', $recipe->id)
                    ->orderBy('ingredient_product_id')->pluck('ingredient_product_id')->map(fn ($v) => (int) $v)->all();
                $expected = array_map(fn ($r) => $r['id'], $rows);
                sort($expected);
                $outdated = $current !== $expected;
                // Remove duplicate recipes for the same seeded product.
                Recipe::where('product_id', $product->id)->where('id', '!=', $recipe->id)->delete();
            }

            if (! $recipe) {
                $recipe = Recipe::create([
                    'product_id' => $product->id,
                    'name' => 'Recipe: '.$product->name,
                    'yield_qty' => 1,
                    'cost' => $cost,
                    'shelf_life_days' => $type === 'bakery' ? 3 : 2,
                    'packaging_cost' => $type === 'bakery' ? 15 : 10,
                    'labour_minutes' => 15,
                    'is_active' => true,
                ]);
                $stats['created']++;
            } elseif ($outdated || abs((float) $recipe->cost - $cost) > 0.005) {
                $recipe->update(['cost' => $cost, 'is_active' => true]);
                $stats['updated']++;
            } else {
                $stats['skipped']++;

                continue;
            }

            DB::table('recipe_ingredients')->where('recipe_id', $recipe->id)->delete();
            foreach ($rows as $row) {
                DB::table('recipe_ingredients')->insert([
                    'recipe_id' => $recipe->id,
                    'ingredient_product_id' => $row['id'],
                    'qty' => $row['qty'],
                    'unit' => $row['unit'],
                    'wastage_percent' => 0,
                    'notes' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $stats;
    }

    private function unitFor(string $type, string $key): string
    {
        foreach ($this->definitions($type) as $def) {
            if ($def[0] === $key) {
                return $def[2];
            }
        }

        return 'unit';
    }

    /**
     * @return array<int, array{0:string,1:float}>
     */
    private function linesFor(string $type, string $name): array
    {
        $lower = strtolower($name);

        if ($type === 'bakery') {
            return $this->match($lower, $this->bakeryRules()) ?? [
                ['flour', 0.1], ['sugar', 0.05], ['butter', 0.03], ['eggs', 0.1],
            ];
        }

        if ($type === 'catering') {
            $override = $this->match($lower, $this->cateringOverrides());
            if ($override !== null) {
                return $override;
            }
        }

        $base = $this->match($lower, $this->restaurantRules()) ?? [
            ['chicken', 0.25], ['onion', 0.05], ['tomato', 0.05], ['oil', 0.03], ['garam_masala', 0.005],
        ];

        if ($type === 'catering') {
            $scale = $this->cateringScale($lower);

            return array_map(fn ($l) => [$l[0], round($l[1] * $scale, 3)], $base);
        }

        return $base;
    }

    /**
     * @param  array<int, array{0:string,1:array<int, array{0:string,1:float}>}>  $rules
     * @return array<int, array{0:string,1:float}>|null
     */
    private function match(string $name, array $rules): ?array
    {
        foreach ($rules as [$pattern, $lines]) {
            if (preg_match($pattern, $name)) {
                return $lines;
            }
        }

        return null;
    }

    private function cateringScale(string $name): float
    {
        if (str_contains($name, 'serves 10')) {
            return 10.0;
        }
        if (str_contains($name, '(dozen)')) {
            return preg_match('/naan|roti|chapati|kulcha/', $name) ? 12.0 : 1.5;
        }
        if (str_contains($name, '(kg)')) {
            return 1.2;
        }
        if (preg_match('/karahi|handi|butter chicken|palak chicken|achar gosht|daal makhani/', $name)) {
            return 10.0;
        }
        if (str_contains($name, '(jug)')) {
            return 6.0;
        }

        return 1.0;
    }

    // ---------------------------------------------------------------------
    //  Rule tables
    // ---------------------------------------------------------------------

    /**
     * @return array<int, array{0:string,1:array<int, array{0:string,1:float}>}>
     */
    private function restaurantRules(): array
    {
        return [
            ['/chicken tikka/', [['chicken', 0.45], ['yogurt', 0.08], ['red_chilli', 0.01], ['garam_masala', 0.01], ['lemon', 0.02], ['oil', 0.03]]],
            ['/fish tikka/', [['fish', 0.45], ['yogurt', 0.06], ['red_chilli', 0.01], ['lemon', 0.03], ['oil', 0.02]]],
            ['/mutton seekh kebab/', [['mutton', 0.22], ['onion', 0.05], ['green_chilli', 0.02], ['garam_masala', 0.01], ['oil', 0.02]]],
            ['/seekh kebab/', [['mince_chicken', 0.4], ['onion', 0.05], ['green_chilli', 0.02], ['garam_masala', 0.01], ['oil', 0.02]]],
            ['/malai boti/', [['chicken', 0.45], ['cream', 0.06], ['yogurt', 0.05], ['butter', 0.02], ['garam_masala', 0.01]]],
            ['/beef boti/', [['beef', 0.22], ['yogurt', 0.06], ['red_chilli', 0.01], ['oil', 0.03]]],
            ['/reshmi kebab/', [['mince_chicken', 0.4], ['cream', 0.05], ['paneer', 0.05], ['garam_masala', 0.01]]],
            ['/tandoori chicken/', [['chicken', 0.7], ['yogurt', 0.1], ['red_chilli', 0.015], ['lemon', 0.03], ['oil', 0.03]]],
            ['/bihari kebab/', [['beef', 0.2], ['yogurt', 0.06], ['garam_masala', 0.01], ['oil', 0.03]]],
            ['/chapli kebab/', [['mince_beef', 0.15], ['onion', 0.05], ['tomato', 0.04], ['eggs', 0.08], ['coriander', 0.01], ['oil', 0.03]]],
            ['/mutton karahi/', [['mutton', 0.55], ['tomato', 0.25], ['onion', 0.1], ['ginger', 0.02], ['garlic', 0.015], ['oil', 0.08], ['green_chilli', 0.02], ['garam_masala', 0.01]]],
            ['/beef karahi/', [['beef', 0.65], ['tomato', 0.25], ['onion', 0.1], ['ginger', 0.02], ['garlic', 0.015], ['oil', 0.08], ['green_chilli', 0.02]]],
            ['/white.*karahi/', [['chicken', 0.6], ['yogurt', 0.15], ['cream', 0.05], ['green_chilli', 0.03], ['ginger', 0.02], ['oil', 0.05], ['black_pepper', 0.005]]],
            ['/chicken karahi/', [['chicken', 0.6], ['tomato', 0.25], ['onion', 0.1], ['ginger', 0.02], ['garlic', 0.015], ['oil', 0.07], ['green_chilli', 0.02], ['garam_masala', 0.01]]],
            ['/butter chicken/', [['chicken', 0.55], ['tomato', 0.2], ['butter', 0.05], ['cream', 0.08], ['onion', 0.06], ['ginger', 0.015], ['garlic', 0.015], ['oil', 0.04]]],
            ['/mutton handi/', [['mutton', 0.5], ['tomato', 0.2], ['onion', 0.12], ['yogurt', 0.08], ['ginger', 0.02], ['garlic', 0.015], ['oil', 0.07], ['cream', 0.03]]],
            ['/handi/', [['chicken', 0.6], ['tomato', 0.2], ['onion', 0.12], ['yogurt', 0.08], ['ginger', 0.02], ['garlic', 0.015], ['oil', 0.07], ['cream', 0.03]]],
            ['/achar gosht/', [['mutton', 0.4], ['tomato', 0.2], ['onion', 0.1], ['yogurt', 0.08], ['red_chilli', 0.02], ['oil', 0.08], ['garam_masala', 0.015]]],
            ['/palak/', [['chicken', 0.5], ['spinach', 0.25], ['onion', 0.08], ['tomato', 0.1], ['oil', 0.06], ['garlic', 0.015], ['ginger', 0.015]]],
            ['/daal makhani/', [['moong_daal', 0.15], ['ghee', 0.03], ['tomato', 0.08], ['cream', 0.03], ['onion', 0.04]]],
            ['/vegetable biryani/', [['rice', 0.35], ['carrot', 0.1], ['potato', 0.1], ['capsicum', 0.05], ['yogurt', 0.05], ['onion', 0.1], ['oil', 0.07], ['garam_masala', 0.012]]],
            ['/mutton biryani/', [['mutton', 0.2], ['rice', 0.35], ['onion', 0.1], ['yogurt', 0.06], ['oil', 0.07], ['garam_masala', 0.012], ['red_chilli', 0.01], ['tomato', 0.08]]],
            ['/beef biryani/', [['beef', 0.18], ['rice', 0.35], ['onion', 0.1], ['yogurt', 0.06], ['oil', 0.07], ['garam_masala', 0.012], ['red_chilli', 0.01], ['tomato', 0.08]]],
            ['/biryani/', [['chicken', 0.45], ['rice', 0.35], ['onion', 0.1], ['yogurt', 0.06], ['oil', 0.07], ['garam_masala', 0.012], ['red_chilli', 0.01], ['tomato', 0.08]]],
            ['/mutton pulao/', [['mutton', 0.15], ['rice', 0.35], ['onion', 0.08], ['oil', 0.06], ['cumin', 0.005], ['garam_masala', 0.01]]],
            ['/beef pulao/', [['beef', 0.18], ['rice', 0.35], ['onion', 0.08], ['oil', 0.06], ['cumin', 0.005], ['garam_masala', 0.01]]],
            ['/kabuli pulao/', [['mutton', 0.15], ['rice', 0.35], ['onion', 0.08], ['carrot', 0.05], ['raisins', 0.01], ['oil', 0.06], ['garam_masala', 0.01]]],
            ['/pulao/', [['chicken', 0.45], ['rice', 0.35], ['onion', 0.08], ['oil', 0.06], ['cumin', 0.005], ['garam_masala', 0.01]]],
            ['/zinger/', [['bun', 1], ['chicken', 0.2], ['flour', 0.04], ['mayo', 0.03], ['cabbage', 0.03], ['oil', 0.04], ['ketchup', 0.02]]],
            ['/beef burger/', [['bun', 1], ['mince_beef', 0.18], ['cheddar', 0.03], ['mayo', 0.03], ['ketchup', 0.02], ['oil', 0.02]]],
            ['/chicken burger/', [['bun', 1], ['mince_chicken', 0.18], ['mayo', 0.03], ['cabbage', 0.03], ['oil', 0.02]]],
            ['/loaded fries/', [['potato', 0.3], ['mozzarella', 0.06], ['ketchup', 0.03], ['oil', 0.05], ['chicken', 0.08]]],
            ['/fries/', [['potato', 0.3], ['oil', 0.06], ['salt', 0.002]]],
            ['/shawarma/', [['paratha', 1], ['chicken', 0.22], ['mayo', 0.04], ['cabbage', 0.04], ['ketchup', 0.02]]],
            ['/paratha roll|chicken roll/', [['paratha', 1], ['chicken', 0.2], ['mayo', 0.03], ['onion', 0.03], ['ketchup', 0.02]]],
            ['/club sandwich/', [['bread', 3], ['chicken', 0.15], ['eggs', 0.25], ['cheddar', 0.03], ['mayo', 0.03], ['tomato', 0.04]]],
            ['/mozzarella sticks/', [['mozzarella', 0.15], ['flour', 0.04], ['eggs', 0.1], ['oil', 0.04]]],
            ['/saag|bajra/', [['spinach', 0.25], ['flour', 0.1], ['butter', 0.02]]],
            ['/garlic naan/', [['flour', 0.18], ['yeast', 0.004], ['garlic', 0.02], ['butter', 0.02], ['milk', 0.04]]],
            ['/roghni naan/', [['flour', 0.18], ['yeast', 0.004], ['milk', 0.06], ['butter', 0.03], ['sugar', 0.01]]],
            ['/cheese naan/', [['flour', 0.18], ['yeast', 0.004], ['mozzarella', 0.08], ['butter', 0.02]]],
            ['/peshawari naan/', [['flour', 0.18], ['yeast', 0.004], ['butter', 0.03], ['sugar', 0.02], ['raisins', 0.01], ['coconut', 0.01]]],
            ['/kandahari naan/', [['flour', 0.18], ['yeast', 0.004], ['milk', 0.05], ['cumin', 0.003]]],
            ['/naan|roti|chapati|kulcha/', [['flour', 0.16], ['yeast', 0.004], ['salt', 0.002], ['milk', 0.03], ['butter', 0.01]]],
            ['/beef samosa/', [['flour', 0.06], ['mince_beef', 0.08], ['onion', 0.03], ['oil', 0.04]]],
            ['/samosa/', [['flour', 0.06], ['potato', 0.1], ['onion', 0.03], ['oil', 0.04]]],
            ['/vegetable pakora/', [['gram_flour', 0.08], ['onion', 0.05], ['potato', 0.05], ['oil', 0.05]]],
            ['/pakora/', [['gram_flour', 0.08], ['chicken', 0.1], ['onion', 0.04], ['oil', 0.05]]],
            ['/spring roll/', [['flour', 0.07], ['cabbage', 0.08], ['carrot', 0.05], ['oil', 0.04]]],
            ['/wings/', [['chicken', 0.35], ['flour', 0.05], ['oil', 0.05], ['red_chilli', 0.008], ['ketchup', 0.02]]],
            ['/dahi bhalla/', [['gram_flour', 0.1], ['yogurt', 0.12], ['potato', 0.05], ['onion', 0.03]]],
            ['/onion rings/', [['onion', 0.2], ['flour', 0.07], ['oil', 0.05]]],
            ['/cutlet/', [['chicken', 0.2], ['potato', 0.08], ['eggs', 0.08], ['flour', 0.03], ['oil', 0.04]]],
            ['/gulab jamun/', [['khoya', 0.15], ['flour', 0.04], ['sugar', 0.12], ['rose_syrup', 0.02], ['oil', 0.05]]],
            ['/kheer|firni/', [['milk', 0.35], ['rice', 0.04], ['sugar', 0.05], ['garam_masala', 0.001]]],
            ['/doodh patti|kashmiri chai/', [['milk', 0.3], ['tea', 0.01], ['sugar', 0.03]]],
            ['/lassi/', [['yogurt', 0.2], ['milk', 0.1], ['sugar', 0.03]]],
            ['/cola/', [['soft_drink', 1]]],
            ['/shahi tukray/', [['bread', 2], ['milk', 0.25], ['khoya', 0.05], ['sugar', 0.06], ['cream', 0.03]]],
            ['/zarda/', [['rice', 0.2], ['sugar', 0.08], ['ghee', 0.03], ['food_colour', 0.002], ['raisins', 0.01]]],
            ['/lime soda/', [['soda', 1], ['lemon', 0.06], ['sugar', 0.02]]],
            ['/halwa puri/', [['flour', 0.2], ['semolina', 0.08], ['sugar', 0.08], ['ghee', 0.06], ['chickpeas', 0.1], ['oil', 0.05]]],
            ['/aloo paratha/', [['flour', 0.15], ['potato', 0.15], ['butter', 0.02], ['green_chilli', 0.005]]],
            ['/omelette/', [['eggs', 0.25], ['onion', 0.03], ['tomato', 0.03], ['oil', 0.015]]],
            ['/pancakes/', [['flour', 0.1], ['milk', 0.1], ['eggs', 0.15], ['sugar', 0.02], ['butter', 0.02]]],
            ['/chana chaat/', [['chickpeas', 0.12], ['onion', 0.04], ['tomato', 0.04], ['yogurt', 0.05], ['lemon', 0.02]]],
            ['/nihari/', [['beef', 0.25], ['flour', 0.03], ['ghee', 0.05], ['garam_masala', 0.015], ['red_chilli', 0.01], ['ginger', 0.01]]],
            ['/siri paye|paya/', [['mutton', 0.15], ['ghee', 0.04], ['garam_masala', 0.012], ['flour', 0.02], ['ginger', 0.01]]],
            ['/anda ghotala/', [['eggs', 0.3], ['tomato', 0.08], ['onion', 0.05], ['oil', 0.02]]],
            ['/vegetable chow mein/', [['noodles', 0.15], ['carrot', 0.06], ['cabbage', 0.06], ['capsicum', 0.04], ['soya_sauce', 0.015], ['oil', 0.04]]],
            ['/beef chow mein/', [['noodles', 0.15], ['beef', 0.12], ['cabbage', 0.06], ['capsicum', 0.04], ['carrot', 0.03], ['soya_sauce', 0.015], ['oil', 0.04]]],
            ['/chow mein/', [['noodles', 0.15], ['chicken', 0.12], ['cabbage', 0.06], ['capsicum', 0.04], ['carrot', 0.03], ['soya_sauce', 0.015], ['oil', 0.04]]],
            ['/egg fried rice/', [['rice', 0.25], ['eggs', 0.25], ['carrot', 0.03], ['soya_sauce', 0.01], ['oil', 0.04]]],
            ['/fried rice/', [['rice', 0.25], ['chicken', 0.1], ['eggs', 0.2], ['carrot', 0.03], ['soya_sauce', 0.01], ['oil', 0.04]]],
            ['/manchurian/', [['chicken', 0.3], ['flour', 0.05], ['ketchup', 0.05], ['soya_sauce', 0.02], ['capsicum', 0.05], ['onion', 0.05], ['oil', 0.05]]],
            ['/chili dry/', [['beef', 0.3], ['capsicum', 0.08], ['onion', 0.06], ['soya_sauce', 0.02], ['red_chilli', 0.01], ['oil', 0.05]]],
            ['/broast/', [['chicken', 0.45], ['flour', 0.08], ['oil', 0.08], ['red_chilli', 0.008]]],
            ['/spaghetti|bolognese/', [['pasta', 0.15], ['mince_beef', 0.15], ['tomato', 0.15], ['onion', 0.05], ['garlic', 0.01], ['oil', 0.03]]],
            ['/fajita wrap/', [['wrap', 1], ['chicken', 0.2], ['capsicum', 0.05], ['onion', 0.04], ['ketchup', 0.02], ['oil', 0.02]]],
            ['/platter|thali/', [['chicken', 0.5], ['mutton', 0.15], ['beef', 0.2], ['rice', 0.3], ['flour', 0.1], ['oil', 0.08], ['garam_masala', 0.02], ['chickpeas', 0.05]]],
            ['/mutton.*bowl/', [['rice', 0.25], ['mutton', 0.18], ['onion', 0.04], ['oil', 0.04], ['garam_masala', 0.008]]],
            ['/beef.*bowl/', [['rice', 0.25], ['beef', 0.2], ['onion', 0.04], ['oil', 0.04], ['garam_masala', 0.008]]],
            ['/bowl/', [['rice', 0.25], ['chicken', 0.3], ['onion', 0.04], ['oil', 0.04], ['garam_masala', 0.008]]],
        ];
    }

    /**
     * @return array<int, array{0:string,1:array<int, array{0:string,1:float}>}>
     */
    private function cateringOverrides(): array
    {
        return [
            ['/rooh afza/', [['rose_syrup', 0.3], ['sugar', 0.1], ['soda', 2]]],
            ['/mineral water/', [['water', 12]]],
            ['/cold drinks \(dozen/', [['soft_drink', 12]]],
            ['/soft drinks \(per head/', [['soft_drink', 1]]],
            ['/chai \(per head/', [['tea', 0.005], ['milk', 0.1], ['sugar', 0.02]]],
            ['/kulfi \(dozen/', [['milk', 0.8], ['condensed_milk', 0.2], ['sugar', 0.12], ['pistachio', 0.03]]],
            ['/gajar ka halwa/', [['carrot', 0.5], ['ghee', 0.08], ['sugar', 0.1], ['milk', 0.2], ['khoya', 0.05]]],
            ['/fruit chaat/', [['fruit', 0.4], ['sugar', 0.02], ['lemon', 0.03]]],
            ['/fresh juice \(jug/', [['fruit', 1.0], ['sugar', 0.05]]],
            ['/gulab jamun \(kg/', [['khoya', 0.5], ['flour', 0.15], ['sugar', 0.4], ['rose_syrup', 0.05], ['oil', 0.15]]],
            ['/kheer \(kg/', [['milk', 1.2], ['rice', 0.12], ['sugar', 0.15]]],
            ['/ras malai \(kg/', [['milk', 1.0], ['khoya', 0.3], ['sugar', 0.3], ['cream', 0.15]]],
            ['/jalebi \(kg/', [['flour', 0.4], ['sugar', 0.5], ['ghee', 0.2], ['food_colour', 0.005]]],
            ['/shahi tukray \(kg/', [['bread', 8], ['milk', 0.8], ['khoya', 0.15], ['sugar', 0.2], ['cream', 0.1]]],
            ['/zarda \(kg/', [['rice', 0.5], ['sugar', 0.25], ['ghee', 0.12], ['food_colour', 0.01], ['raisins', 0.04]]],
            ['/barfi \(kg/', [['khoya', 0.6], ['sugar', 0.3], ['milk', 0.2], ['pistachio', 0.03]]],
            ['/doodh patti \(jug/', [['milk', 0.9], ['tea', 0.03], ['sugar', 0.1]]],
            ['/lassi \(jug/', [['yogurt', 0.6], ['milk', 0.3], ['sugar', 0.08]]],
            ['/kashmiri chai \(jug/', [['milk', 0.9], ['tea', 0.025], ['sugar', 0.08]]],
            ['/fresh lime soda \(jug/', [['soda', 4], ['lemon', 0.2], ['sugar', 0.06]]],
            ['/corporate lunch box/', [['rice', 0.2], ['chicken', 0.15], ['flour', 0.05], ['oil', 0.03]]],
            ['/executive lunch box/', [['rice', 0.2], ['chicken', 0.18], ['mutton', 0.05], ['flour', 0.06], ['oil', 0.04]]],
        ];
    }

    /**
     * @return array<int, array{0:string,1:array<int, array{0:string,1:float}>}>
     */
    private function bakeryRules(): array
    {
        return [
            ['/black forest/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['cream', 0.12], ['dark_choc', 0.08], ['cocoa', 0.02]]],
            ['/red velvet/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['cream_cheese', 0.1], ['cream', 0.08], ['cocoa', 0.015], ['red_colour', 0.005]]],
            ['/chocolate fudge/', [['flour', 0.12], ['sugar', 0.12], ['eggs', 0.25], ['butter', 0.07], ['dark_choc', 0.1], ['cocoa', 0.02], ['cream', 0.08]]],
            ['/cheesecake/', [['cream_cheese', 0.2], ['sugar', 0.08], ['eggs', 0.2], ['butter', 0.05], ['flour', 0.03], ['blueberry', 0.05]]],
            ['/lemon drizzle/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['lemon', 0.06], ['icing_sugar', 0.04]]],
            ['/marble cake/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['cocoa', 0.015]]],
            ['/fruit cake/', [['flour', 0.12], ['sugar', 0.09], ['eggs', 0.25], ['butter', 0.06], ['raisins', 0.06], ['fruit', 0.08]]],
            ['/pineapple cake/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['cream', 0.08], ['pineapple', 1]]],
            ['/cupcake/', [['flour', 0.06], ['sugar', 0.05], ['eggs', 0.12], ['butter', 0.03], ['cream', 0.04]]],
            ['/vanilla cake|birthday cake|gift box - cakes/', [['flour', 0.12], ['sugar', 0.1], ['eggs', 0.25], ['butter', 0.06], ['cream', 0.08], ['vanilla', 0.005]]],
            ['/brownie/', [['dark_choc', 0.1], ['butter', 0.07], ['sugar', 0.08], ['eggs', 0.2], ['flour', 0.05], ['cocoa', 0.015]]],
            ['/macaron/', [['almond', 0.08], ['icing_sugar', 0.1], ['eggs', 0.15], ['cream', 0.03], ['red_colour', 0.001]]],
            ['/croissant/', [['puff', 0.12], ['almond', 0.03], ['butter', 0.02]]],
            ['/danish/', [['puff', 0.12], ['cream_cheese', 0.06], ['sugar', 0.02]]],
            ['/apple pie/', [['puff', 0.1], ['apple', 0.12], ['sugar', 0.03], ['butter', 0.02]]],
            ['/custard/', [['milk', 0.2], ['custard', 0.03], ['sugar', 0.03], ['puff', 0.05]]],
            ['/fruit tart/', [['puff', 0.06], ['cream', 0.05], ['fruit', 0.08], ['custard', 0.01]]],
            ['/chocolate pastry/', [['puff', 0.08], ['cream', 0.06], ['dark_choc', 0.03], ['icing_sugar', 0.01]]],
            ['/pastry/', [['puff', 0.08], ['cream', 0.06], ['icing_sugar', 0.01]]],
            ['/muffin/', [['flour', 0.08], ['sugar', 0.05], ['eggs', 0.15], ['butter', 0.04], ['blueberry', 0.03]]],
            ['/shortbread/', [['flour', 0.12], ['butter', 0.08], ['sugar', 0.05]]],
            ['/oatmeal/', [['oats', 0.1], ['flour', 0.06], ['butter', 0.05], ['sugar', 0.05], ['raisins', 0.02]]],
            ['/chocochip|chocolate chip/', [['flour', 0.12], ['butter', 0.06], ['sugar', 0.06], ['eggs', 0.15], ['choc_chips', 0.06]]],
            ['/coconut/', [['flour', 0.1], ['butter', 0.05], ['sugar', 0.05], ['coconut', 0.06], ['eggs', 0.12]]],
            ['/jeera/', [['flour', 0.12], ['butter', 0.05], ['sugar', 0.04], ['cumin', 0.005]]],
            ['/nan khatai/', [['flour', 0.1], ['gram_flour', 0.04], ['ghee', 0.06], ['sugar', 0.05], ['cardamom', 0.002]]],
            ['/digestive/', [['ww_flour', 0.1], ['oats', 0.04], ['butter', 0.05], ['sugar', 0.03], ['brown_sugar', 0.02]]],
            ['/assorted cookies|cookie box/', [['flour', 0.4], ['butter', 0.2], ['sugar', 0.2], ['eggs', 0.4], ['choc_chips', 0.15]]],
            ['/biscuit|butter cookie|glucose|cookies/', [['flour', 0.12], ['butter', 0.06], ['sugar', 0.06], ['eggs', 0.12]]],
            ['/milk rusk/', [['flour', 0.3], ['sugar', 0.08], ['butter', 0.08], ['yeast', 0.006], ['eggs', 0.2], ['milk', 0.1]]],
            ['/rusk/', [['flour', 0.3], ['sugar', 0.08], ['butter', 0.08], ['yeast', 0.006], ['eggs', 0.2]]],
            ['/toast/', [['flour', 0.3], ['sugar', 0.05], ['butter', 0.05], ['yeast', 0.005]]],
            ['/chicken patties/', [['puff', 0.12], ['chicken', 0.1], ['onion', 0.03]]],
            ['/beef patties/', [['puff', 0.12], ['mince', 0.1], ['onion', 0.03]]],
            ['/vegetable patties|patties/', [['puff', 0.12], ['potato', 0.1], ['onion', 0.03]]],
            ['/pizza roll/', [['flour', 0.15], ['yeast', 0.004], ['mozzarella', 0.08], ['pizza_sauce', 0.05], ['chicken', 0.06]]],
            ['/cream roll/', [['puff', 0.08], ['cream', 0.08], ['sugar', 0.03]]],
            ['/dilkush/', [['flour', 0.15], ['yeast', 0.004], ['sugar', 0.05], ['cream', 0.04], ['coconut', 0.03]]],
            ['/cinnamon roll/', [['flour', 0.15], ['yeast', 0.004], ['sugar', 0.05], ['butter', 0.04], ['cinnamon', 0.005]]],
            ['/doughnut/', [['flour', 0.12], ['yeast', 0.004], ['sugar', 0.05], ['oil', 0.05], ['dark_choc', 0.02]]],
            ['/bagels/', [['bread_flour', 0.15], ['yeast', 0.004], ['sugar', 0.01], ['salt', 0.003]]],
            ['/bun/', [['flour', 0.2], ['yeast', 0.005], ['sugar', 0.03], ['butter', 0.03], ['milk', 0.06]]],
            ['/naan/', [['flour', 0.2], ['yeast', 0.004], ['milk', 0.05], ['butter', 0.02]]],
            ['/pita/', [['flour', 0.2], ['yeast', 0.004], ['salt', 0.003], ['oil', 0.01]]],
            ['/brown bread|whole wheat/', [['ww_flour', 0.3], ['yeast', 0.005], ['salt', 0.004], ['honey', 0.02]]],
            ['/sandwich bread|milk bread|french bread|fresh milk bread|bread/', [['flour', 0.3], ['yeast', 0.005], ['milk', 0.08], ['butter', 0.03], ['sugar', 0.02], ['salt', 0.004]]],
            ['/hamper|gift pack|gift box/', [['flour', 0.3], ['butter', 0.15], ['sugar', 0.15], ['dark_choc', 0.1], ['cream', 0.08], ['eggs', 0.3]]],
            ['/pizza/', [['flour', 0.25], ['yeast', 0.005], ['mozzarella', 0.18], ['pizza_sauce', 0.12], ['oil', 0.02]]],
            ['/garlic bread/', [['flour', 0.2], ['yeast', 0.004], ['butter', 0.04], ['garlic', 0.02]]],
            ['/paratha roll|cheese sandwich/', [['bread', 2], ['cheddar', 0.04], ['chicken', 0.1], ['tomato', 0.03]]],
            ['/fresh juice/', [['fruit', 0.3], ['sugar', 0.02]]],
            ['/lassi/', [['milk', 0.2], ['yogurt', 0.15], ['sugar', 0.03]]],
            ['/milkshake/', [['milk', 0.25], ['cream', 0.05], ['sugar', 0.03]]],
            ['/cold coffee/', [['coffee', 0.015], ['milk', 0.2], ['cream', 0.04], ['sugar', 0.03]]],
            ['/coffee/', [['coffee', 0.015], ['milk', 0.1], ['sugar', 0.02]]],
            ['/chai/', [['tea', 0.008], ['milk', 0.12], ['sugar', 0.02]]],
            ['/hot chocolate/', [['milk', 0.25], ['dark_choc', 0.03], ['sugar', 0.02]]],
            ['/iced tea/', [['tea', 0.006], ['sugar', 0.02], ['lemon', 0.03]]],
            ['/lemonade/', [['lemon', 0.08], ['sugar', 0.03]]],
            ['/smoothie/', [['fruit', 0.25], ['milk', 0.1], ['sugar', 0.02]]],
            ['/gulab jamun/', [['khoya', 0.15], ['flour', 0.04], ['sugar', 0.12], ['oil', 0.04]]],
            ['/jalebi/', [['flour', 0.1], ['sugar', 0.12], ['ghee', 0.05], ['red_colour', 0.001]]],
            ['/kheer/', [['milk', 0.3], ['rice', 0.03], ['sugar', 0.04]]],
            ['/ras malai/', [['milk', 0.3], ['khoya', 0.08], ['sugar', 0.08], ['cream', 0.05]]],
            ['/kulfi/', [['milk', 0.25], ['condensed_milk', 0.06], ['sugar', 0.04], ['pistachio', 0.01]]],
            ['/barfi/', [['khoya', 0.15], ['sugar', 0.08], ['milk', 0.05], ['pistachio', 0.01]]],
            ['/rasgulla/', [['milk', 0.3], ['sugar', 0.1], ['lemon', 0.02]]],
            ['/shahi tukray/', [['bread', 2], ['milk', 0.2], ['khoya', 0.04], ['sugar', 0.05], ['cream', 0.03]]],
            ['/zarda/', [['rice', 0.12], ['sugar', 0.06], ['ghee', 0.03], ['raisins', 0.01]]],
            ['/halwa/', [['semolina', 0.1], ['ghee', 0.05], ['sugar', 0.08], ['milk', 0.05]]],
        ];
    }

    // ---------------------------------------------------------------------
    //  Ingredient definitions: [key, name, unit, purchase_price, stock, low]
    // ---------------------------------------------------------------------

    /**
     * @return array<int, array{0:string,1:string,2:string,3:float,4:float,5:float}>
     */
    private function definitions(string $type): array
    {
        return match ($type) {
            'bakery' => $this->bakeryIngredients(),
            'catering' => $this->cateringIngredients(),
            default => $this->restaurantIngredients(),
        };
    }

    private function restaurantIngredients(): array
    {
        return [
            ['chicken', 'Chicken (Fresh, kg)', 'kg', 650, 180, 30],
            ['mutton', 'Mutton (Fresh, kg)', 'kg', 2200, 90, 15],
            ['beef', 'Beef (Fresh, kg)', 'kg', 1400, 110, 20],
            ['fish', 'Fish Fillet (kg)', 'kg', 900, 40, 8],
            ['mince_chicken', 'Chicken Mince (kg)', 'kg', 720, 60, 10],
            ['mince_beef', 'Beef Mince (kg)', 'kg', 1450, 50, 10],
            ['rice', 'Basmati Rice (kg)', 'kg', 380, 220, 40],
            ['flour', 'Wheat Flour (Chakki Atta, kg)', 'kg', 120, 250, 50],
            ['gram_flour', 'Gram Flour (Besan, kg)', 'kg', 280, 60, 10],
            ['oil', 'Cooking Oil (litre)', 'L', 520, 120, 20],
            ['ghee', 'Desi Ghee (kg)', 'kg', 2400, 30, 5],
            ['butter', 'Butter (kg)', 'kg', 1800, 35, 6],
            ['onion', 'Onion (kg)', 'kg', 120, 160, 30],
            ['tomato', 'Tomato (kg)', 'kg', 140, 120, 25],
            ['green_chilli', 'Green Chilli (kg)', 'kg', 200, 25, 5],
            ['ginger', 'Ginger (kg)', 'kg', 400, 20, 4],
            ['garlic', 'Garlic (kg)', 'kg', 450, 20, 4],
            ['yogurt', 'Yogurt (kg)', 'kg', 260, 70, 12],
            ['cream', 'Fresh Cream (litre)', 'L', 600, 30, 6],
            ['milk', 'Milk (litre)', 'L', 220, 120, 25],
            ['eggs', 'Eggs (dozen)', 'doz', 330, 60, 10],
            ['potato', 'Potato (kg)', 'kg', 100, 140, 25],
            ['spinach', 'Spinach (kg)', 'kg', 150, 30, 6],
            ['capsicum', 'Capsicum (kg)', 'kg', 250, 25, 5],
            ['cabbage', 'Cabbage (kg)', 'kg', 90, 35, 7],
            ['carrot', 'Carrot (kg)', 'kg', 110, 35, 7],
            ['lemon', 'Lemon (kg)', 'kg', 250, 20, 4],
            ['paneer', 'Paneer (kg)', 'kg', 1600, 15, 3],
            ['mozzarella', 'Mozzarella Cheese (kg)', 'kg', 2200, 25, 5],
            ['cheddar', 'Cheddar Cheese (kg)', 'kg', 2000, 15, 3],
            ['pasta', 'Spaghetti Pasta (kg)', 'kg', 350, 40, 8],
            ['bread', 'Bread Loaf (pc)', 'pc', 180, 40, 8],
            ['bun', 'Burger Bun (pc)', 'pc', 60, 120, 24],
            ['paratha', 'Paratha (pc)', 'pc', 70, 100, 20],
            ['wrap', 'Tortilla Wrap (pc)', 'pc', 90, 80, 16],
            ['noodles', 'Egg Noodles (kg)', 'kg', 350, 40, 8],
            ['yeast', 'Instant Yeast (kg)', 'kg', 900, 6, 2],
            ['red_chilli', 'Red Chilli Powder (kg)', 'kg', 600, 20, 4],
            ['turmeric', 'Turmeric Powder (kg)', 'kg', 500, 18, 4],
            ['garam_masala', 'Garam Masala (kg)', 'kg', 1200, 15, 3],
            ['cumin', 'Cumin Seeds (kg)', 'kg', 900, 15, 3],
            ['coriander', 'Coriander Seeds (kg)', 'kg', 500, 15, 3],
            ['salt', 'Salt (kg)', 'kg', 60, 60, 10],
            ['sugar', 'Sugar (kg)', 'kg', 150, 100, 20],
            ['tea', 'Tea Leaves (kg)', 'kg', 1500, 25, 5],
            ['soft_drink', 'Soft Drink Bottle 1.5L (pc)', 'pc', 200, 96, 24],
            ['soda', 'Soda Water (pc)', 'pc', 80, 72, 18],
            ['rose_syrup', 'Rose Syrup (bottle)', 'btl', 450, 12, 3],
            ['food_colour', 'Food Colour (bottle)', 'btl', 150, 10, 2],
            ['semolina', 'Semolina (kg)', 'kg', 180, 30, 6],
            ['cornflour', 'Cornflour (kg)', 'kg', 300, 20, 4],
            ['soya_sauce', 'Soya Sauce (litre)', 'L', 350, 15, 3],
            ['vinegar', 'Vinegar (litre)', 'L', 200, 12, 3],
            ['ketchup', 'Tomato Ketchup (kg)', 'kg', 400, 25, 5],
            ['mayo', 'Mayonnaise (kg)', 'kg', 450, 25, 5],
            ['black_pepper', 'Black Pepper (kg)', 'kg', 2200, 8, 2],
            ['khoya', 'Khoya (kg)', 'kg', 1200, 20, 4],
            ['condensed_milk', 'Condensed Milk (kg)', 'kg', 700, 20, 4],
            ['chickpeas', 'Chickpeas (kg)', 'kg', 300, 40, 8],
            ['moong_daal', 'Moong Daal (kg)', 'kg', 260, 35, 7],
            ['chana_daal', 'Chana Daal (kg)', 'kg', 280, 35, 7],
            ['raisins', 'Raisins (kg)', 'kg', 900, 10, 2],
            ['coconut', 'Desiccated Coconut (kg)', 'kg', 900, 10, 2],
        ];
    }

    private function bakeryIngredients(): array
    {
        return [
            ['flour', 'Wheat Flour (Bakery, kg)', 'kg', 120, 300, 60],
            ['bread_flour', 'Bread Flour (kg)', 'kg', 140, 220, 45],
            ['ww_flour', 'Whole Wheat Flour (kg)', 'kg', 135, 150, 30],
            ['sugar', 'Sugar (kg)', 'kg', 150, 180, 35],
            ['brown_sugar', 'Brown Sugar (kg)', 'kg', 220, 60, 12],
            ['icing_sugar', 'Icing Sugar (kg)', 'kg', 240, 60, 12],
            ['eggs', 'Eggs (dozen)', 'doz', 330, 90, 18],
            ['butter', 'Butter (kg)', 'kg', 1800, 70, 12],
            ['margarine', 'Margarine (kg)', 'kg', 900, 40, 8],
            ['ghee', 'Desi Ghee (kg)', 'kg', 2400, 25, 5],
            ['milk', 'Milk (litre)', 'L', 220, 140, 28],
            ['cream', 'Fresh Cream (litre)', 'L', 600, 45, 8],
            ['condensed_milk', 'Condensed Milk (kg)', 'kg', 700, 30, 6],
            ['khoya', 'Khoya (kg)', 'kg', 1200, 30, 6],
            ['dark_choc', 'Dark Chocolate (kg)', 'kg', 1800, 30, 6],
            ['milk_choc', 'Milk Chocolate (kg)', 'kg', 1700, 25, 5],
            ['white_choc', 'White Chocolate (kg)', 'kg', 1900, 15, 3],
            ['cocoa', 'Cocoa Powder (kg)', 'kg', 1400, 15, 3],
            ['baking_powder', 'Baking Powder (kg)', 'kg', 700, 10, 2],
            ['baking_soda', 'Baking Soda (kg)', 'kg', 250, 10, 2],
            ['yeast', 'Instant Yeast (kg)', 'kg', 900, 12, 2],
            ['vanilla', 'Vanilla Essence (bottle)', 'btl', 450, 15, 3],
            ['red_colour', 'Red Food Colour (bottle)', 'btl', 150, 10, 2],
            ['mozzarella', 'Mozzarella Cheese (kg)', 'kg', 2200, 35, 6],
            ['cheddar', 'Cheddar Cheese (kg)', 'kg', 2000, 20, 4],
            ['cream_cheese', 'Cream Cheese (kg)', 'kg', 1600, 18, 4],
            ['chicken', 'Chicken (Fresh, kg)', 'kg', 650, 60, 12],
            ['potato', 'Potato (kg)', 'kg', 100, 60, 12],
            ['mince', 'Beef Mince (kg)', 'kg', 1450, 30, 6],
            ['onion', 'Onion (kg)', 'kg', 120, 70, 14],
            ['tomato', 'Tomato (kg)', 'kg', 140, 50, 10],
            ['capsicum', 'Capsicum (kg)', 'kg', 250, 20, 4],
            ['corn', 'Sweet Corn (kg)', 'kg', 350, 15, 3],
            ['olives', 'Black Olives (jar)', 'pc', 650, 10, 2],
            ['pizza_sauce', 'Pizza Sauce (kg)', 'kg', 500, 20, 4],
            ['ketchup', 'Tomato Ketchup (kg)', 'kg', 400, 20, 4],
            ['almond', 'Almonds (kg)', 'kg', 2400, 15, 3],
            ['pistachio', 'Pistachio (kg)', 'kg', 2800, 10, 2],
            ['raisins', 'Raisins (kg)', 'kg', 900, 15, 3],
            ['coconut', 'Desiccated Coconut (kg)', 'kg', 900, 15, 3],
            ['oats', 'Rolled Oats (kg)', 'kg', 500, 25, 5],
            ['semolina', 'Semolina (kg)', 'kg', 180, 30, 6],
            ['gram_flour', 'Gram Flour (Besan, kg)', 'kg', 280, 20, 4],
            ['honey', 'Honey (kg)', 'kg', 1600, 12, 2],
            ['jam', 'Strawberry Jam (jar)', 'pc', 450, 15, 3],
            ['pineapple', 'Pineapple Tin (pc)', 'pc', 550, 24, 5],
            ['blueberry', 'Blueberry Filling (kg)', 'kg', 2500, 10, 2],
            ['lemon', 'Lemon (kg)', 'kg', 250, 20, 4],
            ['cinnamon', 'Cinnamon Powder (kg)', 'kg', 1800, 8, 2],
            ['cardamom', 'Cardamom (kg)', 'kg', 3000, 5, 1],
            ['cumin', 'Cumin Seeds (kg)', 'kg', 900, 8, 2],
            ['garlic', 'Garlic (kg)', 'kg', 450, 10, 2],
            ['yogurt', 'Yogurt (kg)', 'kg', 260, 20, 4],
            ['salt', 'Salt (kg)', 'kg', 60, 40, 8],
            ['oil', 'Cooking Oil (litre)', 'L', 520, 60, 12],
            ['puff', 'Puff Pastry (kg)', 'kg', 900, 40, 8],
            ['bread', 'Bread Loaf (pc)', 'pc', 180, 30, 6],
            ['rice', 'Basmati Rice (kg)', 'kg', 380, 40, 8],
            ['vermicelli', 'Vermicelli (kg)', 'kg', 400, 15, 3],
            ['tea', 'Tea Leaves (kg)', 'kg', 1500, 10, 2],
            ['coffee', 'Coffee Powder (kg)', 'kg', 2500, 10, 2],
            ['fruit', 'Fresh Fruit (kg)', 'kg', 350, 40, 8],
            ['custard', 'Custard Powder (kg)', 'kg', 600, 10, 2],
            ['apple', 'Apple (kg)', 'kg', 400, 30, 6],
            ['choc_chips', 'Chocolate Chips (kg)', 'kg', 1700, 20, 4],
        ];
    }

    private function cateringIngredients(): array
    {
        return [
            ['chicken', 'Chicken (Bulk, kg)', 'kg', 620, 400, 60],
            ['mutton', 'Mutton (Bulk, kg)', 'kg', 2100, 200, 30],
            ['beef', 'Beef (Bulk, kg)', 'kg', 1350, 250, 40],
            ['fish', 'Fish Fillet (Bulk, kg)', 'kg', 880, 80, 15],
            ['mince_chicken', 'Chicken Mince (Bulk, kg)', 'kg', 690, 120, 20],
            ['mince_beef', 'Beef Mince (Bulk, kg)', 'kg', 1390, 100, 20],
            ['rice', 'Basmati Rice (Bulk, kg)', 'kg', 350, 600, 100],
            ['flour', 'Wheat Flour (Bulk, kg)', 'kg', 110, 500, 100],
            ['gram_flour', 'Gram Flour (Bulk, kg)', 'kg', 260, 100, 20],
            ['oil', 'Cooking Oil (Bulk, litre)', 'L', 490, 300, 50],
            ['ghee', 'Desi Ghee (Bulk, kg)', 'kg', 2300, 60, 10],
            ['butter', 'Butter (Bulk, kg)', 'kg', 1750, 50, 10],
            ['onion', 'Onion (Bulk, kg)', 'kg', 110, 400, 70],
            ['tomato', 'Tomato (Bulk, kg)', 'kg', 130, 300, 60],
            ['green_chilli', 'Green Chilli (Bulk, kg)', 'kg', 190, 50, 10],
            ['ginger', 'Ginger (Bulk, kg)', 'kg', 380, 40, 8],
            ['garlic', 'Garlic (Bulk, kg)', 'kg', 430, 40, 8],
            ['yogurt', 'Yogurt (Bulk, kg)', 'kg', 245, 150, 25],
            ['cream', 'Fresh Cream (Bulk, litre)', 'L', 570, 60, 12],
            ['milk', 'Milk (Bulk, litre)', 'L', 205, 300, 60],
            ['eggs', 'Eggs (Bulk, dozen)', 'doz', 315, 120, 20],
            ['potato', 'Potato (Bulk, kg)', 'kg', 95, 300, 50],
            ['spinach', 'Spinach (Bulk, kg)', 'kg', 140, 60, 12],
            ['capsicum', 'Capsicum (Bulk, kg)', 'kg', 235, 50, 10],
            ['cabbage', 'Cabbage (Bulk, kg)', 'kg', 85, 60, 12],
            ['carrot', 'Carrot (Bulk, kg)', 'kg', 100, 80, 15],
            ['lemon', 'Lemon (Bulk, kg)', 'kg', 235, 40, 8],
            ['paneer', 'Paneer (Bulk, kg)', 'kg', 1550, 30, 6],
            ['mozzarella', 'Mozzarella Cheese (Bulk, kg)', 'kg', 2100, 40, 8],
            ['cheddar', 'Cheddar Cheese (Bulk, kg)', 'kg', 1950, 20, 4],
            ['pasta', 'Pasta (Bulk, kg)', 'kg', 330, 60, 12],
            ['bread', 'Bread (Bulk, pc)', 'pc', 170, 100, 20],
            ['bun', 'Burger Bun (Bulk, pc)', 'pc', 55, 200, 40],
            ['paratha', 'Paratha (Bulk, pc)', 'pc', 65, 150, 30],
            ['wrap', 'Tortilla Wrap (Bulk, pc)', 'pc', 85, 100, 20],
            ['noodles', 'Egg Noodles (Bulk, kg)', 'kg', 330, 60, 12],
            ['yeast', 'Instant Yeast (Bulk, kg)', 'kg', 870, 10, 2],
            ['red_chilli', 'Red Chilli Powder (Bulk, kg)', 'kg', 570, 35, 7],
            ['turmeric', 'Turmeric Powder (Bulk, kg)', 'kg', 475, 30, 6],
            ['garam_masala', 'Garam Masala (Bulk, kg)', 'kg', 1140, 25, 5],
            ['cumin', 'Cumin Seeds (Bulk, kg)', 'kg', 860, 25, 5],
            ['coriander', 'Coriander Seeds (Bulk, kg)', 'kg', 475, 25, 5],
            ['salt', 'Salt (Bulk, kg)', 'kg', 55, 150, 30],
            ['sugar', 'Sugar (Bulk, kg)', 'kg', 140, 250, 50],
            ['tea', 'Tea Leaves (Bulk, kg)', 'kg', 1420, 40, 8],
            ['soft_drink', 'Soft Drink Bottle (pc)', 'pc', 190, 240, 48],
            ['water', 'Mineral Water Bottle (pc)', 'pc', 90, 300, 60],
            ['soda', 'Soda Water (pc)', 'pc', 75, 120, 24],
            ['rose_syrup', 'Rose Syrup (bottle)', 'btl', 430, 24, 6],
            ['food_colour', 'Food Colour (bottle)', 'btl', 140, 15, 3],
            ['semolina', 'Semolina (Bulk, kg)', 'kg', 170, 60, 12],
            ['cornflour', 'Cornflour (Bulk, kg)', 'kg', 285, 30, 6],
            ['soya_sauce', 'Soya Sauce (Bulk, litre)', 'L', 330, 25, 5],
            ['vinegar', 'Vinegar (Bulk, litre)', 'L', 190, 20, 4],
            ['ketchup', 'Tomato Ketchup (Bulk, kg)', 'kg', 380, 40, 8],
            ['mayo', 'Mayonnaise (Bulk, kg)', 'kg', 430, 40, 8],
            ['black_pepper', 'Black Pepper (Bulk, kg)', 'kg', 2100, 12, 3],
            ['khoya', 'Khoya (Bulk, kg)', 'kg', 1150, 40, 8],
            ['condensed_milk', 'Condensed Milk (Bulk, kg)', 'kg', 670, 40, 8],
            ['chickpeas', 'Chickpeas (Bulk, kg)', 'kg', 285, 80, 16],
            ['moong_daal', 'Moong Daal (Bulk, kg)', 'kg', 250, 70, 14],
            ['chana_daal', 'Chana Daal (Bulk, kg)', 'kg', 265, 60, 12],
            ['raisins', 'Raisins (Bulk, kg)', 'kg', 860, 20, 4],
            ['coconut', 'Desiccated Coconut (Bulk, kg)', 'kg', 860, 20, 4],
            ['pistachio', 'Pistachio (Bulk, kg)', 'kg', 2700, 15, 3],
            ['fruit', 'Fresh Fruit (Bulk, kg)', 'kg', 330, 120, 24],
        ];
    }
}
