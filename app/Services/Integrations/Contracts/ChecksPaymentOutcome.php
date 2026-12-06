<?php

namespace App\Services\Integrations\Contracts;

use App\Models\Payment;

/**
 * A gateway that can be asked what happened to a checkout. Used when the payer comes back from the gateway's
 * page and before an unpaid checkout is closed, so a payment whose webhook is late (or lost) is never missed.
 */
interface ChecksPaymentOutcome
{
    /**
     * The same shape as PaymentGateway::parseWebhook() when the checkout was paid, or null when it was not.
     * Throws when the gateway cannot be reached: "unknown" must never be read as "not paid".
     */
    public function outcome(Payment $payment): ?array;
}
