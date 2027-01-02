<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Database\Seeder;

/**
 * Additive, idempotent demo enrichment for ALL supported business verticals.
 *
 * Unlike BusinessTypeDemoSeeder (which wipes and reseeds), this seeder never
 * deletes or truncates existing business data, never overwrites existing users
 * and never touches the super_owner. Every row it creates is keyed on a natural
 * identifier so it can be run repeatedly with the same result.
 *
 * Usage:
 *   php artisan demo:enrich                 # everything
 *   php artisan demo:enrich --only=accounts # one section (comma separated)
 */
class DemoEnrichmentSeeder extends Seeder
{
    public const SECTIONS = ['accounts', 'ingredients', 'verticals', 'expansion', 'images', 'avatars', 'branch_stock'];

    public function run(?array $only = null): array
    {
        $sections = $only ? array_values(array_intersect(self::SECTIONS, $only)) : self::SECTIONS;
        $summary = [];

        if (in_array('accounts', $sections, true)) {
            (new DemoAccountSeeder)->seed();
            $summary['accounts'] = 'ok';
        }
        if (in_array('ingredients', $sections, true)) {
            $summary['ingredients'] = (new DemoIngredientRecipeSeeder)->seed();
        }
        if (in_array('verticals', $sections, true)) {
            $summary['verticals'] = (new DemoVerticalSeeder)->seed();
        }
        if (in_array('expansion', $sections, true)) {
            $summary['expansion'] = (new DemoVerticalExpansionSeeder)->seed();
        }
        if (in_array('images', $sections, true)) {
            $summary['images'] = (new DemoImageSeeder)->seed();
        }
        if (in_array('avatars', $sections, true)) {
            $summary['avatars'] = (new DemoAvatarSeeder)->seed();
        }
        if (in_array('branch_stock', $sections, true)) {
            $summary['branch_stock'] = (new DemoBranchStockSeeder)->seed();
        }

        return $summary;
    }
}
