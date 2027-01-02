<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@img.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'img-cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Img Item', 'sku' => 'IMG-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 5, 'purchase_price' => 2, 'stock_quantity' => 10,
            'low_stock_threshold' => 2, 'is_active' => true,
        ]);
    }

    public function test_admin_can_upload_and_persist_product_image(): void
    {
        Storage::fake('public');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $p = $this->product();

        $this->postJson("/api/v1/products/{$p->id}/image", [
            'image' => UploadedFile::fake()->image('photo.png', 100, 100),
        ])->assertStatus(200)->assertJsonPath('success', true);

        $fresh = $p->fresh();
        $this->assertNotNull($fresh->image);
        $this->assertStringContainsString('products/', $fresh->image);
        Storage::disk('public')->assertExists($fresh->image);
        $this->assertStringContainsString('/storage/', $fresh->image_url);
    }

    public function test_image_upload_rejects_non_image_file(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $p = $this->product();

        $this->postJson("/api/v1/products/{$p->id}/image", [
            'image' => UploadedFile::fake()->create('doc.txt', 100),
        ])->assertStatus(422);
    }

    public function test_replacing_image_deletes_the_old_file(): void
    {
        Storage::fake('public');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $p = $this->product();
        $p->update(['image' => 'products/old.png']);
        Storage::disk('public')->put('products/old.png', 'x');

        $this->postJson("/api/v1/products/{$p->id}/image", [
            'image' => UploadedFile::fake()->image('new.png', 100, 100),
        ])->assertStatus(200);

        $this->assertNotSame('products/old.png', $p->fresh()->image);
        Storage::disk('public')->assertMissing('products/old.png');
    }

    public function test_admin_can_remove_product_image(): void
    {
        Storage::fake('public');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $p = $this->product();
        $p->update(['image' => 'products/test.png']);
        Storage::disk('public')->put('products/test.png', 'x');

        $this->deleteJson("/api/v1/products/{$p->id}/image")
            ->assertStatus(200)->assertJsonPath('success', true);

        $this->assertNull($p->fresh()->image);
        Storage::disk('public')->assertMissing('products/test.png');
    }

    public function test_cashier_cannot_manage_product_images(): void
    {
        $cashier = $this->user('cashier');
        Sanctum::actingAs($cashier);
        $p = $this->product();

        $this->postJson("/api/v1/products/{$p->id}/image", [
            'image' => UploadedFile::fake()->image('photo.png'),
        ])->assertStatus(403);
        $this->deleteJson("/api/v1/products/{$p->id}/image")->assertStatus(403);
    }

    public function test_unauthenticated_cannot_manage_product_images(): void
    {
        $p = $this->product();
        $this->postJson("/api/v1/products/{$p->id}/image")->assertStatus(401);
        $this->deleteJson("/api/v1/products/{$p->id}/image")->assertStatus(401);
    }
}
