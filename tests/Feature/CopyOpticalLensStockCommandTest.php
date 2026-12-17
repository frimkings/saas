<?php

namespace Tests\Feature;

use App\Models\Clinic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 14 Dec 2026: ICARE OPTICALS' lens stock (list, prices, quantities) used for ADVANCED EYE CARE. */
class CopyOpticalLensStockCommandTest extends TestCase
{
    use DatabaseTransactions;

    private function account(string $name): array
    {
        $clinic = Clinic::create(['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name).'-'.uniqid(), 'status' => 'active']);
        $branch = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);

        return [$clinic, $branch];
    }

    private function lens(Clinic $clinic, int $branchId, string $sku, string $design, string $coating, float $price, int $qty, string $range = 'AMOAKO'): int
    {
        $specs = ['design' => $design, 'coating' => $coating, 'index' => '1.56', 'range' => $range, 'sphere' => '-1.00', 'power' => '0.00', 'diameter' => 70];
        $id = DB::table('optical_products')->insertGetId(['clinic_id' => $clinic->id, 'type' => 'lens', 'sku' => $sku, 'name' => $sku, 'cost_price' => 0,
            'selling_price' => $price, 'is_active' => true, 'lens_specs' => json_encode($specs), 'lens_key' => hash('sha256', $sku), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        DB::table('optical_product_stocks')->insert(['clinic_id' => $clinic->id, 'branch_id' => $branchId, 'optical_product_id' => $id, 'quantity' => $qty, 'reorder_level' => 5]);
        DB::table('optical_product_stock_movements')->insert(['clinic_id' => $clinic->id, 'branch_id' => $branchId, 'optical_product_id' => $id, 'quantity_change' => $qty,
            'balance_after' => $qty, 'movement_type' => 'receipt', 'reason' => 'Stock received', 'supplier' => $range, 'created_at' => now()->subDay()]);

        return $id;
    }

    public function test_the_lens_stock_is_copied_with_quantities_and_own_lenses_get_prices(): void
    {
        [$icare, $icareBranch] = $this->account('Icare Opticals');
        [$advanced, $advancedBranch] = $this->account('Advanced Eye Care');
        $this->lens($icare, $icareBranch->id, 'SV-PG-1', 'Single Vision', 'Photo Gray', 30, 12);
        $this->lens($icare, $icareBranch->id, 'SV-PGB-1', 'Single Vision', 'Photo Gray BlueCut', 45, 4);
        $this->lens($icare, $icareBranch->id, 'BF-PG-1', 'Bifocal', 'Photo Gray', 40, 6);
        DB::table('optical_lens_prices')->insert(['clinic_id' => $icare->id, 'range_key' => 'rk-sv', 'specs' => json_encode(['design' => 'Single Vision']), 'pair_price' => 60, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('optical_lens_options')->insert([
            ['clinic_id' => $icare->id, 'kind' => 'treatment', 'code' => 'photo_gray_bluecut', 'name' => 'Photo Gray BlueCut', 'sort_order' => 1, 'is_active' => true],
            ['clinic_id' => $icare->id, 'kind' => 'treatment', 'code' => 'unused', 'name' => 'Unused Coat', 'sort_order' => 2, 'is_active' => true],
        ]);
        $ownSv = $this->lens($advanced, $advancedBranch->id, 'GEN-SV-1', 'Single Vision', 'Photo AR', 0, 7, 'Generic');
        $ownBlue = $this->lens($advanced, $advancedBranch->id, 'GEN-SVB-1', 'Single Vision', 'BlueCut', 0, 3, 'Generic');
        $ownPriced = $this->lens($advanced, $advancedBranch->id, 'GEN-BF-1', 'Bifocal', 'AR', 99, 2, 'Generic');

        // Dry run: nothing changes.
        $this->artisan('optical:copy-lens-stock', ['from' => $icare->id, 'to' => $advanced->id])->assertSuccessful();
        $this->assertSame(3, DB::table('optical_products')->where('clinic_id', $advanced->id)->count());
        $this->assertEquals(0, DB::table('optical_products')->find($ownSv)->selling_price);

        $this->artisan('optical:copy-lens-stock', ['from' => $icare->id, 'to' => $advanced->id, '--commit' => true])->assertSuccessful();

        $copied = DB::table('optical_products')->where('clinic_id', $advanced->id)->where('sku', 'SV-PG-1')->first();
        $this->assertEquals(30, $copied->selling_price);
        $this->assertSame(12, (int) DB::table('optical_product_stocks')->where('optical_product_id', $copied->id)->where('branch_id', $advancedBranch->id)->value('quantity'));
        $move = DB::table('optical_product_stock_movements')->where('optical_product_id', $copied->id)->sole();
        $this->assertSame('receipt', $move->movement_type);
        $this->assertSame('AMOAKO', $move->supplier);
        $this->assertStringContainsString('Copied from Icare Opticals', $move->notes);
        $this->assertSame(6, DB::table('optical_products')->where('clinic_id', $advanced->id)->count());
        $this->assertSame(1, DB::table('optical_lens_prices')->where('clinic_id', $advanced->id)->count());
        $this->assertTrue(DB::table('optical_lens_options')->where('clinic_id', $advanced->id)->where('name', 'Photo Gray BlueCut')->exists());
        $this->assertFalse(DB::table('optical_lens_options')->where('clinic_id', $advanced->id)->where('name', 'Unused Coat')->exists());

        // Own lenses keep their counts; those at 0 take ICARE's price for the design; a set price stays.
        $this->assertEquals(30, DB::table('optical_products')->find($ownSv)->selling_price);
        $this->assertEquals(45, DB::table('optical_products')->find($ownBlue)->selling_price);
        $this->assertEquals(99, DB::table('optical_products')->find($ownPriced)->selling_price);
        $this->assertSame(7, (int) DB::table('optical_product_stocks')->where('optical_product_id', $ownSv)->value('quantity'));

        // ICARE keeps its own stock; running again adds nothing.
        $this->assertSame(12, (int) DB::table('optical_product_stocks')->where('clinic_id', $icare->id)->where('optical_product_id', '!=', 0)->orderBy('id')->value('quantity'));
        $this->artisan('optical:copy-lens-stock', ['from' => $icare->id, 'to' => $advanced->id, '--commit' => true])->assertSuccessful();
        $this->assertSame(6, DB::table('optical_products')->where('clinic_id', $advanced->id)->count());
    }
}
