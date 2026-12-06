<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Integrations\Drivers\MoyasarPaymentGateway;
use App\Services\PaymentService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the payment gateway sends the payer after its own page (paid, refused, or "back"). Nothing in the link
 * says what happened: the gateway is asked, so the result shown here is the real one even when the webhook has
 * not arrived yet.
 */
class PaymentReturnController extends Controller
{
    public function __invoke(string $reference, string $token, PaymentService $payments): Response
    {
        abort_unless(hash_equals(MoyasarPaymentGateway::returnToken($reference), $token), 403);
        app()->setLocale('ar'); // the page is Arabic

        $payment = Payment::where('reference', $reference)->firstOrFail();

        try {
            $payments->reconcile($payment);
        } catch (\Throwable $e) {
            // The gateway did not answer: the page shows what is known now, and the webhook settles it.
            report($e);
        }

        return response(view('payments.result', [
            'payment' => $payment->fresh('orders'),
            'error' => null,
            'sandbox' => MoyasarPaymentGateway::testMode(),
        ]))->header('Cache-Control', 'no-store, private');
    }
}
