<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
    }

    private function product(?string $description): Product
    {
        return Product::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'sku'         => 'PRD-1',
            'description' => $description,
        ]);
    }

    private function updatePayload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'name'       => $product->name,
            'sku'        => $product->sku,
            'price'      => $product->price,
            'cost_price' => $product->cost_price,
            'unit'       => $product->unit,
        ], $overrides);
    }

    public function test_creating_a_product_saves_and_returns_its_description(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/api/products', [
            'name'        => 'Hammer',
            'sku'         => 'HMR-1',
            'price'       => 50,
            'cost_price'  => 30,
            'unit'        => 'pcs',
            'description' => 'Steel claw hammer, 500 g',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.description', 'Steel claw hammer, 500 g');

        $this->assertDatabaseHas('products', [
            'tenant_id'   => $this->tenant->id,
            'sku'         => 'HMR-1',
            'description' => 'Steel claw hammer, 500 g',
        ]);
    }

    public function test_updating_a_product_saves_its_description(): void
    {
        $product = $this->product(null);

        $this->actingAs($this->admin)
            ->putJson("/api/products/{$product->id}", $this->updatePayload($product, ['description' => 'Fits M8 bolts']))
            ->assertOk()
            ->assertJsonPath('data.description', 'Fits M8 bolts');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'description' => 'Fits M8 bolts']);
    }

    public function test_a_description_can_be_cleared(): void
    {
        $product = $this->product('Old text');

        $this->actingAs($this->admin)
            ->putJson("/api/products/{$product->id}", $this->updatePayload($product, ['description' => '']))
            ->assertOk();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'description' => null]);
    }

    public function test_a_too_long_description_is_rejected(): void
    {
        $product = $this->product('Old text');

        $this->actingAs($this->admin)
            ->putJson("/api/products/{$product->id}", $this->updatePayload($product, ['description' => str_repeat('a', 1001)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'description' => 'Old text']);
    }
}
