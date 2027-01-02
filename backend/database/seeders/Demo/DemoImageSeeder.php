<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Product;
use Illuminate\Support\Facades\Storage;

/**
 * Applies the licensed product images fetched by scripts/fetch_product_images.py
 * (manifest: database/seeders/data/product_image_manifest.json) to the matching
 * seeded products. Only rows whose SKU appears in the manifest are touched, so
 * QA/user-created products are never modified.
 *
 * Manifest entries with match_type "placeholder" are neutral category placeholders
 * (no photograph available): the files are produced by scripts/build_placeholder_images.py
 * and, when missing on a fresh checkout, regenerated here with GD so seeding stays
 * repeatable. A real-photo entry whose file is missing is reported, never faked.
 */
class DemoImageSeeder
{
    private const PLACEHOLDER_PALETTE = [
        'retail' => ['Retail Store', '#FFEDD5', '#C2410C'],
        'grocery' => ['Grocery & Supermarket', '#DCFCE7', '#15803D'],
        'restaurant' => ['Restaurant', '#FEE2E2', '#B91C1C'],
        'bakery' => ['Bakery', '#FEF3C7', '#B45309'],
        'medical' => ['Medical & Pharmacy', '#DBEAFE', '#1D4ED8'],
        'hotel' => ['Hotel & Hospitality', '#EDE9FE', '#6D28D9'],
        'catering' => ['Catering', '#FFE4E6', '#BE123C'],
        'wholesale' => ['Wholesale & Distribution', '#E2E8F0', '#0F766E'],
        'electronics' => ['Electronics', '#E0F2FE', '#0369A1'],
        'garments' => ['Garments & Fashion', '#FCE7F3', '#BE185D'],
        'general' => ['General Store', '#F1F5F9', '#334155'],
    ];

    public function seed(): array
    {
        $manifestPath = database_path('seeders/data/product_image_manifest.json');
        if (! is_file($manifestPath)) {
            return ['applied' => 0, 'missing_file' => 0, 'missing_product' => 0, 'skipped' => 0, 'note' => 'manifest not found'];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            return ['applied' => 0, 'missing_file' => 0, 'missing_product' => 0, 'skipped' => 0, 'note' => 'manifest invalid'];
        }

        $stats = ['applied' => 0, 'missing_file' => 0, 'missing_product' => 0, 'skipped' => 0, 'placeholder_generated' => 0, 'preserved' => 0];

        foreach ($manifest as $entry) {
            $sku = $entry['sku'] ?? null;
            $imagePath = $entry['image_path'] ?? null;
            $type = $entry['business_type'] ?? null;
            if (! $sku || ! $imagePath) {
                $stats['skipped']++;

                continue;
            }

            $product = Product::where('sku', $sku)->where('business_type', $type)->first();
            if (! $product) {
                $stats['missing_product']++;

                continue;
            }

            // Never overwrite an image the account uploaded itself. Seeded images live
            // under products/<vertical>/<SKU>.jpg; user uploads are stored by the
            // product image endpoint at products/<random>.jpg (root of the products dir).
            $current = (string) ($product->image ?? '');
            if ($current !== '' && $current !== $imagePath && ! str_starts_with($current, 'products/'.$type.'/')) {
                $stats['preserved']++;

                continue;
            }

            if (! Storage::disk('public')->exists($imagePath)) {
                $isPlaceholder = ($entry['match_type'] ?? null) === 'placeholder';
                if (! $isPlaceholder || ! $this->generatePlaceholder($entry, $imagePath)) {
                    $stats['missing_file']++;

                    continue;
                }
                $stats['placeholder_generated']++;
            }

            if ($product->image !== $imagePath) {
                $product->image = $imagePath;
                $product->save();
            }
            $stats['applied']++;
        }

        return $stats;
    }

    /**
     * Minimal GD fallback for a neutral category placeholder (used only when the file
     * produced by scripts/build_placeholder_images.py is absent).
     */
    private function generatePlaceholder(array $entry, string $imagePath): bool
    {
        if (! function_exists('imagecreatetruecolor')) {
            return false;
        }

        $type = (string) ($entry['business_type'] ?? 'general');
        [$label, $bgHex, $accentHex] = self::PLACEHOLDER_PALETTE[$type] ?? self::PLACEHOLDER_PALETTE['general'];
        $size = 800;

        $img = imagecreatetruecolor($size, $size);
        $bg = $this->gdColor($img, $bgHex);
        $accent = $this->gdColor($img, $accentHex);
        $white = imagecolorallocate($img, 255, 255, 255);
        $ink = imagecolorallocate($img, 17, 24, 39);
        $muted = imagecolorallocate($img, 107, 114, 128);
        imagefilledrectangle($img, 0, 0, $size, $size, $bg);

        // accent band + card
        imagefilledrectangle($img, 0, 0, $size, 24, $accent);
        imagefilledrectangle($img, 110, 140, 690, 590, $white);
        $font = $this->gdFontPath();
        $category = strtoupper((string) ($entry['category'] ?? 'PRODUCT'));
        $name = (string) ($entry['product_name'] ?? $entry['sku'] ?? '');
        $sku = (string) ($entry['sku'] ?? '');

        if ($font !== null) {
            $this->gdCenteredText($img, $size, 60, 20, $accent, $font, $label);
            $this->gdCenteredText($img, $size, 420, 26, $accent, $font, $category);
            $this->gdCenteredText($img, $size, 500, 34, $ink, $font, $name);
            $this->gdCenteredText($img, $size, 740, 20, $muted, $font, 'SKU '.$sku.' - category image placeholder');
        } else {
            $ascii = static fn (string $s): string => (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
            imagestring($img, 5, 120, 80, $ascii($label), $accent);
            imagestring($img, 5, 120, 440, $ascii($category), $accent);
            imagestring($img, 5, 120, 520, $ascii($name), $ink);
            imagestring($img, 3, 120, 750, 'SKU '.$sku, $muted);
        }

        $absolute = Storage::disk('public')->path($imagePath);
        if (! is_dir(dirname($absolute))) {
            @mkdir(dirname($absolute), 0775, true);
        }
        $ok = imagejpeg($img, $absolute, 88);
        imagedestroy($img);

        return $ok && is_file($absolute);
    }

    private function gdColor(\GdImage $img, string $hex): int
    {
        $hex = ltrim($hex, '#');

        return (int) imagecolorallocate($img, (int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2)));
    }

    private function gdFontPath(): ?string
    {
        $candidates = [
            storage_path('fonts/DejaVuSans-Bold.ttf'),
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            'C:/Windows/Fonts/segoeuib.ttf',
            'C:/Windows/Fonts/arialbd.ttf',
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function gdCenteredText(\GdImage $img, int $canvasWidth, int $y, int $fontSize, int $color, string $font, string $text): void
    {
        $box = imagettfbbox($fontSize, 0, $font, $text);
        if ($box === false) {
            return;
        }
        $width = abs($box[2] - $box[0]);
        imagettftext($img, $fontSize, 0, (int) (($canvasWidth - $width) / 2), $y, $color, $font, $text);
    }
}
