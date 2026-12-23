<?php

namespace Tests\Feature;

use App\Models\CashSheet;
use App\Models\CashSheetLine;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// A receipt is the money a customer handed over once: the full amount, whatever it was split into.
class CustomerReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant   = Tenant::factory()->create();
        $this->admin    = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);
        $this->store    = Store::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function receipt(array $overrides = []): CustomerReceipt
    {
        return CustomerReceipt::create($overrides + [
            'tenant_id'     => $this->tenant->id,
            'store_id'      => $this->store->id,
            'customer_id'   => $this->customer->id,
            'user_id'       => $this->admin->id,
            'amount'        => 500,
            'credit_amount' => 50,
            'method'        => 'cash',
            'paid_at'       => '2026-12-19 10:00:00',
            'source'        => CustomerReceipt::SOURCE_BALANCE,
        ]);
    }

    private function payment(CustomerReceipt $receipt, float $amount): Payment
    {
        $order = Order::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'store_id'    => $this->store->id,
            'customer_id' => $this->customer->id,
            'total'       => $amount,
        ]);

        return Payment::factory()->create([
            'tenant_id'   => $this->tenant->id,
            'order_id'    => $order->id,
            'customer_id' => $this->customer->id,
            'amount'      => $amount,
            'receipt_id'  => $receipt->id,
        ]);
    }

    // ── The record and its links ──

    public function test_a_receipt_finds_its_payments_its_credit_row_and_its_sheet_line(): void
    {
        $receipt = $this->receipt();
        $first   = $this->payment($receipt, 200);
        $second  = $this->payment($receipt, 250);

        $credit = app(LedgerService::class)->addCredit([
            'tenant_id'   => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'store_id'    => $this->store->id,
            'amount'      => 50,
        ]);
        $credit->update(['receipt_id' => $receipt->id]);

        $sheet = CashSheet::create([
            'tenant_id'  => $this->tenant->id,
            'user_id'    => $this->admin->id,
            'sheet_date' => '2026-12-19',
            'total'      => 500,
        ]);
        $line = CashSheetLine::create([
            'tenant_id'     => $this->tenant->id,
            'cash_sheet_id' => $sheet->id,
            'position'      => 1,
            'customer_id'   => $this->customer->id,
            'amount'        => 500,
            'credit_amount' => 50,
            'method'        => 'cash',
            'receipt_id'    => $receipt->id,
        ]);

        $receipt = $receipt->fresh();
        $this->assertSame([$first->id, $second->id], $receipt->payments->pluck('id')->all());
        $this->assertSame([$credit->id], $receipt->ledgerEntries->pluck('id')->all());
        $this->assertSame($line->id, $receipt->cashSheetLine->id);
        $this->assertSame($receipt->id, $first->fresh()->receipt->id);
        $this->assertSame($receipt->id, $line->fresh()->receipt->id);
        $this->assertSame($this->customer->id, $receipt->customer->id);
        $this->assertSame($this->admin->id, $receipt->user->id);
    }

    public function test_amounts_and_the_money_date_are_read_back_as_saved(): void
    {
        $receipt = $this->receipt(['amount' => 500.5, 'store_id' => null])->fresh();

        $this->assertSame('500.50', $receipt->amount);
        $this->assertSame('50.00', $receipt->credit_amount);
        $this->assertSame('2026-12-19 10:00:00', $receipt->paid_at->format('Y-m-d H:i:s'));
        $this->assertNull($receipt->store_id);
    }

    public function test_another_shop_does_not_see_the_receipt(): void
    {
        $receipt  = $this->receipt();
        $stranger = User::factory()->create([
            'tenant_id' => Tenant::factory()->create()->id,
            'role'      => 'tenant_admin',
            'store_id'  => null,
        ]);

        $this->actingAs($stranger);
        $this->assertNull(CustomerReceipt::find($receipt->id));

        $this->actingAs($this->admin);
        $this->assertNotNull(CustomerReceipt::find($receipt->id));
    }

    public function test_a_receipt_with_payments_cannot_be_deleted(): void
    {
        $receipt = $this->receipt();
        $payment = $this->payment($receipt, 450);

        try {
            $receipt->delete();
            $this->fail('The receipt was deleted.');
        } catch (QueryException) {
        }

        $this->assertDatabaseHas('customer_receipts', ['id' => $receipt->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'receipt_id' => $receipt->id]);
    }
}
