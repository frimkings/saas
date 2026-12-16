<?php

namespace Tests\Feature;

use App\Livewire\Admin\CategoryComponent;
use App\Livewire\Admin\ProductsComponent;
use App\Models\{Category, Product};
use App\Support\Access\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** 16 Dec 2026: the owner sets refunds per category and per product (the product's choice wins). */
class ServiceRefundToggleTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function service(): Product
    {
        $services = Category::create(['name' => 'Services', 'type' => 'service', 'user_id' => auth()->id()]);

        return Product::create(['user_id' => auth()->id(), 'name' => 'Appointment Consultation', 'category_id' => $services->id,
            'made_to_order' => true, 'quantity' => 0, 'cost_price' => 0, 'selling_price' => 200]);
    }

    public function test_the_owner_sets_refunds_on_a_product_and_it_is_audited(): void
    {
        $this->ownerOn('clinic-pro');
        $service = $this->service();

        Livewire::test(ProductsComponent::class)->call('editProduct', $service->id)
            ->assertSet('state.refundable', '')
            ->assertSee('As the category (locked once the doctor saves a consultation)')
            ->set('state.refundable', '1')->call('updateProduct')->assertHasNoErrors();

        $this->assertTrue($service->fresh()->refundable);
        $this->assertDatabaseHas('audit_trails', ['event' => 'product.refundable', 'auditable_id' => $service->id]);

        Livewire::test(ProductsComponent::class)->call('editProduct', $service->id)
            ->set('state.refundable', '')->call('updateProduct')->assertHasNoErrors();
        $this->assertNull($service->fresh()->refundable, 'Back to following the category.');
    }

    public function test_any_category_and_product_can_be_set_and_the_product_wins(): void
    {
        $this->ownerOn('clinic-pro');
        Livewire::test(CategoryComponent::class)
            ->set('state.name', 'Frames')->set('state.type', 'frame')->set('state.refundable', '0')
            ->call('createCategory')->assertHasNoErrors();
        $frames = Category::where('name', 'Frames')->sole();
        $this->assertFalse($frames->refundable);
        $this->assertDatabaseHas('audit_trails', ['event' => 'category.refundable', 'auditable_id' => $frames->id]);

        $frame = Product::create(['user_id' => auth()->id(), 'name' => 'AC', 'category_id' => $frames->id, 'quantity' => 0, 'cost_price' => 50, 'selling_price' => 150]);
        $this->assertFalse($frame->refundChoice(), 'Follows its category.');

        Livewire::test(ProductsComponent::class)->call('editProduct', $frame->id)
            ->assertSee('Refunds')->assertSee("As the category (can't be refunded)")
            ->set('state.refundable', '1')->call('updateProduct')->assertHasNoErrors();
        $this->assertTrue($frame->fresh()->refundChoice(), 'The product\'s own choice wins.');

        Livewire::test(CategoryComponent::class)->call('editCategoryModal', $frames->id)
            ->assertSet('state.refundable', '0')->set('state.refundable', '')->call('updateCategory')->assertHasNoErrors();
        $this->assertNull($frames->fresh()->refundable);
    }

    public function test_staff_without_settings_access_cannot_change_it(): void
    {
        $this->ownerOn('clinic-pro');
        $service = $this->service();
        $staff = null;
        foreach (['Manager', 'Secretary', 'Cashier'] as $role) {
            $user = $this->staff($role);
            if (Access::allows($user, 'inventory.manage') && ! Access::allows($user, 'settings.manage')) {
                $staff = $user;
                break;
            }
        }
        if (! $staff) {
            $this->markTestSkipped('No staff role here manages products without settings access.');
        }
        $this->signIn($staff);

        Livewire::test(ProductsComponent::class)->call('editProduct', $service->id)
            ->assertSee('The owner sets this.')
            ->set('state.refundable', '1')->call('updateProduct')->assertHasNoErrors();

        $this->assertNull($service->fresh()->refundable);
    }
}
