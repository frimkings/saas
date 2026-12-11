<?php

namespace Tests\Feature;

use App\Livewire\Admin\StockMovementComponent;
use App\Models\{Category, InventoryLot, Product, Stock};
use App\Services\Inventory\BranchInventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** Stock Receiving (11 Dec 2026): batch rules, an optional new selling price, reversing a mistake, import and export. */
class StockReceivingToolsTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function product(string $name, string $type, array $extra = []): Product
    {
        $category = Category::firstOrCreate(['name' => ucfirst($type).'s'], ['type' => $type, 'user_id' => auth()->id()]);
        $tracked = $type === 'drug';

        return Product::create(array_merge(['user_id' => auth()->id(), 'name' => $name, 'category_id' => $category->id,
            'batch_number' => $tracked ? strtoupper(substr($name, 0, 3)).'-'.random_int(1000, 9999) : null,
            'manufacture_date' => $tracked ? now()->subYear()->toDateString() : null, 'expiry_date' => $tracked ? now()->addYears(2)->toDateString() : null,
            'quantity' => 0, 'cost_price' => 20, 'selling_price' => 35], $extra));
    }

    private function page()
    {
        return Livewire::test(StockMovementComponent::class);
    }

    public function test_a_drug_needs_batch_and_dates_and_a_frame_takes_none(): void
    {
        $this->ownerOn('clinic-pro');
        $drug = $this->product('Timolol', 'drug');
        $frame = $this->product('Acetate Frame', 'frame');

        $this->page()->set('productId', $drug->id)->assertSee('Batch Number')->set('quantity', 10)
            ->call('receiveStock')->assertHasErrors(['batchNumber', 'manufactureDate', 'expiryDate']);
        $this->assertSame(0, (int) $drug->fresh()->quantity);

        $this->page()->set('productId', $frame->id)->assertDontSee('Batch Number')->assertSee('No batch number or dates')
            ->set('quantity', 4)->set('batchNumber', 'TYPED')->call('receiveStock')->assertHasNoErrors();
        $movement = Stock::where('product_id', $frame->id)->sole();
        $this->assertSame([4, null, null], [(int) $frame->fresh()->quantity, $movement->batch_number, $movement->expiry_date]);
    }

    public function test_a_new_selling_price_is_optional_and_the_margin_is_shown(): void
    {
        $this->ownerOn('clinic-pro');
        $frame = $this->product('Metal Frame', 'frame', ['cost_price' => 100, 'selling_price' => 300]);

        $this->page()->set('productId', $frame->id)->assertSee('margin 200%')
            ->set('costPrice', 320)->assertSee('every sale loses money')
            ->set('quantity', 2)->call('receiveStock')->assertHasNoErrors();
        $this->assertEquals([320, 300], [(float) $frame->fresh()->cost_price, (float) $frame->fresh()->selling_price], 'cost follows; price only when given');

        $this->page()->set('productId', $frame->id)->set('quantity', 2)->set('costPrice', 320)->set('newSellingPrice', 250)
            ->call('receiveStock')->assertHasErrors('newSellingPrice');
        $this->page()->set('productId', $frame->id)->set('quantity', 2)->set('costPrice', 320)->set('newSellingPrice', 450)
            ->call('receiveStock')->assertHasNoErrors();
        $this->assertEquals(450, (float) $frame->fresh()->selling_price);
        $this->assertEquals([300, 450], [(float) Stock::latest('id')->first()->selling_price_before, (float) Stock::latest('id')->first()->selling_price_after]);
    }

    public function test_reversing_takes_back_what_is_left_and_restores_cost_and_price(): void
    {
        $this->ownerOn('clinic-pro');
        $drug = $this->product('Tears', 'drug', ['cost_price' => 10, 'selling_price' => 30]);
        $this->page()->set('productId', $drug->id)->set('quantity', 10)->set('costPrice', 12)->set('newSellingPrice', 40)
            ->set('batchNumber', 'TRS-2612')->set('manufactureDate', now()->subMonth()->toDateString())->set('expiryDate', now()->addYear()->toDateString())
            ->call('receiveStock')->assertHasNoErrors();
        $delivery = Stock::where('product_id', $drug->id)->sole();
        $this->assertNotNull($delivery->inventory_lot_id);

        app(BranchInventoryService::class)->decrease($drug, 3); // three sold

        $this->page()->call('openReverse', $delivery->id)->assertSee('Reverse 7 unit(s)')->assertSee('3 of these units were already sold')
            ->call('confirmReverse')->assertHasErrors('reverseReason')
            ->set('reverseReason', 'Wrong quantity')->call('confirmReverse')->assertHasNoErrors()->assertSet('reversingId', null);

        $drug->refresh();
        $this->assertSame(0, (int) $drug->quantity);
        $this->assertEquals([10, 30], [(float) $drug->cost_price, (float) $drug->selling_price], 'cost and price go back');
        $reversal = Stock::where('reverses_id', $delivery->id)->sole();
        $this->assertSame([-7, 'reversed', 'REV-'.$delivery->reference_no], [$reversal->quantity, $reversal->movement_type, $reversal->reference_no]);
        $this->assertSame(0, (int) InventoryLot::find($delivery->inventory_lot_id)->quantity);

        $this->page()->call('openReverse', $delivery->id)->assertSee('already been sold or used')->assertDontSee('Reverse 0');
    }

    public function test_a_frame_delivery_is_reversed_in_full(): void
    {
        $this->ownerOn('clinic-pro');
        $frame = $this->product('Kids Frame', 'frame');
        $this->page()->set('productId', $frame->id)->set('quantity', 100)->call('receiveStock');
        $delivery = Stock::where('product_id', $frame->id)->sole();

        $this->page()->assertSee('Reverse')->call('openReverse', $delivery->id)->set('reverseReason', 'Other')->call('confirmReverse')->assertHasErrors('reverseNote')
            ->set('reverseNote', 'typed 100 instead of 10')->call('confirmReverse')->assertHasNoErrors()
            ->assertSee('Reverses '.$delivery->reference_no)->assertSee('Reversed');
        $this->assertSame(0, (int) $frame->fresh()->quantity);
    }

    public function test_import_checks_every_row_first_and_receives_all_together(): void
    {
        $this->ownerOn('clinic-pro');
        $drug = $this->product('Atropine', 'drug');
        $frame = $this->product('Round Frame', 'frame');
        $csv = fn (string $rows) => UploadedFile::fake()->createWithContent('deliveries.csv', "product,quantity,cost_price,batch_number,manufacture_date,expiry_date,supplier,new_selling_price\n".$rows);

        $this->page()->set('showImport', true)->set('importFile', $csv("Atropine,5,4,,,,Pharm,\nNo Such Thing,1,1,,,,,\nRound Frame,3,50,,,,Frames Ltd,\n"))
            ->call('previewImport')->assertSee('A drug needs its batch number')->assertSee('No product called')
            ->call('confirmImport')->assertHasErrors('importFile');
        $this->assertSame(0, Stock::count());

        $made = now()->subMonth()->toDateString();
        $expires = now()->addYear()->toDateString();
        $this->page()->set('showImport', true)->set('importFile', $csv("Atropine,5,4,ATR-01,{$made},{$expires},Pharm,\nRound Frame,3,50,,,,Frames Ltd,90\n"))
            ->call('previewImport')->assertSee('All can be received')->call('confirmImport')->assertHasNoErrors()->assertSet('importRows', []);

        $this->assertSame([5, 3], [(int) $drug->fresh()->quantity, (int) $frame->fresh()->quantity]);
        $this->assertEquals(90, (float) $frame->fresh()->selling_price);
        $refs = Stock::orderBy('id')->pluck('reference_no');
        $this->assertStringEndsWith('-1', $refs[0]);
        $this->assertSame(substr($refs[0], 0, -2).'-2', $refs[1]);
    }

    public function test_export_lists_the_deliveries(): void
    {
        $this->ownerOn('clinic-pro');
        $frame = $this->product('Export Frame', 'frame');
        $this->page()->set('productId', $frame->id)->set('quantity', 6)->set('supplier', 'Frames Ltd')->call('receiveStock');

        $this->page()->call('exportCsv')->assertFileDownloaded();
        ob_start();
        Livewire::test(StockMovementComponent::class)->instance()->exportCsv()->sendContent();
        $csv = ob_get_clean();
        $this->assertStringContainsString('Export Frame', $csv);
        $this->assertStringContainsString('Frames Ltd', $csv);
    }
}
