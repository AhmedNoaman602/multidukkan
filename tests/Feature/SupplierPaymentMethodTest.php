<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupplierPaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Supplier $supplier;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin    = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
    }

    private function pay(string $method): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->postJson('/api/supplier-payments', [
            'supplier_id' => $this->supplier->id,
            'amount'      => 100,
            'method'      => $method,
        ]);
    }

    public static function moneyMethods(): array
    {
        return array_map(fn ($method) => [$method], ['cash', 'bank_transfer', 'instapay', 'vodafone_cash', 'orange_cash', 'check']);
    }

    #[DataProvider('moneyMethods')]
    public function test_a_supplier_can_be_paid_by_the_same_methods_as_a_customer(string $method): void
    {
        $this->pay($method)->assertCreated();

        $this->assertDatabaseHas('supplier_payments', [
            'tenant_id'   => $this->tenant->id,
            'supplier_id' => $this->supplier->id,
            'method'      => $method,
            'amount'      => 100,
        ]);
    }

    public static function refusedMethods(): array
    {
        return [['credit'], ['return_offset'], ['bitcoin']];
    }

    #[DataProvider('refusedMethods')]
    public function test_internal_and_unknown_methods_are_refused(string $method): void
    {
        $this->pay($method)->assertUnprocessable()->assertJsonValidationErrors('method');

        $this->assertDatabaseCount('supplier_payments', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
    }
}
