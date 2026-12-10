<?php

namespace Tests\Feature;

use App\Livewire\OutstandingBalancesComponent;
use App\Models\LensOrder;
use App\Models\Patient;
use App\Models\Sales;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A glasses balance taken on Outstanding Balances must clear the order too, and print a receipt. */
class OutstandingBalanceOpticalOrderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_collecting_a_glasses_balance_updates_the_order_and_prints_its_receipt(): void
    {
        Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']);
        $cashier = User::factory()->create();
        $cashier->assignRole('Cashier');
        $patient = Patient::factory()->create(['user_id' => $cashier->id]);
        $this->actingAs($cashier);

        $sale = Sales::create([
            'user_id' => $cashier->id, 'patient_id' => $patient->id, 'business_line' => 'optical',
            'transaction_id' => 'OPT-'.Str::upper(Str::random(12)),
            'total_amount' => 1360, 'amount_paid' => 600, 'payment_status' => 'partial',
        ]);
        $order = LensOrder::create([
            'order_id' => 'OPT-'.strtoupper(uniqid()), 'status' => 'Ready for Collection', 'patient_id' => $patient->id,
            'sale_id' => $sale->id, 'frame_price' => 480, 'lens_price' => 880, 'paid_amount' => 600,
            'pickUpDate' => now()->toDateString(), 'user_id' => $cashier->id,
        ]);

        Livewire::test(OutstandingBalancesComponent::class)
            ->set('selectedSaleId', $sale->id)
            ->set('collectAmount', 760)
            ->set('paymentMethod', 'cash')
            ->call('collectPayment')
            ->assertHasNoErrors()
            ->assertDispatched('print-released-receipt', url: route('cashier.receipt.show', $sale->id));

        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertEquals(1360, (float) $order->fresh()->paid_amount);
        $this->get(route('cashier.receipt.show', $sale->id))->assertOk()->assertSee($sale->transaction_id);
    }
}
