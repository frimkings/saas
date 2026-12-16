<?php

namespace Tests\Feature;

use App\Livewire\Admin\ProductsComponent;
use App\Models\{Category, Product};
use App\Support\Access\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\ClinicOnPlan;
use Tests\TestCase;

/** 16 Dec 2026: the owner marks chosen services refundable after the doctor has seen the patient. */
class ServiceRefundToggleTest extends TestCase
{
    use RefreshDatabase, ClinicOnPlan;

    private function service(): Product
    {
        $services = Category::create(['name' => 'Services', 'type' => 'service', 'user_id' => auth()->id()]);

        return Product::create(['user_id' => auth()->id(), 'name' => 'Appointment Consultation', 'category_id' => $services->id,
            'made_to_order' => true, 'quantity' => 0, 'cost_price' => 0, 'selling_price' => 200]);
    }

    public function test_the_owner_marks_a_service_refundable_and_it_is_audited(): void
    {
        $this->ownerOn('clinic-pro');
        $service = $this->service();

        Livewire::test(ProductsComponent::class)->call('editProduct', $service->id)
            ->assertSet('state.refundable_after_consultation', false)
            ->assertSee('Refundable after the doctor has seen the patient')
            ->set('state.refundable_after_consultation', true)->call('updateProduct')->assertHasNoErrors();

        $this->assertTrue($service->fresh()->refundable_after_consultation);
        $this->assertDatabaseHas('audit_trails', ['event' => 'product.refundable_after_consultation', 'auditable_id' => $service->id]);

        Livewire::test(ProductsComponent::class)->call('editProduct', $service->id)
            ->set('state.refundable_after_consultation', false)->call('updateProduct')->assertHasNoErrors();
        $this->assertFalse($service->fresh()->refundable_after_consultation);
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
            ->set('state.refundable_after_consultation', true)->call('updateProduct')->assertHasNoErrors();

        $this->assertFalse($service->fresh()->refundable_after_consultation);
    }

    public function test_a_stocked_item_is_never_marked(): void
    {
        $this->ownerOn('clinic-pro');
        $drops = Category::create(['name' => 'Eye Drops', 'type' => 'other', 'tracks_batch_expiry' => false, 'user_id' => auth()->id()]);
        $drug = Product::create(['user_id' => auth()->id(), 'name' => 'Novagent', 'category_id' => $drops->id, 'quantity' => 5,
            'cost_price' => 10, 'selling_price' => 30, 'batch_number' => 'B1', 'manufacture_date' => now()->subYear()->toDateString(), 'expiry_date' => now()->addYear()->toDateString()]);

        Livewire::test(ProductsComponent::class)->call('editProduct', $drug->id)
            ->set('state.refundable_after_consultation', true)->call('updateProduct')->assertHasNoErrors();

        $this->assertFalse($drug->fresh()->refundable_after_consultation);
    }
}
