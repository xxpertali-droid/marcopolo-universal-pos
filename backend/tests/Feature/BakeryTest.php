<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BakeryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The bakery vertical must be active for the recipes/batch-production
        // module routes to pass their module gate.
        \App\Models\Setting::set('business_type', 'bakery');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-bakery@example.com', 'phone' => '+10000002001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-bakery@example.com', 'phone' => '+10000002002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Bakery', 'slug' => 'bakery']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Cake',
            'sku' => 'BAKE-'.uniqid(),
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_quantity' => 100,
            'low_stock_threshold' => 5,
            'is_active' => true,
        ], $attrs));
    }

    public function test_admin_can_create_recipe_with_ingredients(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'sku' => 'CAKE', 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'sku' => 'FLOUR', 'stock_quantity' => 100]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/recipes', [
                'product_id' => $cake->id,
                'name' => 'Cake Recipe',
                'yield_qty' => 1,
                'cost' => 40,
                'ingredients' => [['product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg']],
            ]);

        $response->assertStatus(201)->assertJsonPath('data.name', 'Cake Recipe');
        $this->assertDatabaseHas('recipes', ['product_id' => $cake->id]);
        $this->assertDatabaseHas('recipe_ingredients', ['recipe_id' => $response->json('data.id')]);
    }

    public function test_production_consumes_ingredients_and_adds_product(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'sku' => 'CAKE2', 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'sku' => 'FLOUR2', 'stock_quantity' => 100]);

        $recipeId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/recipes', [
                'product_id' => $cake->id, 'name' => 'Cake Recipe', 'cost' => 40,
                'ingredients' => [['product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg']],
            ])
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/productions', ['recipe_id' => $recipeId, 'qty_produced' => 3])
            ->assertStatus(201);

        // 3 cakes produced -> cake stock 10+3 = 13; 2kg*3 = 6 flour consumed -> 100-6 = 94.
        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 13]);
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 94]);
        $this->assertDatabaseHas('production_batches', ['recipe_id' => $recipeId, 'qty_produced' => 3]);
    }

    public function test_production_refuses_insufficient_ingredients(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'sku' => 'CAKE3', 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'sku' => 'FLOUR3', 'stock_quantity' => 1]);

        $recipeId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/recipes', [
                'product_id' => $cake->id, 'name' => 'Cake Recipe', 'cost' => 40,
                'ingredients' => [['product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg']],
            ])
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/productions', ['recipe_id' => $recipeId, 'qty_produced' => 3])
            ->assertStatus(422);
    }

    public function test_cashier_cannot_create_recipe(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/recipes', ['product_id' => 1, 'name' => 'X'])
            ->assertStatus(403);
    }
}
