<?php

namespace Tests\Unit;

use App\Support\ReturnValue;
use Tests\TestCase;

class ReturnValueTest extends TestCase
{
    // ─── lineShares: each line's part of what the invoice charged ──────────

    public function test_a_discount_is_shared_in_proportion_to_each_line(): void
    {
        $this->assertEquals([1 => 54.00, 2 => 36.00], ReturnValue::lineShares(90.00, [1 => 60.00, 2 => 40.00]));
    }

    public function test_a_manual_total_above_the_lines_is_shared_the_same_way(): void
    {
        $this->assertEquals([1 => 72.00, 2 => 48.00], ReturnValue::lineShares(120.00, [1 => 60.00, 2 => 40.00]));
    }

    public function test_shares_always_add_up_to_the_total_exactly(): void
    {
        $shares = ReturnValue::lineShares(100.00, [5 => 10.00, 3 => 10.00, 9 => 10.00]);

        $this->assertEquals([3 => 33.34, 5 => 33.33, 9 => 33.33], $shares);
        $this->assertSame(10000, (int) round(array_sum($shares) * 100));
    }

    public function test_the_missing_piasters_go_to_the_largest_remainders_first(): void
    {
        $shares = ReturnValue::lineShares(10.00, [1 => 2.00, 2 => 3.00, 3 => 2.00]);

        $this->assertEquals([1 => 2.86, 2 => 4.28, 3 => 2.86], $shares);
        $this->assertSame(1000, (int) round(array_sum($shares) * 100));
    }

    public function test_one_line_takes_the_whole_total(): void
    {
        $this->assertEquals([7 => 37.50], ReturnValue::lineShares(37.50, [7 => 40.00]));
    }

    public function test_four_decimal_prices_still_share_exactly(): void
    {
        $shares = ReturnValue::lineShares(9.70, [1 => 4.8500, 2 => 4.8500, 3 => 0.0485]);

        $this->assertSame(970, (int) round(array_sum($shares) * 100));
        $this->assertEquals([1 => 4.83, 2 => 4.82, 3 => 0.05], $shares);
    }

    public function test_free_lines_share_nothing(): void
    {
        $this->assertEquals([1 => 0.00, 2 => 0.00], ReturnValue::lineShares(0.00, [1 => 0.00, 2 => 0.00]));
    }

    public function test_a_charged_total_on_lines_that_are_all_free_cannot_be_shared(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cancel the invoice');

        ReturnValue::lineShares(50.00, [1 => 0.00, 2 => '0.0000']);
    }

    // ─── returnValue: what returning some units of a line is worth ─────────

    public function test_returning_a_whole_line_at_once_gives_back_its_share(): void
    {
        $this->assertEquals(54.00, ReturnValue::returnValue(54.00, 4, 0, 4));
    }

    public function test_returning_one_unit_at_a_time_adds_up_to_the_share(): void
    {
        $first  = ReturnValue::returnValue(10.00, 3, 0, 1);
        $second = ReturnValue::returnValue(10.00, 3, 1, 1);
        $third  = ReturnValue::returnValue(10.00, 3, 2, 1);

        $this->assertEquals([3.33, 3.34, 3.33], [$first, $second, $third]);
        $this->assertSame(1000, (int) round(($first + $second + $third) * 100));
    }

    public function test_returning_two_units_after_one_takes_the_rest(): void
    {
        $this->assertEquals(6.67, ReturnValue::returnValue(10.00, 3, 1, 2));
    }

    public function test_the_last_units_always_take_exactly_what_is_left(): void
    {
        $returned = ReturnValue::returnValue(0.10, 3, 0, 1) + ReturnValue::returnValue(0.10, 3, 1, 1);
        $last     = ReturnValue::returnValue(0.10, 3, 2, 1);

        $this->assertEquals(0.03, $last);
        $this->assertSame(10, (int) round(($returned + $last) * 100));
    }

    public function test_half_a_piaster_rounds_up(): void
    {
        $this->assertEquals(0.03, ReturnValue::returnValue(0.05, 2, 0, 1));
        $this->assertEquals(0.02, ReturnValue::returnValue(0.05, 2, 1, 1));
    }

    public function test_a_free_line_returns_nothing(): void
    {
        $this->assertEquals(0.00, ReturnValue::returnValue(0.00, 5, 0, 2));
    }

    public function test_a_whole_invoice_returned_line_by_line_gives_back_its_total(): void
    {
        $shares = ReturnValue::lineShares(100.00, [1 => 33.00, 2 => 33.00, 3 => 34.00]);
        $quantities = [1 => 3, 2 => 7, 3 => 1];

        $back = 0;
        foreach ($shares as $lineId => $share) {
            for ($returned = 0; $returned < $quantities[$lineId]; $returned++) {
                $back += (int) round(ReturnValue::returnValue($share, $quantities[$lineId], $returned, 1) * 100);
            }
        }

        $this->assertSame(10000, $back);
    }

    // ─── More shapes of real invoices ───────────────────────────────────────

    public function test_a_free_line_next_to_priced_lines_never_gets_a_spare_piaster(): void
    {
        $this->assertEquals(
            [1 => 0.00, 2 => 3.34, 3 => 3.33, 4 => 3.33],
            ReturnValue::lineShares(10.00, [1 => 0.00, 2 => 3.00, 3 => 3.00, 4 => 3.00])
        );
    }

    public function test_a_manual_total_below_the_lines_is_shared_the_same_way(): void
    {
        $this->assertEquals([1 => 48.00, 2 => 32.00], ReturnValue::lineShares(80.00, [1 => 60.00, 2 => 40.00]));
    }

    public function test_numeric_strings_with_four_decimals_are_accepted(): void
    {
        $this->assertEquals(
            [1 => 4.83, 2 => 4.82, 3 => 0.05],
            ReturnValue::lineShares(9.70, [1 => '4.8500', 2 => '4.8500', 3 => '0.0485'])
        );
    }

    public function test_the_lines_come_back_with_their_own_keys_in_their_own_order(): void
    {
        $this->assertSame([9, 3, 5], array_keys(ReturnValue::lineShares(100.00, [9 => 10.00, 3 => 10.00, 5 => 10.00])));
    }

    public function test_a_line_value_with_float_noise_still_counts_as_four_decimals(): void
    {
        $this->assertEquals([1 => 0.15], ReturnValue::lineShares(0.15, [1 => 3 * 0.0485]));
    }

    // ─── Guards: the calculator refuses numbers that can't be real ──────────

    /** @dataProvider invalidLineSharesInputs */
    public function test_line_shares_refuse_invalid_numbers(float $total, array $grossByLine): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ReturnValue::lineShares($total, $grossByLine);
    }

    public static function invalidLineSharesInputs(): array
    {
        return [
            'negative invoice total'           => [-10.00, [1 => 5.00]],
            'invoice total with 3 decimals'    => [10.005, [1 => 5.00]],
            'invoice total is NaN'             => [NAN, [1 => 5.00]],
            'invoice total infinite'           => [INF, [1 => 5.00]],
            'negative line value'              => [10.00, [1 => 5.00, 2 => -1.00]],
            'line value with 5 decimals'       => [10.00, [1 => 5.00001]],
            'line value not numeric'           => [10.00, [1 => 'abc']],
            'line value empty string'          => [10.00, [1 => '']],
            'line value not a scalar'          => [10.00, [1 => [5]]],
        ];
    }

    /** @dataProvider invalidReturnValueInputs */
    public function test_return_value_refuses_invalid_numbers(float $share, int $lineQuantity, int $returnedBefore, int $quantity): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ReturnValue::returnValue($share, $lineQuantity, $returnedBefore, $quantity);
    }

    public static function invalidReturnValueInputs(): array
    {
        return [
            'negative line share'                 => [-10.00, 3, 0, 1],
            'line share with 3 decimals'          => [10.005, 3, 0, 1],
            'line share is NaN'                   => [NAN, 3, 0, 1],
            'line quantity zero'                  => [10.00, 0, 0, 1],
            'line quantity negative'              => [10.00, -3, 0, 1],
            'negative returned before'            => [10.00, 3, -1, 1],
            'negative return quantity'            => [10.00, 3, 0, -1],
            'more than the line'                  => [10.00, 3, 0, 4],
            'more than what is left'              => [10.00, 3, 2, 2],
            'already more returned than the line' => [10.00, 3, 4, 0],
        ];
    }

    public function test_returning_zero_units_is_worth_nothing(): void
    {
        $this->assertEquals(0.00, ReturnValue::returnValue(10.00, 3, 1, 0));
    }

    public function test_returning_exactly_what_is_left_is_allowed(): void
    {
        $this->assertEquals(6.67, ReturnValue::returnValue(10.00, 3, 1, 2));
    }
}
