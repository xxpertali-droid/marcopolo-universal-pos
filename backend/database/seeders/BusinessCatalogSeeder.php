<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Support\BusinessType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds a complete, realistic demo catalog for EVERY configured business type.
 *
 * Guarantees per type: 10 categories x 10 products = 100 products.
 *   - 9 configured types => 90 categories, 900 products.
 *
 * Design goals:
 *   - IDEMPOTENT: `updateOrCreate` keyed on a dedicated namespace (slug /
 *     sku / barcode) so re-running never duplicates rows or churns existing
 *     records.
 *   - ISOLATION: every category and product is tagged with its `business_type`,
 *     so the existing server-side scope (`Setting::activeBusinessScope()`)
 *     shows a type's catalog ONLY while that type is active.
 *   - PRESERVE: existing (legacy / manually created / other-demo) records are
 *     never modified or deleted. Only this seeder's own namespaced rows are
 *     inserted or updated.
 *   - REALISM: deterministic, PKR-market prices (purchase < selling), sensible
 *     stock, and business-specific attributes where the products table has a
 *     column for them (generic_name / dosage_strength / expiry_date for
 *     medical, is_weighable / perishable for grocery & bakery,
 *     wholesale_price / min_order_qty for wholesale & catering,
 *     discount_percent for retail).
 *
 * Run standalone: `php artisan db:seed --class=BusinessCatalogSeeder`
 */
class BusinessCatalogSeeder extends Seeder
{
    /**
     * Type => pricing profile. Purchase price range (PKR), sell-through margin
     * multiplier range, whether the type carries a wholesale price, and the
     * units recommended for the type's products.
     *
     * Ranges reflect realistic December-2026 Pakistan (Karachi / major city)
     * market rates — per-unit purchase cost, varied deterministically per
     * product. Margins are business-typical (wholesale is thin, restaurant
     * high, retail moderate), so purchase < selling always holds.
     */
    private const TYPE_CONFIG = [
        'grocery'   => ['prefix' => 'GRC', 'purMin' => 120, 'purMax' => 2400,  'marginMin' => 1.15, 'marginMax' => 1.35, 'wholesale' => true,  'units' => ['Kg', 'Gram', 'Piece', 'Litre', 'Dozen']],
        'restaurant'=> ['prefix' => 'RST', 'purMin' => 120, 'purMax' => 1800,  'marginMin' => 2.00, 'marginMax' => 2.60, 'wholesale' => false, 'units' => ['Portion', 'Plate', 'Piece']],
        'bakery'    => ['prefix' => 'BAK', 'purMin' => 100, 'purMax' => 1800,  'marginMin' => 1.50, 'marginMax' => 1.90, 'wholesale' => true,  'units' => ['Kg', 'Gram', 'Piece', 'Dozen', 'Box']],
        'medical'   => ['prefix' => 'MED', 'purMin' => 60,  'purMax' => 1600,  'marginMin' => 1.20, 'marginMax' => 1.50, 'wholesale' => false, 'units' => ['Tablet', 'Strip', 'Bottle', 'Box', 'Sachet']],
        'hotel'     => ['prefix' => 'HTL', 'purMin' => 100, 'purMax' => 2500,  'marginMin' => 1.40, 'marginMax' => 1.80, 'wholesale' => false, 'units' => ['Piece', 'Box']],
        'catering'  => ['prefix' => 'CAT', 'purMin' => 300, 'purMax' => 5200,  'marginMin' => 1.60, 'marginMax' => 2.20, 'wholesale' => true,  'units' => ['Per Person', 'Plate', 'Tray']],
        'wholesale' => ['prefix' => 'WHL', 'purMin' => 800, 'purMax' => 16000, 'marginMin' => 1.05, 'marginMax' => 1.20, 'wholesale' => true,  'units' => ['Carton', 'Case', 'Piece', 'Kg']],
        'retail'    => ['prefix' => 'RTL', 'purMin' => 150, 'purMax' => 28000, 'marginMin' => 1.30, 'marginMax' => 1.70, 'wholesale' => true,  'units' => ['Piece', 'Box', 'Set']],
        'general'   => ['prefix' => 'GEN', 'purMin' => 100, 'purMax' => 20000, 'marginMin' => 1.20, 'marginMax' => 1.60, 'wholesale' => false, 'units' => ['Piece', 'Unit', 'Service']],
    ];

    /**
     * Well-known Pakistani / common brands, keyed by "business type:category".
     * A product in a branded category is assigned one of the pool's brands
     * deterministically (rotating by product index); categories not listed
     * (menu items, hotel consumables, etc.) stay unbranded. Brands are a
     * shared (global, untagged) attribute, matching the Brand model.
     */
    private const BRAND_POOLS = [
        'grocery:Rice & Grains'   => ['Kernel', 'Matco', 'Falak', 'Sitar'],
        'grocery:Cooking Oils'    => ['Dalda', 'Habib', 'Sufi', 'Banaspati'],
        'grocery:Spices'          => ['National', 'Shan', 'Rafhan'],
        'grocery:Beverages'       => ['Coca-Cola', 'Nestlé', 'Tapal', 'Lipton', 'Shezan', 'Sprite'],
        'grocery:Dairy Products'  => ['Nestlé', 'Olper\'s', 'Millac', 'Nurpur', 'Engro'],
        'grocery:Snacks'          => ['Lays', 'Kolson', 'Peek Freans', 'Sunfeast', 'Slanty'],
        'grocery:Household Items' => ['Surf Excel', 'Rin', 'Lizol', 'Lifebuoy', 'Dettol'],
        'grocery:Personal Care'   => ['Lux', 'Sunsilk', 'Colgate', 'Dove', 'Pantene', 'Lifebuoy'],
        'medical:Pain Relievers'  => ['GSK', 'Pfizer', 'Searle', 'High-Q'],
        'medical:Antibiotics'     => ['Getz Pharma', 'Martin Dow', 'Hilton Pharma', 'Sami Pharma', 'Novartis'],
        'medical:Gastro'          => ['GSK', 'Searle', 'High-Q', 'Getz Pharma'],
        'medical:Allergy & Cold'  => ['GSK', 'Hilton Pharma', 'Searle', 'Sami Pharma'],
        'medical:Vitamins & Supplements' => ['Pfizer', 'Novartis', 'Martin Dow', 'Searle'],
        'medical:Diabetes & BP'   => ['Getz Pharma', 'High-Q', 'Martin Dow', 'Novartis'],
        'medical:Skin Care'       => ['Pfizer', 'GSK', 'Searle', 'High-Q'],
        'medical:Cough & Flu'     => ['GSK', 'Searle', 'Hilton Pharma', 'Sami Pharma'],
        'medical:First Aid'       => ['Bayer', 'GSK', 'Johnson & Johnson'],
        'medical:Eye & Ear'       => ['Novartis', 'Bayer', 'Searle', 'High-Q'],
        'wholesale:Rice & Grains (Bulk)' => ['Kernel', 'Matco', 'Falak', 'Sitar'],
        'wholesale:Cooking Oils (Bulk)'  => ['Dalda', 'Habib', 'Sufi', 'Banaspati'],
        'wholesale:Sugar & Sweets'       => ['Habib', 'Shezan', 'Rafhan'],
        'wholesale:Flour & Atta'         => ['Sunridge', 'Matco', 'Falak', 'Kernel'],
        'wholesale:Beverages (Bulk)'     => ['Coca-Cola', 'Nestlé', 'Tapal', 'Lipton'],
        'wholesale:Snacks & Confectionery' => ['Peek Freans', 'Kolson', 'Lays', 'Sunfeast'],
        'wholesale:Dairy & Frozen (Bulk)' => ['Nestlé', 'Olper\'s', 'Millac', 'Engro'],
        'wholesale:Cleaning & Hygiene (Bulk)' => ['Surf Excel', 'Rin', 'Lizol', 'Lifebuoy'],
        'retail:Men\'s Apparel'   => ['Gul Ahmed', 'Outfitters', 'Khaadi', 'Levi\'s'],
        'retail:Women\'s Apparel' => ['Khaadi', 'Gul Ahmed', 'Sapphire', 'Nishat Linen'],
        'retail:Kids\' Apparel'   => ['Gul Ahmed', 'Khaadi', 'Sapphire'],
        'retail:Footwear'         => ['Bata', 'Hush Puppies', 'Servis', 'Borjan'],
        'retail:Bags & Luggage'   => ['Outfitters', 'Gul Ahmed', 'Khaadi'],
        'retail:Watches & Accessories' => ['Levi\'s', 'Sapphire', 'Outfitters'],
        'retail:Cosmetics & Beauty' => ['Lux', 'Sunsilk', 'Dove', 'L\'Oréal'],
        'retail:Electronics & Gadgets' => ['QMobile', 'Samsung', 'Oppo', 'Vivo'],
        'retail:Home Textiles'    => ['Nishat Linen', 'Gul Ahmed', 'Sapphire', 'Khaadi'],
        'retail:Toys & Games'     => ['Funskool', 'Dora', 'Barbie'],
    ];

    /**
     * Per-category purchase-price range (PKR) for a realistic December-2026
     * Karachi market. Prices vary deterministically within each category's
     * range so a 5kg rice bag is never priced like a soap bar. Falls back to
     * the type-level range for any category not listed.
     */
    private const CATEGORY_PRICE = [
        // grocery
        'grocery:Rice & Grains' => [350, 2600], 'grocery:Cooking Oils' => [800, 4200], 'grocery:Spices' => [120, 600],
        'grocery:Beverages' => [120, 550], 'grocery:Dairy Products' => [150, 900], 'grocery:Snacks' => [60, 250],
        'grocery:Household Items' => [100, 900], 'grocery:Personal Care' => [150, 800], 'grocery:Frozen Foods' => [250, 1200],
        'grocery:Bakery Items' => [120, 500],
        // restaurant
        'restaurant:Burgers' => [180, 450], 'restaurant:Pizza' => [250, 650], 'restaurant:BBQ' => [300, 1200],
        'restaurant:Chinese' => [200, 600], 'restaurant:Pakistani Food' => [400, 1600], 'restaurant:Fast Food' => [100, 400],
        'restaurant:Beverages' => [60, 200], 'restaurant:Desserts' => [80, 300], 'restaurant:Breakfast' => [60, 250],
        'restaurant:Side Orders' => [30, 120],
        // bakery
        'bakery:Cakes' => [900, 2200], 'bakery:Pastries' => [60, 180], 'bakery:Biscuits' => [150, 500],
        'bakery:Bread' => [90, 220], 'bakery:Donuts' => [30, 80], 'bakery:Cupcakes' => [40, 120],
        'bakery:Cookies' => [200, 550], 'bakery:Desserts' => [80, 250], 'bakery:Savory Items' => [60, 180],
        'bakery:Special Orders' => [1500, 4000],
        // medical
        'medical:Pain Relievers' => [60, 180], 'medical:Antibiotics' => [150, 700], 'medical:Gastro' => [80, 300],
        'medical:Allergy & Cold' => [80, 320], 'medical:Vitamins & Supplements' => [100, 500], 'medical:Diabetes & BP' => [120, 700],
        'medical:Skin Care' => [150, 600], 'medical:Cough & Flu' => [80, 350], 'medical:First Aid' => [80, 400],
        'medical:Eye & Ear' => [90, 350],
        // hotel
        'hotel:Housekeeping Supplies' => [60, 400], 'hotel:Bedding & Linen' => [400, 2500], 'hotel:Bathroom Amenities' => [80, 400],
        'hotel:Mini Bar & Snacks' => [40, 200], 'hotel:Guest Services' => [60, 300], 'hotel:Front Office' => [100, 500],
        'hotel:Food & Beverage' => [200, 900], 'hotel:Maintenance' => [100, 1200], 'hotel:Uniform & Linen' => [300, 1500],
        'hotel:Spa & Wellness' => [200, 900],
        // catering
        'catering:Rice & Biryani' => [2500, 5200], 'catering:BBQ & Grills' => [900, 1800], 'catering:Karahi & Curries' => [800, 1600],
        'catering:Breads & Naan' => [30, 90], 'catering:Desserts' => [600, 1400], 'catering:Snacks & Appetizers' => [80, 300],
        'catering:Drinks & Beverages' => [80, 250], 'catering:Raita & Salad' => [200, 500], 'catering:Continental Menu' => [600, 1600],
        'catering:Seafood' => [1200, 3000],
        // wholesale
        'wholesale:Rice & Grains (Bulk)' => [8500, 12000], 'wholesale:Cooking Oils (Bulk)' => [11000, 15000], 'wholesale:Sugar & Sweets' => [12000, 15000],
        'wholesale:Flour & Atta' => [6000, 9000], 'wholesale:Beverages (Bulk)' => [2000, 3500], 'wholesale:Snacks & Confectionery' => [1500, 4000],
        'wholesale:Dairy & Frozen (Bulk)' => [4000, 12000], 'wholesale:Cleaning & Hygiene (Bulk)' => [1000, 5000], 'wholesale:Stationery & General' => [300, 1500],
        'wholesale:Poultry & Meat (Bulk)' => [900, 1800],
        // retail
        'retail:Men\'s Apparel' => [1200, 4000], 'retail:Women\'s Apparel' => [1500, 8000], 'retail:Kids\' Apparel' => [500, 2500],
        'retail:Footwear' => [1500, 6000], 'retail:Bags & Luggage' => [1000, 5000], 'retail:Watches & Accessories' => [1500, 9000],
        'retail:Cosmetics & Beauty' => [300, 2000], 'retail:Electronics & Gadgets' => [3000, 30000], 'retail:Home Textiles' => [1200, 5000],
        'retail:Toys & Games' => [300, 2500],
        // general
        'general:Electronics' => [3000, 30000], 'general:Groceries' => [200, 1500], 'general:Clothing' => [800, 4000],
        'general:Household' => [200, 1500], 'general:Stationery' => [100, 800], 'general:Hardware' => [200, 2000],
        'general:Personal Care' => [150, 800], 'general:Toys & Games' => [300, 2000], 'general:Footwear' => [1200, 5000],
        'general:Services' => [500, 8000],
    ];

    /**
     * Most appropriate unit of measurement per category, so a product's size
     * and unit match its nature (oil in litres, medicine in strips, bread in
     * pieces, wholesale in cartons/cases, catering per person). Falls back to
     * the type's first recommended unit.
     */
    private const CATEGORY_UNIT = [
        'grocery:Rice & Grains' => 'Kg', 'grocery:Cooking Oils' => 'Litre', 'grocery:Spices' => 'Gram',
        'grocery:Beverages' => 'Piece', 'grocery:Dairy Products' => 'Piece', 'grocery:Snacks' => 'Piece',
        'grocery:Household Items' => 'Piece', 'grocery:Personal Care' => 'Piece', 'grocery:Frozen Foods' => 'Kg',
        'grocery:Bakery Items' => 'Piece',
        'restaurant:Burgers' => 'Portion', 'restaurant:Pizza' => 'Portion', 'restaurant:BBQ' => 'Portion',
        'restaurant:Chinese' => 'Portion', 'restaurant:Pakistani Food' => 'Portion', 'restaurant:Fast Food' => 'Portion',
        'restaurant:Beverages' => 'Piece', 'restaurant:Desserts' => 'Piece', 'restaurant:Breakfast' => 'Portion',
        'restaurant:Side Orders' => 'Portion',
        'bakery:Cakes' => 'Kg', 'bakery:Pastries' => 'Piece', 'bakery:Biscuits' => 'Gram',
        'bakery:Bread' => 'Piece', 'bakery:Donuts' => 'Piece', 'bakery:Cupcakes' => 'Piece',
        'bakery:Cookies' => 'Gram', 'bakery:Desserts' => 'Piece', 'bakery:Savory Items' => 'Piece',
        'bakery:Special Orders' => 'Kg',
        'medical:Pain Relievers' => 'Strip', 'medical:Antibiotics' => 'Strip', 'medical:Gastro' => 'Strip',
        'medical:Allergy & Cold' => 'Strip', 'medical:Vitamins & Supplements' => 'Strip', 'medical:Diabetes & BP' => 'Strip',
        'medical:Skin Care' => 'Bottle', 'medical:Cough & Flu' => 'Bottle', 'medical:First Aid' => 'Piece',
        'medical:Eye & Ear' => 'Bottle',
        'hotel:Housekeeping Supplies' => 'Piece', 'hotel:Bedding & Linen' => 'Piece', 'hotel:Bathroom Amenities' => 'Piece',
        'hotel:Mini Bar & Snacks' => 'Piece', 'hotel:Guest Services' => 'Piece', 'hotel:Front Office' => 'Piece',
        'hotel:Food & Beverage' => 'Piece', 'hotel:Maintenance' => 'Piece', 'hotel:Uniform & Linen' => 'Piece',
        'hotel:Spa & Wellness' => 'Piece',
        'catering:Rice & Biryani' => 'Per Person', 'catering:BBQ & Grills' => 'Kg', 'catering:Karahi & Curries' => 'Kg',
        'catering:Breads & Naan' => 'Piece', 'catering:Desserts' => 'Per Person', 'catering:Snacks & Appetizers' => 'Piece',
        'catering:Drinks & Beverages' => 'Piece', 'catering:Raita & Salad' => 'Kg', 'catering:Continental Menu' => 'Per Person',
        'catering:Seafood' => 'Kg',
        'wholesale:Rice & Grains (Bulk)' => 'Kg', 'wholesale:Cooking Oils (Bulk)' => 'Piece', 'wholesale:Sugar & Sweets' => 'Kg',
        'wholesale:Flour & Atta' => 'Kg', 'wholesale:Beverages (Bulk)' => 'Case', 'wholesale:Snacks & Confectionery' => 'Carton',
        'wholesale:Dairy & Frozen (Bulk)' => 'Kg', 'wholesale:Cleaning & Hygiene (Bulk)' => 'Piece', 'wholesale:Stationery & General' => 'Piece',
        'wholesale:Poultry & Meat (Bulk)' => 'Kg',
        'retail:Men\'s Apparel' => 'Piece', 'retail:Women\'s Apparel' => 'Piece', 'retail:Kids\' Apparel' => 'Piece',
        'retail:Footwear' => 'Piece', 'retail:Bags & Luggage' => 'Piece', 'retail:Watches & Accessories' => 'Piece',
        'retail:Cosmetics & Beauty' => 'Piece', 'retail:Electronics & Gadgets' => 'Piece', 'retail:Home Textiles' => 'Piece',
        'retail:Toys & Games' => 'Piece',
        'general:Electronics' => 'Piece', 'general:Groceries' => 'Piece', 'general:Clothing' => 'Piece',
        'general:Household' => 'Piece', 'general:Stationery' => 'Piece', 'general:Hardware' => 'Piece',
        'general:Personal Care' => 'Piece', 'general:Toys & Games' => 'Piece', 'general:Footwear' => 'Piece',
        'general:Services' => 'Service',
    ];

    /** EAN "restricted distribution" base so demo barcodes never clash with
     *  manual/manufacturer codes. */
    private const BARCODE_BASE = 2900000000000;

    private const EMOJI = ['🛒', '🍛', '🎂', '💊', '🛏️', '🍽️', '📦', '👕', '🧺', '🪑'];

    public function run(): void
    {
        $catalog = require __DIR__.'/data/business_catalog.php';

        $counts = ['categories' => 0, 'products' => 0];

        DB::transaction(function () use ($catalog, &$counts) {
            $typeIndex = 0;

            foreach ($catalog as $type => $categories) {
                if (! BusinessType::isValid($type)) {
                    $this->command?->warn("Skipping unknown business type \"{$type}\".");
                    continue;
                }

                $config = self::TYPE_CONFIG[$type];

                foreach ($categories as $catIndex => $categoryDef) {
                    $category = $this->upsertCategory($type, $categoryDef['name'], $catIndex, $typeIndex);

                    foreach ($categoryDef['products'] as $prodIndex => $name) {
                        $this->upsertProduct($type, $config, $category, $categoryDef, $name, $catIndex, $prodIndex, $typeIndex);
                        $counts['products']++;
                    }

                    $counts['categories']++;
                }

                $typeIndex++;
            }
        });

        $this->command?->info(
            sprintf(
                'BusinessCatalogSeeder finished: %d categories, %d products across %d business types.',
                $counts['categories'],
                $counts['products'],
                count($catalog)
            )
        );
    }

    /**
     * Create or update a category, tagged with its business type, keyed on a
     * type-prefixed slug so categories of the same name never collide across
     * business types (the `slug` column is globally unique).
     */
    private function upsertCategory(string $type, string $name, int $catIndex, int $typeIndex): Category
    {
        $slug = Str::slug($type.'-'.$name);

        return Category::updateOrCreate(
            ['slug' => $slug],
            [
                'name' => $name,
                'slug' => $slug,
                'description' => sprintf('%s category — %s', $name, BusinessType::label($type)),
                'business_type' => $type,
            ]
        );
    }

    /**
     * Create or update a product keyed on a type-namespaced SKU, with
     * deterministic PKR pricing and business-specific attributes.
     */
    private function upsertProduct(
        string $type,
        array $config,
        Category $category,
        array $categoryDef,
        string $name,
        int $catIndex,
        int $prodIndex,
        int $typeIndex
    ): Product {
        $sku = sprintf('%s-%02d-%02d', $config['prefix'], $catIndex + 1, $prodIndex + 1);
        $seed = crc32($type.'|'.$category->name.'|'.$name.'|'.$prodIndex);

        // Purchase < Selling, deterministic and varied (never flat/identical).
        // Prices are drawn from the category's realistic 2026 range when one is
        // defined, else the type range, so sizes/weights stay sensible.
        [$purMin, $purMax] = self::CATEGORY_PRICE[$type.':'.$category->name] ?? [$config['purMin'], $config['purMax']];
        $purchase = $this->vary($seed, $purMin, $purMax);
        $margin = $this->varyFloat($seed + 1, $config['marginMin'], $config['marginMax']);
        $selling = max($purchase + 1, (int) round($purchase * $margin));

        $data = [
            'category_id' => $category->id,
            'business_type' => $type,
            'name' => $name,
            'sku' => $sku,
            'barcode' => (string) (self::BARCODE_BASE + $typeIndex * 10000 + $catIndex * 100 + $prodIndex),
            'description' => sprintf('%s — %s (%s)', $name, $category->name, BusinessType::label($type)),
            'emoji' => self::EMOJI[$catIndex % count(self::EMOJI)],
            'purchase_price' => $purchase,
            'selling_price' => $selling,
            'stock_quantity' => $this->vary($seed + 2, 20, 500),
            'low_stock_threshold' => $this->vary($seed + 3, 5, 25),
            'is_active' => true,
        ];

        // Pakistani brand where relevant (shared/global attribute).
        $pool = self::BRAND_POOLS[$type.':'.$category->name] ?? null;
        if ($pool) {
            $data['brand_id'] = $this->ensureBrand($pool[($catIndex + $prodIndex) % count($pool)])->id;
        }

        // Unit of measurement — category-appropriate (oil in litres, medicine
        // in strips, wholesale in cartons/cases), reused as a global unit.
        $unitName = self::CATEGORY_UNIT[$type.':'.$category->name] ?? $config['units'][0];
        $data['unit_id'] = $this->ensureUnit($unitName)->id;

        // Business-specific attributes, only where a column exists.
        $this->applyBusinessAttributes($type, $data, $categoryDef, $seed);

        return Product::updateOrCreate(['sku' => $sku], $data);
    }

    private function applyBusinessAttributes(string $type, array &$data, array $categoryDef, int $seed): void
    {
        switch ($type) {
            case 'grocery':
            case 'bakery':
                $data['is_weighable'] = (bool) ($categoryDef['weighable'] ?? false);
                $data['perishable'] = (bool) ($categoryDef['perishable'] ?? false);
                if ($type === 'grocery' && $data['is_weighable']) {
                    $data['weight_value'] = round($this->varyFloat($seed + 4, 0.25, 5.0), 2);
                }
                // Both grocery and bakery carry a wholesale price for bulk buyers.
                $data['wholesale_price'] = (int) round($data['purchase_price'] * 1.12);
                break;

            case 'medical':
                // generic_name = the drug name (dosage + pack size stripped);
                // dosage_strength = the mg/g/mcg label; expiry 6–24 months out.
                $base = trim((string) preg_replace('/\s*\([^)]*\)$/', '', $data['name']));
                $generic = trim((string) preg_replace('/\s*\d+(?:\.\d+)?\s*(?:mg|g|mcg|iu|ml|%).*/i', '', $base));
                $data['generic_name'] = $generic !== '' ? $generic : $base;
                if (preg_match('/(\d+(?:\.\d+)?\s*(?:mg|g|mcg|iu|ml|%))/i', $base, $m)) {
                    $data['dosage_strength'] = $m[1];
                }
                $data['expiry_date'] = now()->addDays($this->vary($seed + 5, 180, 720))->toDateString();
                $data['perishable'] = true;
                break;

            case 'wholesale':
                $data['wholesale_price'] = (int) round($data['purchase_price'] * 1.08);
                $data['min_order_qty'] = $this->vary($seed + 6, 5, 50);
                $data['is_weighable'] = (bool) ($categoryDef['weighable'] ?? false);
                $data['perishable'] = (bool) ($categoryDef['perishable'] ?? false);
                break;

            case 'catering':
                // per-person / bulk menus price by tray; carry a wholesale (bulk) price.
                $data['wholesale_price'] = (int) round($data['purchase_price'] * 1.25);
                $data['min_order_qty'] = 10;
                $data['is_weighable'] = (bool) ($categoryDef['weighable'] ?? false);
                $data['perishable'] = (bool) ($categoryDef['perishable'] ?? false);
                break;

            case 'retail':
                $data['wholesale_price'] = (int) round($data['purchase_price'] * 1.15);
                $data['discount_percent'] = $this->varyFloat($seed + 7, 5, 15);
                break;

            case 'hotel':
                $data['perishable'] = (bool) ($categoryDef['perishable'] ?? false);
                break;

            case 'restaurant':
                $data['perishable'] = (bool) ($categoryDef['perishable'] ?? false);
                break;

            case 'general':
                $data['is_weighable'] = (bool) ($categoryDef['weighable'] ?? false);
                break;
        }
    }

    /**
     * Reuse a global (untagged) brand; create it on demand so the seeded
     * product has a valid brand_id. Brands are a shared attribute.
     */
    private function ensureBrand(string $name): \App\Models\Brand
    {
        return \App\Models\Brand::firstOrCreate(['name' => $name]);
    }

    /**
     * Reuse a global (untagged) unit of measurement; create it on demand so the
     * seeded product always has a valid unit_id without polluting any business's
     * own unit set.
     */
    private function ensureUnit(string $name): Unit
    {
        return Unit::firstOrCreate(
            ['name' => $name],
            ['symbol' => $this->symbolFor($name), 'business_type' => null]
        );
    }

    private function symbolFor(string $name): string
    {
        foreach (BusinessType::defaultUnits() as $units) {
            foreach ($units as [$unitName, $symbol]) {
                if ($unitName === $name) {
                    return $symbol;
                }
            }
        }

        return strtoupper(Str::substr($name, 0, 3));
    }

    /** Deterministic integer in [min, max] derived from a seed. */
    private function vary(int $seed, int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }

        return $min + (($seed % 100000) % ($max - $min + 1));
    }

    /** Deterministic float in [min, max) with 2-decimal precision. */
    private function varyFloat(int $seed, float $min, float $max): float
    {
        $span = $max - $min;
        if ($span <= 0) {
            return $min;
        }

        $frac = (($seed % 100000) % 1000) / 1000.0;

        return round($min + $frac * $span, 2);
    }
}
