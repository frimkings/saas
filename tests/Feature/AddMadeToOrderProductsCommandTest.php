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
        $this->assertCount(7, $lenses->pluck('batch_number')->unique());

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
            '--category' => 'Drugs', '--prefix' => 'DRG', '--stocked' => true, '--commit' => true])
            ->expectsOutputToContain('Added 1 of 1 products')->assertSuccessful();

        $drug = $this->lenses()['Olhotem Tartrate'];
        $this->assertFalse((bool) $drug->made_to_order);
        $this->assertEquals(30, $drug->selling_price);
        $this->assertEquals(8.75, $drug->cost_price);
        $this->assertSame(0, (int) $drug->quantity, 'stock is booked separately with stock:opening');
    }
}
