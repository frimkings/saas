<?php

namespace Tests\Feature;

use App\Livewire\Admin\CategoryComponent;
use App\Livewire\Admin\ProductsComponent;
use App\Models\{Category, InventoryLot, Product};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/**
 * 4 Dec 2026: batch number, manufacture date and expiry date are kept only where the category says so.
 * Always for drugs; owner's switch for other categories; everything else leaves them empty.
 */
class BatchExpiryByCategoryTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function category(string $name, string $type, bool $tracks = false): Category
    {
        return Category::create(['name' => $name, 'type' => $type, 'tracks_batch_expiry' => $tracks, 'user_id' => auth()->id()]);
    }

    public function test_a_frame_needs_no_batch_or_dates_but_a_drug_needs_all_three(): void
    {
        $this->ownerOn('clinic-pro');
        $frames = $this->category('Frames', 'frame');
        $drugs = $this->category('Drugs', 'drug');

        Livewire::test(ProductsComponent::class)->call('showAddForm')
            ->set('state.category_id', $frames->id)->assertDontSee('Batch Number')->assertSee('No batch number or dates for this category')
            ->set('state.name', 'Acetate Frame')->set('state.quantity', 5)->set('state.cost_price', 100)->set('state.selling_price', 300)
            ->set('state.batch_number', 'TYPED1')->set('state.expiry_date', '2030-01-01')
            ->call('createProduct')->assertHasNoErrors();
        $frame = Product::where('name', 'Acetate Frame')->sole();
        $this->assertSame([null, null, null], [$frame->batch_number, $frame->manufacture_date, $frame->expiry_date]);

        Livewire::test(ProductsComponent::class)->call('showAddForm')
            ->set('state.category_id', $drugs->id)->assertSee('Batch Number')->assertSee('Manufacture Date')
            ->set('state.name', 'Timolol')->set('state.quantity', 5)->set('state.cost_price', 10)->set('state.selling_price', 30)
            ->call('createProduct')->assertHasErrors(['batch_number', 'manufacture_date', 'expiry_date']);
    }

    public function test_editing_a_product_in_an_untracked_category_clears_its_old_values(): void
    {
        $this->ownerOn('clinic-pro');
        $lenses = $this->category('Lenses', 'lens');
        $lens = Product::factory()->create(['user_id' => auth()->id(), 'category_id' => $lenses->id, 'name' => 'SV Lens', 'batch_number' => 'LSV-2601',
            'cost_price' => 90, 'selling_price' => 250]);

        Livewire::test(ProductsComponent::class)->call('editProduct', $lens->id)->call('updateProduct')->assertHasNoErrors();
        $this->assertSame([null, null, null], [$lens->fresh()->batch_number, $lens->fresh()->manufacture_date, $lens->fresh()->expiry_date]);
    }

    public function test_the_owner_can_switch_it_on_for_a_category_but_not_off_for_drugs(): void
    {
        $this->ownerOn('clinic-pro');
        Livewire::test(CategoryComponent::class)->call('openCategoryModal')
            ->set('state.name', 'Solutions')->set('state.type', 'consumable')->set('state.tracks_batch_expiry', true)->call('createCategory')->assertHasNoErrors()
            ->call('openCategoryModal')
            ->set('state.name', 'Medications')->set('state.type', 'product')->set('state.tracks_batch_expiry', false)->call('createCategory')->assertHasNoErrors();

        $this->assertTrue(Category::where('name', 'Solutions')->sole()->tracksBatchExpiry());
        $this->assertTrue((bool) Category::where('name', 'Medications')->sole()->tracks_batch_expiry, 'a drug category is always on');

        Livewire::test(ProductsComponent::class)
            ->set('state.category_id', Category::where('name', 'Solutions')->value('id'))
            ->set('state.name', 'Lens Solution')->set('state.quantity', 5)->set('state.cost_price', 10)->set('state.selling_price', 30)
            ->call('createProduct')->assertHasErrors(['batch_number', 'expiry_date']);
    }

    public function test_csv_import_needs_batch_and_dates_only_for_drug_rows(): void
    {
        $this->ownerOn('clinic-pro');
        $this->category('Frames', 'frame');
        $this->category('Drugs', 'drug');
        $csv = "name,category,batch_number,quantity,cost_price,selling_price,manufacture_date,expiry_date\n"
            ."Metal Frame,Frames,,4,50,200,,\n"
            ."Atropine,Drugs,,4,5,20,,\n"
            ."Tears,Drugs,TRS-01,4,5,20,2026-01-01,2028-01-01\n";
        $component = Livewire::test(ProductsComponent::class)
            ->set('importFile', \Illuminate\Http\UploadedFile::fake()->createWithContent('products.csv', $csv))->call('importCsv');

        $this->assertSame(2, $component->get('importResults')['imported']);
        $this->assertStringContainsString('Row 3', $component->get('importResults')['errors'][0]);
        $this->assertNull(Product::where('name', 'Metal Frame')->sole()->batch_number);
        $this->assertSame('TRS-01', Product::where('name', 'Tears')->sole()->batch_number);
    }

    public function test_drugs_missing_a_batch_or_date_are_flagged_on_their_own_tab(): void
    {
        $this->ownerOn('clinic-pro');
        $drugs = $this->category('Drugs', 'drug');
        $frames = $this->category('Frames', 'frame');
        Product::factory()->create(['user_id' => auth()->id(), 'category_id' => $drugs->id, 'name' => 'Old Drops', 'batch_number' => null, 'manufacture_date' => null, 'expiry_date' => null]);
        Product::factory()->create(['user_id' => auth()->id(), 'category_id' => $drugs->id, 'name' => 'Good Drops']);
        Product::factory()->create(['user_id' => auth()->id(), 'category_id' => $frames->id, 'name' => 'Plain Frame', 'batch_number' => null, 'manufacture_date' => null, 'expiry_date' => null]);

        Livewire::test(ProductsComponent::class)->assertSee('Missing batch/expiry')->assertSee('Missing')
            ->set('activeTab', 'missing-batch')->assertSee('Old Drops')->assertDontSee('Good Drops')->assertDontSee('Plain Frame');
    }

    public function test_the_clean_up_clears_made_up_values_and_keeps_real_drug_batches(): void
    {
        $this->ownerOn('clinic-pro');
        $drugs = $this->category('Drugs', 'drug');
        $frames = $this->category('Frames', 'frame');
        $made = fn (array $a) => Product::factory()->create($a + ['user_id' => auth()->id(), 'created_at' => '2026-01-10 09:00:00']);

        $frame = $made(['category_id' => $frames->id, 'name' => 'Frame A', 'batch_number' => 'FRM-ACE', 'manufacture_date' => '2025-11-01', 'expiry_date' => '2030-12-31', 'quantity' => 3]);
        $real = $made(['category_id' => $drugs->id, 'name' => 'Real Drops', 'batch_number' => 'TIM-2601', 'manufacture_date' => '2025-11-01', 'expiry_date' => '2027-09-30']);
        $imported = $made(['category_id' => $drugs->id, 'name' => 'Imported Drops', 'batch_number' => 'CLD-7125', 'manufacture_date' => '2026-01-10', 'expiry_date' => '2028-10-25']);
        $service = $made(['category_id' => $drugs->id, 'name' => 'Never Expires', 'batch_number' => 'SVC-AB12CD', 'manufacture_date' => '2026-01-10', 'expiry_date' => '2099-12-31']);
        DB::table('inventory_lots')->insert(['clinic_id' => $frame->clinic_id, 'branch_id' => app(\App\Support\Tenancy\TenantContext::class)->branchId(), 'product_id' => $frame->id,
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'batch_number' => 'FRM-ACE', 'expiry_date' => '2030-12-31', 'opening_quantity' => 3, 'quantity' => 3, 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('products:clear-placeholder-batches', ['--clinic' => $frame->clinic_id])->expectsOutputToContain('Nothing was changed')->assertSuccessful();
        $this->assertSame('FRM-ACE', $frame->fresh()->batch_number);

        $this->artisan('products:clear-placeholder-batches', ['--clinic' => $frame->clinic_id, '--commit' => true])->expectsOutputToContain('Cleared 3 products and 2 stock batches')->assertSuccessful();

        $values = fn (Product $p) => [$p->fresh()->batch_number, $p->fresh()->manufacture_date?->toDateString(), $p->fresh()->expiry_date?->toDateString()];
        $this->assertSame([null, null, null], $values($frame));
        $this->assertSame(['TIM-2601', '2025-11-01', '2027-09-30'], $values($real));
        $this->assertSame([null, null, null], $values($imported));
        $this->assertSame([null, null, null], $values($service));
        $this->assertNull(InventoryLot::withoutGlobalScopes()->where('product_id', $frame->id)->value('batch_number'));
        $this->assertSame(2, Product::missingBatchExpiry()->count());

        $this->artisan('products:clear-placeholder-batches', ['--clinic' => $frame->clinic_id])->expectsOutputToContain('Nothing to clear')->assertSuccessful();
    }
}
