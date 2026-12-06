<?php

namespace Tests\Feature;

use App\Livewire\Admin\WhatsAppSettingsComponent;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\PaymentTransaction;
use App\Models\SaleItem;
use App\Models\Sales;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Receipts\ReceiptShareLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Receipt by WhatsApp link (5 Dec 2026): owner switch, off by default; the patient's link never touches the database. */
class ReceiptWhatsAppLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $cashier;
    private Sales $sale;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PatientDocument::uploadDisk());

        $this->owner = $this->userWith('Super Admin', 'Owner Ama');
        $this->cashier = $this->userWith('Cashier', 'Cashier Esi');
        $this->actingAs($this->cashier);

        $patient = Patient::create(['user_id' => $this->cashier->id, 'name' => 'Kojo Addo', 'contact' => '0208606385', 'gender' => 'Male', 'pxnumber' => 'KA-2612-001']);
        $this->sale = Sales::create(['user_id' => $this->cashier->id, 'patient_id' => $patient->id, 'business_line' => 'clinic',
            'transaction_id' => '05122026-2BYJKXLH', 'total_amount' => 65, 'amount_paid' => 65, 'payment_status' => 'paid']);
        SaleItem::create(['sale_id' => $this->sale->id, 'prescribed_quantity' => 1, 'dispensed_quantity' => 1, 'selling_price' => 65, 'subtotal' => 65]);
        PaymentTransaction::create(['sale_id' => $this->sale->id, 'amount' => 65, 'payment_method' => 'cash', 'collected_by' => $this->cashier->id]);
    }

    private function userWith(string $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function switchOn(): void
    {
        Setting::getSettings()->update(['whatsapp_receipt_links' => true]);
        Setting::forgetCached();
    }

    public function test_it_is_off_until_the_owner_switches_it_on(): void
    {
        $this->assertFalse((bool) Setting::getSettings()->whatsapp_receipt_links);
        $this->get(route('cashier.receipt.whatsapp', $this->sale->id))->assertNotFound();

        // The owner switches it in Settings → Receipts & Payments.
        $this->actingAs($this->owner);
        Livewire::test(\App\Livewire\Admin\ReceiptSettingsComponent::class)
            ->assertSet('whatsapp_receipt_links', false)
            ->assertSee('Send receipts by WhatsApp')
            ->set('whatsapp_receipt_links', true)
            ->call('save')->assertHasNoErrors()
            ->assertSet('whatsapp_receipt_links', true);
        Setting::forgetCached();
        $this->assertTrue((bool) Setting::getSettings()->whatsapp_receipt_links);

        // Communications → WhatsApp only says where it is.
        Livewire::test(WhatsAppSettingsComponent::class)
            ->assertSee('Settings → Receipts &amp; Payments', false)
            ->assertDontSee('toggleReceiptLinks');

        // Staff cannot open the owner's receipt settings.
        $this->actingAs($this->cashier);
        Livewire::test(\App\Livewire\Admin\ReceiptSettingsComponent::class)->assertForbidden();
    }

    public function test_the_button_saves_the_pdf_and_opens_whatsapp_with_the_link(): void
    {
        $this->switchOn();

        $response = $this->get(route('cashier.receipt.whatsapp', $this->sale->id));
        $location = $response->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://wa.me/233208606385?text=', $location);
        $text = rawurldecode(substr($location, strpos($location, '?text=') + 6));
        $this->assertStringContainsString('Hello Kojo,', $text);
        $this->assertStringContainsString('05122026-2BYJKXLH', $text);
        $this->assertStringContainsString('65.00', $text);
        $this->assertMatchesRegularExpression('#'.preg_quote(url('/r').'/', '#').'[A-Za-z0-9-]+#', $text);

        $this->assertCount(1, Storage::disk(PatientDocument::uploadDisk())->allFiles('receipt-links'));

        $log = SmsLog::sole();
        $this->assertSame(['whatsapp', 'handed_over', 'receipt_link', '233208606385'], [$log->channel, $log->status, $log->template_key, $log->recipient]);
        $this->assertSame($this->sale->patient_id, $log->patient_id);
    }

    public function test_staff_can_send_to_a_different_number_or_pick_the_chat(): void
    {
        $this->switchOn();

        $to = $this->get(route('cashier.receipt.whatsapp', ['saleId' => $this->sale->id, 'phone' => '024 123 4567']))->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/233241234567?text=', $to);

        $this->sale->patient->update(['contact' => '']);
        $none = $this->get(route('cashier.receipt.whatsapp', $this->sale->id))->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/?text=', $none);
    }

    public function test_a_cashier_cannot_send_someone_elses_sale(): void
    {
        $this->switchOn();
        $this->actingAs($this->userWith('Cashier', 'Cashier Yaw'));

        $this->get(route('cashier.receipt.whatsapp', $this->sale->id))->assertNotFound();
        $this->assertSame(0, SmsLog::count());
    }

    public function test_the_patient_opens_the_pdf_without_signing_in_or_touching_the_database(): void
    {
        $this->switchOn();
        $location = $this->get(route('cashier.receipt.whatsapp', $this->sale->id))->headers->get('Location');
        preg_match('#/r/([A-Za-z0-9-]+)#', rawurldecode($location), $m);
        $code = $m[1];

        auth()->logout();
        $this->flushSession();

        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });

        $this->get('/r/'.$code)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertCookieMissing(config('session.cookie'));
        $this->assertSame(0, $queries, 'Opening a receipt link must not wake the database.');

        // A changed code, or one past its 30 days, shows the expired page.
        $forged = substr($code, 0, -1).(str_ends_with($code, 'a') ? 'b' : 'a');
        $this->get('/r/'.$forged)->assertNotFound()->assertSee('This receipt link has expired');
        $this->travel(ReceiptShareLinks::DAYS + 1)->days();
        $this->get('/r/'.$code)->assertNotFound()->assertSee('ask the clinic to send it again');
        $this->assertSame(0, $queries);
    }

    public function test_expired_days_are_pruned_and_current_ones_kept(): void
    {
        $this->switchOn();
        $links = app(ReceiptShareLinks::class);
        $links->store('%PDF old');
        $this->travel(10)->days();
        $links->store('%PDF newer');

        $this->travel(ReceiptShareLinks::DAYS - 9)->days(); // the first day has passed, the second not yet
        $this->artisan('receipts:prune-links')->assertSuccessful();

        $files = Storage::disk(PatientDocument::uploadDisk())->allFiles('receipt-links');
        $this->assertCount(1, $files);
        $this->assertSame('%PDF newer', Storage::disk(PatientDocument::uploadDisk())->get($files[0]));
    }

    public function test_buttons_show_only_when_switched_on(): void
    {
        $this->actingAs($this->owner);
        $this->get(route('cashier.sales-records'))->assertOk()->assertDontSee('onclick="whatsAppCurrentReceipt()"', false);

        $this->switchOn();
        $this->get(route('cashier.sales-records'))->assertOk()->assertSee('onclick="whatsAppCurrentReceipt()"', false);
    }

    public function test_optical_receipts_go_through_their_own_route(): void
    {
        $this->actingAs($this->owner);
        $optical = Sales::create(['user_id' => $this->owner->id, 'business_line' => 'optical', 'transaction_id' => 'OPOS-TEST-1',
            'customer_name' => 'Ama Mensah', 'customer_phone' => '024 123 4567', 'total_amount' => 90, 'amount_paid' => 90, 'payment_status' => 'paid']);
        PaymentTransaction::create(['sale_id' => $optical->id, 'amount' => 90, 'payment_method' => 'cash', 'collected_by' => $this->owner->id]);

        $this->get(route('optical.receipt.whatsapp', $optical->id))->assertNotFound(); // off by default
        $this->switchOn();

        $location = $this->get(route('optical.receipt.whatsapp', $optical->id))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/233241234567?text=', $location);
        $this->assertStringContainsString('OPOS-TEST-1', rawurldecode($location));
        $this->assertSame('233241234567', SmsLog::sole()->recipient);

        // Each route takes only its own kind of sale.
        $this->get(route('cashier.receipt.whatsapp', $optical->id))->assertNotFound();
        $this->get(route('optical.receipt.whatsapp', $this->sale->id))->assertNotFound();
    }

    public function test_the_owner_can_switch_it_from_optical_settings(): void
    {
        // (The page itself needs a signed-in clinic; the switch is the same one as on Communications → WhatsApp.)
        $this->actingAs($this->owner);
        $page = new \App\Livewire\Optical\OpticalSettingsComponent;
        $page->toggleReceiptLinks();
        $this->assertTrue($page->receiptLinks);
        Setting::forgetCached();
        $this->assertTrue((bool) Setting::getSettings()->whatsapp_receipt_links);

        $this->actingAs($this->cashier);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new \App\Livewire\Optical\OpticalSettingsComponent)->toggleReceiptLinks();
    }

    /** Opens the patient's link from a WhatsApp redirect and returns the PDF response. */
    private function openLinkIn(string $location): \Illuminate\Testing\TestResponse
    {
        $this->assertTrue((bool) preg_match('#/r/([A-Za-z0-9-]+)#', rawurldecode($location), $m), $location);

        return $this->get('/r/'.$m[1])->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_the_visit_receipt_goes_by_whatsapp(): void
    {
        $this->get(route('cashier.visit-receipt.sale.whatsapp', $this->sale->id))->assertNotFound(); // off
        $this->switchOn();

        $location = $this->get(route('cashier.visit-receipt.sale.whatsapp', $this->sale->id))->assertRedirect()->headers->get('Location');
        $visit = \App\Models\PatientVisit::findOrFail($this->sale->fresh()->patient_visit_id);
        $this->assertStringStartsWith('https://wa.me/233208606385?text=', $location);
        $this->assertStringContainsString('visit '.$visit->visit_number, rawurldecode($location));
        $this->assertStringContainsString('Total: '.currency().' 65.00', rawurldecode($location));
        $this->openLinkIn($location);

        // Straight from the visit (the till's button), to a number typed by staff.
        $again = $this->get(route('cashier.visit-receipt.whatsapp', ['visit' => $visit, 'phone' => '0551112222']))->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/233551112222?text=', $again);
        $this->assertSame(['visit_receipt_link', 'visit_receipt_link'], SmsLog::pluck('template_key')->all());
    }

    public function test_the_refund_receipt_goes_by_whatsapp(): void
    {
        $refund = \App\Models\RefundLog::create(['sale_id' => $this->sale->id, 'request_type' => \App\Models\RefundLog::TYPE_REFUND,
            'status' => \App\Models\RefundLog::STATUS_PROCESSED, 'refund_number' => 'RF-77', 'refunded_amount' => 30, 'reason' => 'Returned',
            'reason_code' => 'other', 'initiated_by' => $this->cashier->id, 'processed_by' => $this->owner->id, 'processed_at' => now(),
            'original_payment_references' => [['payment_method' => 'cash', 'amount' => 65]]]);

        $this->get(route('refunds.receipt', $refund))->assertOk()->assertDontSee(route('refunds.receipt.whatsapp', $refund), false);
        $this->switchOn();
        $this->get(route('refunds.receipt', $refund))->assertSee(route('refunds.receipt.whatsapp', $refund), false);

        $location = $this->get(route('refunds.receipt.whatsapp', $refund))->assertRedirect()->headers->get('Location');
        $text = rawurldecode($location);
        $this->assertStringStartsWith('https://wa.me/233208606385?text=', $location);
        $this->assertStringContainsString('refund receipt RF-77 for receipt 05122026-2BYJKXLH', $text);
        $this->assertStringContainsString('Refunded: '.currency().' 30.00', $text);
        $this->openLinkIn($location);
        $this->assertSame('refund_receipt_link', SmsLog::sole()->template_key);

        // Someone who may not see the refund cannot send it.
        $this->actingAs($this->userWith('Cashier', 'Cashier Yaw'));
        $this->get(route('refunds.receipt.whatsapp', $refund))->assertForbidden();
    }
}
