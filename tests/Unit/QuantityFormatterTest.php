<?php

namespace Tests\Unit;

use App\Models\MoneyFormatter;
use App\Models\NumericFormatter;
use App\Models\PercentageFormatter;
use App\Models\QuantityFormatter;
use App\Modules\Purchasing\Filament\Resources\VendorBills\Schemas\VendorBillForm;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuantityFormatterTest extends TestCase
{
    public static function quantities(): array
    {
        return [
            ['3500.0000', '3,500'], ['1500.5000', '1,500.5'], ['20.0000', '20'], ['50.0000', '50'],
            ['12.5000', '12.5'], ['10.2500', '10.25'], ['3.0000', '3'], ['250.2500', '250.25'],
            ['3.1250', '3.125'], ['0.0000', '0'], ['-5.5000', '-5.5'], ['0.0001', '0.0001'],
            [null, '—'], [0, '0'], ['-0.0000', '0'], ['00012.5000', '12.5'],
            ['857.1429', '857.1429'], ['49.6667', '49.6667'],
            ['999999999999999999999999.1234567890123456789000', '999,999,999,999,999,999,999,999.1234567890123456789'],
            ['0.00000000000000000001', '0.00000000000000000001'],
            ['1000.0000', '1,000'], ['-1500000.2500', '-1,500,000.25'],
        ];
    }

    #[DataProvider('quantities')]
    public function test_display_preserves_exact_meaningful_digits(string|int|null $input, string $expected): void
    {
        $this->assertSame($expected, QuantityFormatter::format($input));
    }

    public function test_invalid_decimal_notation_is_not_silently_rounded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        QuantityFormatter::format('1e-4');
    }

    public function test_input_formatting_removes_only_trailing_zeros_without_grouping(): void
    {
        $this->assertSame('5', QuantityFormatter::formatInput('5.0000'));
        $this->assertSame('0', QuantityFormatter::formatInput('0.0000'));
        $this->assertSame('1000', QuantityFormatter::formatInput('1000.0000'));
        $this->assertSame('5.25', QuantityFormatter::formatInput('5.2500'));
        $this->assertSame('-5.25', QuantityFormatter::formatInput('-5.2500'));
        $this->assertNull(QuantityFormatter::formatInput(null));
    }

    public function test_numeric_input_formatting_accepts_float_state_without_grouping(): void
    {
        $this->assertSame('1500.5', NumericFormatter::formatInput(1500.5));
        $this->assertSame('250.25', NumericFormatter::formatInput('250.2500'));
        $this->assertSame('857.1429', NumericFormatter::formatInput('857.1429'));
    }

    public function test_money_formatting_is_separate_and_does_not_mutate_input(): void
    {
        $value = '12345678901234.123456';
        $this->assertSame('EGP 12,345,678,901,234.123456', MoneyFormatter::format($value));
        $this->assertSame('12345678901234.123456', $value);
        $this->assertSame('EGP 200', MoneyFormatter::format('200.000000'));
        $this->assertSame('EGP -5.5', MoneyFormatter::format('-5.5000'));
        $this->assertSame('EGP 2,500.5', MoneyFormatter::format('2500.5000'));
        $this->assertSame('EGP 3,000', MoneyFormatter::format('3000.0000'));
        $this->assertSame('EGP 857.1429', MoneyFormatter::format('857.1429'));
        $this->assertSame('EGP 0', MoneyFormatter::format('0.0000'));
        $this->assertSame('EGP -1,500', MoneyFormatter::format('-1500.0000'));
        $this->assertSame('EGP 1.000000001', MoneyFormatter::precise('1.0000000010'));
        $this->assertSame('1,000', MoneyFormatter::amount('1000.0000'));
        $this->assertSame('2,240', MoneyFormatter::amount('2240.0000'));
        $this->assertSame('500.5', MoneyFormatter::amount('500.5000'));
        $this->assertSame('125.75', MoneyFormatter::amount('125.7500'));
        $this->assertSame('-335', MoneyFormatter::amount('-335.0000'));
        $this->assertSame('—', MoneyFormatter::format(null));
    }

    public function test_percentage_formatting_trims_only_unnecessary_zeros(): void
    {
        $this->assertSame('14%', PercentageFormatter::format('14.00'));
        $this->assertSame('10.5%', PercentageFormatter::format('10.50'));
        $this->assertSame('12.25%', PercentageFormatter::format('12.25'));
        $this->assertSame('0%', PercentageFormatter::format('0.00'));
        $this->assertSame('—', PercentageFormatter::format(null));
    }

    public function test_numeric_formatter_recognizes_common_erp_totals_without_formatting_identifiers(): void
    {
        $this->assertSame('quantity', NumericFormatter::kind('returned_quantity'));
        $this->assertSame('quantity', NumericFormatter::kind('items_count'));
        $this->assertSame('money', NumericFormatter::kind('invoice_total'));
        $this->assertSame('money', NumericFormatter::kind('opening_cash'));
        $this->assertSame('percentage', NumericFormatter::kind('gross_margin'));
        $this->assertNull(NumericFormatter::kind('invoice_number'));
    }

    public function test_binary_floats_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        QuantityFormatter::format(12.5);
    }

    public function test_vendor_bill_prefill_and_edit_state_trim_decimal_zeros_without_rounding(): void
    {
        $data = VendorBillForm::normalizeNumericInputs([
            'items' => [[
                'quantity' => '10.0000',
                'unit_price' => '2500.000000',
                'discount_amount' => '0.0000',
                'tax_amount' => '0.0000',
                'allocations' => [['quantity' => '10.0000']],
            ], [
                'quantity' => '1.5000',
                'unit_price' => '250.250000',
                'discount_amount' => '0.1250',
                'tax_amount' => '0.0000',
                'allocations' => [['quantity' => '1.5000']],
            ]],
        ]);

        $this->assertSame('10', $data['items'][0]['quantity']);
        $this->assertSame('2500', $data['items'][0]['unit_price']);
        $this->assertSame('0', $data['items'][0]['discount_amount']);
        $this->assertSame('0', $data['items'][0]['tax_amount']);
        $this->assertSame('10', $data['items'][0]['allocations'][0]['quantity']);
        $this->assertSame('1.5', $data['items'][1]['quantity']);
        $this->assertSame('250.25', $data['items'][1]['unit_price']);
        $this->assertSame('0.125', $data['items'][1]['discount_amount']);
        $this->assertSame('1.5', $data['items'][1]['allocations'][0]['quantity']);
    }
}
