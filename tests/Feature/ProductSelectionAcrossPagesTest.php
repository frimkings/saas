<?php

namespace Tests\Feature;

use App\Livewire\Admin\ProductsComponent;
use App\Models\{Category, Product, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Ticks on the Products list survive moving between pages, "Select all" reaches every page, and Export uses the ticks. */
class ProductSelectionAcrossPagesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ticks_are_kept_across_pages_and_export_uses_them(): void
    {
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $owner = User::factory()->create();
        $owner->assignRole('Super Admin');
        $this->actingAs($owner);
        $category = Category::create(['user_id' => $owner->id, 'name' => 'Drugs '.uniqid(), 'type' => 'drug']);
        foreach (range(1, 12) as $i) {
            Product::factory()->create(['user_id' => $owner->id, 'category_id' => $category->id, 'name' => "Paged Drop {$i} ".uniqid(), 'cost_price' => 10, 'selling_price' => 20]);
        }
        $total = Product::notScans()->count();

        $component = Livewire::test(ProductsComponent::class)->set('selectAllPage', true);
        $pageOne = $component->get('selectedProductIds');
        $this->assertCount(10, $pageOne);

        // Page 2: page 1's ticks stay; the header box is unticked there.
        $component->call('gotoPage', 2)->assertSet('selectAllPage', false);
        $this->assertEqualsCanonicalizing($pageOne, $component->get('selectedProductIds'));
        $pageTwoId = Product::notScans()->latest()->skip(10)->value('id');
        $component->set('selectedProductIds', array_merge($pageOne, [$pageTwoId]));
        $this->assertCount(11, $component->get('selectedProductIds'));

        // Back on page 1 the header box is ticked; unticking it drops only page 1's rows.
        $component->call('gotoPage', 1)->assertSet('selectAllPage', true);
        $component->set('selectAllPage', false);
        $this->assertEquals([(int) $pageTwoId], array_map('intval', $component->get('selectedProductIds')));

        // Export with ticks: only the ticked product.
        $csv = $this->streamed($component->instance()->exportCsv());
        $this->assertSame(2, substr_count(trim($csv), "\n") + 1);

        // Select all reaches every page.
        $component->call('selectAllMatching');
        $this->assertCount($total, $component->get('selectedProductIds'));
        $component->assertSee("Export {$total} selected");
    }

    private function streamed($response): string
    {
        ob_start();
        $response->sendContent();
        return (string) ob_get_clean();
    }
}
