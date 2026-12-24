<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\User;
use App\Modules\POS\Filament\Pages\PosTerminal;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosTerminalCatalog;
use Brick\Math\BigDecimal;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\TestCase;

class PosDiscountAllocationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = new Connection(function (): never {
            throw new \LogicException('Allocation regression checks cannot access a database.');
        });
        $resolver = new ConnectionResolver(['allocation' => $connection]);
        $resolver->setDefaultConnection('allocation');
        Model::setConnectionResolver($resolver);
        $this->actingAs(User::factory()->make(['id' => 42]));
        $this->mock(PosAccess::class)->shouldReceive('can')->andReturnTrue();
    }

    #[TestWith(['350.0000', false, '350', '0.0000'])]
    #[TestWith(['360.0000', false, '360', '0.0000'])]
    #[TestWith(['350.0000', true, '400', '50.0000'])]
    public function test_single_cash_allocation_follows_repriced_invoice(string $newTotal, bool $cashEdited, string $cashExpected, string $changeExpected): void
    {
        $terminal = $this->terminal();
        $terminal->cashReceivedEdited = $cashEdited;
        $this->reprice($terminal, $newTotal);
        $this->assertSame($newTotal, (string) BigDecimal::of($terminal->tenders[11]['amount'])->toScale(4));
        $this->assertSame('keep-reference', $terminal->tenders[11]['external_reference']);
        $this->assertSame($cashExpected, $terminal->cashReceived);
        $this->assertSame($changeExpected, $terminal->checkoutTotals()['cash_change']);
        $this->assertTrue($terminal->checkoutTotals()['fully_allocated']);
    }

    public function test_repeated_discount_changes_and_removal_update_the_same_open_checkout(): void
    {
        $terminal = $this->terminal();
        foreach (['350.0000', '360.0000', '375.0000', '400.0000'] as $total) {
            $this->reprice($terminal, $total);
            $this->assertSame($total, (string) BigDecimal::of($terminal->tenders[11]['amount'])->toScale(4));
            $this->assertSame($total, (string) BigDecimal::of($terminal->cashReceived)->toScale(4));
            $this->assertTrue($terminal->showCheckout);
        }
    }

    #[TestWith(['percentage', '2.0000', '7.0000', '357.0000'])]
    #[TestWith(['fixed', '5.0000', '5.0000', '355.0000'])]
    public function test_single_card_repricing_uses_existing_surcharge_calculation(string $type, string $value, string $surcharge, string $payable): void
    {
        $terminal = $this->terminal();
        $terminal->checkoutMethods[1]['surcharge_type'] = $type;
        $terminal->checkoutMethods[1]['surcharge_value'] = $value;
        $terminal->tenders = [12 => ['amount' => '400', 'external_reference' => 'card-ref']];
        $this->reprice($terminal, '350.0000');
        $this->assertSame('350.0000', (string) BigDecimal::of($terminal->tenders[12]['amount'])->toScale(4));
        $this->assertSame($surcharge, $terminal->checkoutTotals()['surcharge']);
        $this->assertSame($payable, $terminal->checkoutTotals()['payable']);
    }

    public function test_split_allocations_stay_manual_and_must_balance(): void
    {
        $terminal = $this->terminal();
        $terminal->tenders = [11 => ['amount' => '100', 'external_reference' => ''], 12 => ['amount' => '300', 'external_reference' => '']];
        $before = $terminal->tenders;
        $this->reprice($terminal, '350.0000');
        $this->assertSame($before, $terminal->tenders);
        $this->assertSame('-50.0000', $terminal->checkoutTotals()['remaining']);
        $this->assertFalse($terminal->checkoutTotals()['fully_allocated']);
        $terminal->tenders[12]['amount'] = '250';
        $this->assertTrue($terminal->checkoutTotals()['fully_allocated']);
        $this->assertSame('5.0000', $terminal->checkoutTotals()['surcharge']);
    }

    public function test_unchanged_invoice_preserves_partial_allocation_for_adding_a_second_method(): void
    {
        $terminal = $this->terminal();
        $terminal->tenders[11]['amount'] = '100';
        $this->reprice($terminal, '400.0000');
        $this->assertSame('100', $terminal->tenders[11]['amount']);
    }

    private function terminal(): DiscountAllocationTerminalFixture
    {
        $terminal = new DiscountAllocationTerminalFixture;
        $terminal->locationId = 1;
        $terminal->showCheckout = true;
        $terminal->cartQuote['total_amount'] = '400.0000';
        $terminal->cashReceived = '400';
        $terminal->tenders = [11 => ['amount' => '400', 'external_reference' => 'keep-reference']];

        return $terminal;
    }

    private function reprice(PosTerminal $terminal, string $total): void
    {
        $this->mock(PosTerminalCatalog::class)->shouldReceive('quote')->once()->andReturn([...$terminal->cartQuote, 'total_amount' => $total]);
        (new ReflectionMethod(PosTerminal::class, 'refreshCartQuote'))->invoke($terminal);
    }
}

class DiscountAllocationTerminalFixture extends PosTerminal
{
    /** @var list<array{id: int, type: string, surcharge_enabled: bool, surcharge_type?: string, surcharge_value?: string}> */
    public array $checkoutMethods = [
        ['id' => 11, 'type' => 'cash', 'surcharge_enabled' => false],
        ['id' => 12, 'type' => 'card', 'surcharge_enabled' => true, 'surcharge_type' => 'percentage', 'surcharge_value' => '2.0000'],
    ];
}
