<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerHistoryPagesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Customer $customer;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->admin    = $this->adminOf($this->tenant);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    public function test_a_customers_history_comes_in_pages_of_ten_newest_first(): void
    {
        $ids = $this->entries(12, $this->ofCustomer($this->customer));
        $this->entries(1, $this->ofCustomer(Customer::factory()->create(['tenant_id' => $this->tenant->id])));
        $this->entries(1, $this->ofSupplier($this->supplier));

        $this->assertPagesAre("/api/customers/{$this->customer->id}/ledger", array_reverse($ids));
    }

    public function test_a_suppliers_history_comes_in_pages_of_ten_newest_first(): void
    {
        $ids = $this->entries(12, $this->ofSupplier($this->supplier));
        $this->entries(1, $this->ofSupplier(Supplier::factory()->create(['tenant_id' => $this->tenant->id])));
        $this->entries(1, $this->ofCustomer($this->customer));

        $this->assertPagesAre("/api/suppliers/{$this->supplier->id}/ledger", array_reverse($ids));
    }

    public function test_entries_saved_at_the_same_moment_are_never_skipped_or_repeated(): void
    {
        $this->freezeTime();
        $customerIds = $this->entries(12, $this->ofCustomer($this->customer), minutesApart: 0);
        $supplierIds = $this->entries(12, $this->ofSupplier($this->supplier), minutesApart: 0);

        $this->assertPagesAre("/api/customers/{$this->customer->id}/ledger", array_reverse($customerIds));
        $this->assertPagesAre("/api/suppliers/{$this->supplier->id}/ledger", array_reverse($supplierIds));
    }

    public function test_an_empty_history_is_one_empty_page(): void
    {
        foreach (["customers/{$this->customer->id}", "suppliers/{$this->supplier->id}"] as $path) {
            $this->actingAs($this->admin)->getJson("/api/{$path}/ledger")->assertOk()
                ->assertJsonPath('history', [])
                ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'total' => 0]);
        }
    }

    public function test_another_shop_cannot_read_it(): void
    {
        $this->entries(1, $this->ofCustomer($this->customer));
        $this->entries(1, $this->ofSupplier($this->supplier));
        $stranger = $this->adminOf(Tenant::factory()->create());

        foreach (["customers/{$this->customer->id}", "suppliers/{$this->supplier->id}"] as $path) {
            $this->actingAs($stranger)->getJson("/api/{$path}/ledger")->assertNotFound();
        }
    }

    public function test_the_summaries_no_longer_carry_the_history(): void
    {
        foreach (["customers/{$this->customer->id}", "suppliers/{$this->supplier->id}"] as $path) {
            $this->actingAs($this->admin)->getJson("/api/{$path}/summary")->assertOk()->assertJsonMissingPath('history');
        }
    }

    private function adminOf(Tenant $tenant): User
    {
        return User::factory()->create(['tenant_id' => $tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
    }

    private function ofCustomer(Customer $customer): array
    {
        return ['customer_id' => $customer->id, 'type' => 'PAYMENT'];
    }

    private function ofSupplier(Supplier $supplier): array
    {
        return ['entity_type' => 'supplier', 'entity_id' => $supplier->id, 'type' => 'SUPPLIER_PAYMENT'];
    }

    /** Ids of the new entries, oldest first. */
    private function entries(int $count, array $owner, int $minutesApart = 1): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            if ($minutesApart > 0) {
                $this->travel($minutesApart)->minutes();
            }
            $ids[] = LedgerEntry::create($owner + ['tenant_id' => $this->tenant->id, 'amount' => $i, 'description' => "Entry {$i}"])->id;
        }

        return $ids;
    }

    private function assertPagesAre(string $url, array $expectedIds): void
    {
        foreach (array_chunk($expectedIds, 10) as $index => $ids) {
            $page = $this->actingAs($this->admin)->getJson("{$url}?page=".($index + 1))->assertOk()
                ->assertJsonPath('meta', ['current_page' => $index + 1, 'last_page' => 2, 'total' => count($expectedIds)]);

            $this->assertSame($ids, array_column($page->json('history'), 'id'));
        }
    }
}
