<?php

namespace Tests\Feature\Provider;

use App\Filament\Provider\Pages\MyPlan;
use App\Filament\Provider\Resources\SubscriptionInvoices\Pages\ListSubscriptionInvoices;
use App\Filament\Provider\Resources\SubscriptionInvoices\SubscriptionInvoiceResource;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Notifications\SubscriptionInvoiceMail;
use App\Services\PaymentService;
use App\Services\SubscriptionInvoiceService;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/** Plan prices are without VAT: the tax is shown and added before paying, and each payment has one invoice. */
class SubscriptionInvoiceTest extends ProviderPanelTestCase
{
    private function plan(float $price = 499): Plan
    {
        return Plan::create(['name_ar' => 'احترافية', 'name_en' => 'Pro', 'price' => $price, 'duration_days' => 30]);
    }

    private function pay(Plan $plan): Payment
    {
        $payment = app(SubscriptionService::class)->buy($this->provider->fresh(), $plan, $this->owner);
        app(PaymentService::class)->markPaid($payment, 'pay_'.$payment->id, 'mada');

        return $payment->fresh();
    }

    public function test_the_window_shows_the_vat_and_exactly_that_total_is_charged(): void
    {
        $plan = $this->plan();
        $this->asOwner();

        $page = Livewire::test(MyPlan::class)->mountAction('buy', ['plan' => $plan->id, 'price' => 499]);
        $page->assertMountedActionModalSee(['499.00', '74.85', '573.85']);
        $this->assertSame(0, Payment::count(), 'opening the window charges nothing');

        $page->callMountedAction()->assertRedirect(Payment::sole()->checkout_url);
        $this->assertEquals(573.85, Payment::sole()->amount);
    }

    public function test_a_price_changed_while_the_window_was_open_is_not_charged(): void
    {
        $plan = $this->plan();
        $this->asOwner();
        $page = Livewire::test(MyPlan::class)->mountAction('buy', ['plan' => $plan->id, 'price' => 499]);
        $plan->update(['price' => 600]);

        $page->callMountedAction()->assertNotified(__('provider.plans.price_changed'));
        $this->assertSame(0, Payment::count());
    }

    public function test_a_paid_plan_has_one_invoice_with_the_vat_and_it_is_emailed_once(): void
    {
        Notification::fake();
        $this->provider->update(['vat_number' => '300000000000003']);
        $payment = $this->pay($this->plan());

        $invoice = SubscriptionInvoice::sole();
        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{6}$/', $invoice->number);
        $this->assertSame([499.0, 15.0, 74.85, 573.85], [$invoice->net, $invoice->vat_rate, $invoice->vat_amount, $invoice->total]);
        $this->assertSame('300000000000003', $invoice->buyer['vat_number']);
        $this->assertNotNull($invoice->ends_at);

        // The gateway calling again, or the scheduler passing by, adds nothing.
        app(PaymentService::class)->markPaid($payment);
        app(SubscriptionInvoiceService::class)->issue($payment);
        $this->assertSame(1, SubscriptionInvoice::count());
        Notification::assertSentToTimes($this->owner, SubscriptionInvoiceMail::class, 1);

        // The e-mail carries the amounts and the PDF.
        $mail = (new SubscriptionInvoiceMail($invoice))->toMail($this->owner);
        $this->assertStringContainsString('573.85', implode(' ', $mail->introLines));
        $this->assertSame($invoice->number.'.pdf', $mail->rawAttachments[0]['name']);
        $this->assertStringStartsWith('%PDF', $mail->rawAttachments[0]['data']);

        // A later change of the store's name does not rewrite the invoice.
        $name = $invoice->buyer['name_ar'];
        $this->provider->update(['name_ar' => 'اسم جديد', 'legal_name' => 'اسم جديد']);
        $this->assertSame($name, $invoice->fresh()->buyer['name_ar']);
    }

    public function test_a_missed_invoice_is_issued_by_the_scheduler_but_never_for_payments_before_invoices(): void
    {
        $payment = $this->pay($this->plan());
        SubscriptionInvoice::query()->delete();
        $this->travel(2)->minutes();

        $this->assertSame(1, app(SubscriptionInvoiceService::class)->issueMissing());
        $this->assertSame(0, app(SubscriptionInvoiceService::class)->issueMissing());

        SubscriptionInvoice::query()->delete();
        $payment->update(['payload' => ['subscription_id' => $payment->payload['subscription_id']]]);
        $this->assertSame(0, app(SubscriptionInvoiceService::class)->issueMissing());
    }

    public function test_a_store_sees_its_own_invoices_only(): void
    {
        $this->pay($this->plan());
        $invoice = SubscriptionInvoice::sole();

        $this->get($invoice->pdfUrl())->assertForbidden();

        $this->asOwner();
        Livewire::test(ListSubscriptionInvoices::class)->assertCanSeeTableRecords([$invoice])->assertSee('573.85');
        $this->get(SubscriptionInvoiceResource::getUrl())->assertOk()->assertSee('الفواتير');
        $pdf = $this->get($invoice->pdfUrl())->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // Another store's invoice is not reachable, by the list or by its link.
        $other = $this->provider->replicate(['slug'])->fill(['slug' => 'another-store']);
        $other->save();
        $invoice->update(['provider_id' => $other->id]);
        Livewire::test(ListSubscriptionInvoices::class)->assertCanNotSeeTableRecords([$invoice]);
        $this->assertContains($this->get($invoice->pdfUrl())->getStatusCode(), [403, 404]);
    }
}
