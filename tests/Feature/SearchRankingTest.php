<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Typing the start of a name puts the names that start with it first: «حس» shows حسن
// before محمد حسن, even when محمد حسن has the lower code.
class SearchRankingTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->admin  = User::factory()->create(['tenant_id' => $this->tenant->id, 'store_id' => null, 'role' => 'tenant_admin']);
    }

    private function customers(array $names): void
    {
        foreach ($names as $code => $name) {
            Customer::factory()->create(['tenant_id' => $this->tenant->id, 'code' => $code, 'name' => $name, 'area' => null]);
        }
    }

    private function suppliers(array $names): void
    {
        foreach ($names as $code => $name) {
            Supplier::factory()->create(['tenant_id' => $this->tenant->id, 'code' => $code, 'name' => $name, 'area' => null]);
        }
    }

    private function names(string $url, string $path = 'data'): array
    {
        return collect($this->actingAs($this->admin)->getJson($url)->assertOk()->json($path))->pluck('name')->all();
    }

    public function test_the_customer_picker_shows_a_name_that_starts_with_the_letters_first(): void
    {
        $this->customers(['C-1' => 'محمد حسن', 'C-2' => 'حسن']);

        $this->assertSame(['حسن', 'محمد حسن'], $this->names('/api/customers/lookup?search=' . urlencode('حس')));
    }

    public function test_the_supplier_picker_shows_a_name_that_starts_with_the_letters_first(): void
    {
        $this->suppliers(['S-1' => 'محمد حسن', 'S-2' => 'حسن']);

        $this->assertSame(['حسن', 'محمد حسن'], $this->names('/api/suppliers/lookup?search=' . urlencode('حس')));
    }

    public function test_the_list_pages_show_a_name_that_starts_with_the_letters_first(): void
    {
        $this->customers(['C-1' => 'محمد حسن', 'C-2' => 'حسن']);
        $this->suppliers(['S-1' => 'محمد حسن', 'S-2' => 'حسن']);

        $this->assertSame(['حسن', 'محمد حسن'], $this->names('/api/customers?search=' . urlencode('حس')));
        $this->assertSame(['حسن', 'محمد حسن'], $this->names('/api/suppliers?search=' . urlencode('حس')));
    }

    public function test_a_word_inside_the_name_comes_before_letters_in_the_middle_of_a_word(): void
    {
        $this->customers(['C-1' => 'عبد المحسن', 'C-2' => 'محمد حسن', 'C-3' => 'حسن']);

        $this->assertSame(['حسن', 'محمد حسن', 'عبد المحسن'], $this->names('/api/customers/lookup?search=' . urlencode('حس')));
    }

    public function test_global_search_never_hides_the_name_that_starts_with_the_letters(): void
    {
        $this->customers(['C-1' => 'محمد حسن', 'C-2' => 'علي حسن', 'C-3' => 'عمر حسن', 'C-4' => 'حسن']);
        $this->suppliers(['S-1' => 'محمد حسن', 'S-2' => 'علي حسن', 'S-3' => 'عمر حسن', 'S-4' => 'حسن']);

        $this->assertSame('حسن', $this->names('/api/search?q=' . urlencode('حس'), 'customers')[0]);
        $this->assertSame('حسن', $this->names('/api/search?q=' . urlencode('حس'), 'suppliers')[0]);
    }

    private function products(array $names): void
    {
        foreach ($names as $sku => $name) {
            Product::factory()->create(['tenant_id' => $this->tenant->id, 'sku' => $sku, 'name' => $name]);
        }
    }

    public function test_the_products_page_shows_a_name_that_starts_with_the_letters_first(): void
    {
        $this->products(['P-1' => 'خرطوم مسطح', 'P-2' => 'مسمار']);

        $this->assertSame(['مسمار', 'خرطوم مسطح'], $this->names('/api/products?search=' . urlencode('مس')));
    }

    public function test_global_search_never_hides_the_product_that_starts_with_the_letters(): void
    {
        $this->products(['P-1' => 'خرطوم مسطح', 'P-2' => 'شريط مسلح', 'P-3' => 'بلاط مسدس', 'P-4' => 'مسمار']);

        $this->assertSame('مسمار', $this->names('/api/search?q=' . urlencode('مس'), 'products')[0]);
    }

    public function test_without_a_search_the_lists_keep_their_code_order(): void
    {
        $this->customers(['C-1' => 'محمد حسن', 'C-2' => 'حسن']);

        $this->assertSame(['محمد حسن', 'حسن'], $this->names('/api/customers/lookup'));
    }
}
