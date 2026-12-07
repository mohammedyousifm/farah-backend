<?php

namespace App\Services\Integrations\Contracts;

use App\Models\Payment;

/**
 * A gateway whose checkout page can be closed from here. Used when a checkout is no longer wanted (the order
 * was paid another way, withdrawn, or replaced by a newer checkout), so its page stops taking money instead
 * of charging a card that then has to be refunded.
 */
interface ClosesCheckout
{
    /** Throws when the gateway refused or could not be reached; the caller treats that as "still open". */
    public function closeCheckout(Payment $payment): void;
}
