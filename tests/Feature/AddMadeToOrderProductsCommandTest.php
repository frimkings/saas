<?php

namespace Tests\Feature;

use App\Models\{Category, Clinic, Product, User};
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/** products:add-made-to-order gives a migrated clinic the lenses its old software never listed (Delcielo, 1 Dec 2026). */
class AddMadeToOrderProductsCommandTest extends TestCase
{
    use RefreshDatabase, GivesClinicsAccess;

    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $this->clinic = $this->activeClinic(['name' => 'Lens Test', 'slug' => 'lens-test', 'status' => 'active']);
        $branch = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->clinic->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        app(TenantContext::class)->set($user, $this->clinic, $branch, [$branch->id]);
        $user->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $lenses = Category::create(['user_id' => $user->id, 'name' => 'Lenses', 'type' => 'lens']);
        Product::create(['user_id' => $user->id, 'name' => 'Bifocal Blueblock Photochromic', 'category_id' => $lenses->id, 'batch_number' => 'OLD-1',
            'manufacture_date' => '2026-11-21', 'expiry_date' => '2028-11-21', 'quantity' => 0, 'cost_price' => 0, 'selling_price' => 900]);
        app(TenantContext::class)->clear();
    }

    private function lenses()
    {
        return Product::withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->get()->keyBy('name');
    }

    public function test_a_dry_run_adds_nothing(): void
    {
        $this->artisan('products:add-made-to-order', ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/delcielo-lenses-2026-12-01.csv'])
            ->expectsOutputToContain('Would add 6 of 7 products')->assertSuccessful();
        $this->assertCount(1, $this->lenses());
    }

    public function test_commit_adds_made_to_order_lenses_once(): void
    {
        $args = ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/delcielo-lenses-2026-12-01.csv', '--commit' => true];
        $this->artisan('products:add-made-to-order', $args)->expectsOutputToContain('Added 6 of 7 products')->assertSuccessful();

        $lenses = $this->lenses();
        $this->assertCount(7, $lenses);
        $progressive = $lenses['Progressive Blueblock Photochromic'];
        $this->assertTrue((bool) $progressive->made_to_order);
        $this->assertEquals(1380, $progressive->selling_price);
        $this->assertSame('lens', Category::withoutGlobalScopes()->find($progressive->category_id)->type);
        $this->assertTrue($progressive->canSupply(5), 'made to order sells without stock');
        $this->assertEquals(900, $lenses['Bifocal Blueblock Photochromic']->selling_price, 'an existing product is left alone');
        $this->assertNull($progressive->batch_number, 'lenses keep no batch number');
        $this->assertNull($progressive->expiry_date);

        $this->artisan('products:add-made-to-order', $args)->expectsOutputToContain('Added 0 of 7 products')->assertSuccessful();
        $this->assertCount(7, $this->lenses());
    }

    public function test_stocked_adds_a_counted_drug(): void
    {
        $user = User::first();
        app(TenantContext::class)->set($user, $this->clinic, $this->clinic->branches()->first(), [$this->clinic->branches()->first()->id]);
        Category::create(['user_id' => $user->id, 'name' => 'Drugs', 'type' => 'drug']);
        app(TenantContext::class)->clear();

        $this->artisan('products:add-made-to-order', ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/delcielo-drugs-2026-12-01.csv',
            '--category' => 'Drugs', '--stocked' => true, '--commit' => true])
            ->expectsOutputToContain('Added 1 of 1 products')->assertSuccessful();

        $drug = $this->lenses()['Olhotem Tartrate'];
        $this->assertFalse((bool) $drug->made_to_order);
        $this->assertEquals(30, $drug->selling_price);
        $this->assertEquals(8.75, $drug->cost_price);
        $this->assertSame(0, (int) $drug->quantity, 'stock is booked separately with stock:opening');
    }

    public function test_a_clinic_without_a_lenses_category_gets_one_only_on_commit(): void
    {
        Product::withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->forceDelete();
        Category::withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->forceDelete();
        $categories = fn () => Category::withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->get();
        $args = ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/advanced-eye-care-lenses-2026-12-02.csv'];

        $this->artisan('products:add-made-to-order', $args)->expectsOutputToContain('no category called "Lenses"')->assertFailed();
        $this->artisan('products:add-made-to-order', $args + ['--create-category' => 'lens'])
            ->expectsOutputToContain('Would add 13 of 25 products')->assertSuccessful();
        $this->assertCount(0, $categories(), 'a dry run creates nothing');

        $this->artisan('products:add-made-to-order', $args + ['--create-category' => 'lens', '--commit' => true])
            ->expectsOutputToContain('Added 13 of 25 products')->assertSuccessful();
        $this->artisan('products:add-made-to-order', $args + ['--create-category' => 'lens', '--commit' => true])
            ->expectsOutputToContain('Added 0 of 25 products')->assertSuccessful();
        $this->assertSame(['Lenses' => 'lens'], $categories()->pluck('type', 'name')->all());
        $this->assertTrue((bool) $categories()->first()->is_active);
        $this->assertSame([$categories()->first()->id], $this->lenses()->pluck('category_id')->unique()->values()->all());
        $this->assertCount(13, $this->lenses());

        // The refraction's "Available Lens Product" box lists them.
        $branch = $this->clinic->branches()->first();
        app(TenantContext::class)->set(User::first(), $this->clinic, $branch, [$branch->id]);
        $offered = Product::whereHas('category', fn ($q) => $q->where('name', 'Lenses'))->where('selling_price', '>', 0)->inStock()->count();
        app(TenantContext::class)->clear();
        $this->assertSame(13, $offered);
    }

    public function test_update_costs_changes_only_the_cost_of_lenses_already_there(): void
    {
        $args = ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/advanced-eye-care-lenses-2026-12-02.csv', '--update-costs' => true];

        $this->artisan('products:add-made-to-order', $args)->expectsOutputToContain('Would set the cost of 1 products')->assertSuccessful();
        $this->assertEquals(0, $this->lenses()['Bifocal Blueblock Photochromic']->cost_price);

        $this->artisan('products:add-made-to-order', $args + ['--commit' => true])->expectsOutputToContain('Set the cost of 1 products')->assertSuccessful();
        $bifocal = $this->lenses()['Bifocal Blueblock Photochromic'];
        $this->assertEquals(445, $bifocal->cost_price);
        $this->assertEquals(900, $bifocal->selling_price, 'the selling price is left alone');
        $this->assertEquals(142, $this->lenses()['Readers White']->cost_price, 'a missing lens is added with its cost');

        $this->artisan('products:add-made-to-order', $args + ['--commit' => true])->expectsOutputToContain('Set the cost of 0 products')->assertSuccessful();
        $this->assertCount(13, $this->lenses());
    }

    public function test_an_unpriced_lens_is_added_off_sale_until_the_file_prices_it(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lens');
        file_put_contents($file, "Name,Selling Price,Cost Price
SVL White,0,166
");
        $args = ['clinic' => $this->clinic->id, 'file' => $file, '--allow-unpriced' => true, '--update-costs' => true, '--commit' => true];

        $this->artisan('products:add-made-to-order', $args)->expectsOutputToContain('Added 1 of 1')->assertSuccessful();
        $lens = $this->lenses()['SVL White'];
        $this->assertEquals(166, $lens->cost_price);
        $this->assertFalse($lens->canSupply(), 'cannot be sold for nothing');

        file_put_contents($file, "Name,Selling Price,Cost Price
SVL White,400,170
");
        $this->artisan('products:add-made-to-order', $args)->assertSuccessful();
        $lens = $this->lenses()['SVL White'];
        $this->assertEquals(400, $lens->selling_price);
        $this->assertEquals(170, $lens->cost_price);
        $this->assertTrue($lens->canSupply());
        unlink($file);
    }

    public function test_the_advanced_list_adds_all_25(): void
    {
        $this->artisan('products:add-made-to-order', ['clinic' => $this->clinic->id, 'file' => 'database/catalogue/advanced-eye-care-lenses-2026-12-02.csv',
            '--allow-unpriced' => true, '--update-costs' => true, '--commit' => true])->expectsOutputToContain('Added 24 of 25')->assertSuccessful();
        $this->assertSame(12, $this->lenses()->where('selling_price', 0)->count());
        $this->assertSame(25, $this->lenses()->count());
    }
}
