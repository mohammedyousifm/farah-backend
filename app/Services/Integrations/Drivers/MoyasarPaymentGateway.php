<?php

namespace App\Services\Integrations\Drivers;

use App\Models\Payment;
use App\Models\Setting;
use App\Services\Integrations\Contracts\ChecksPaymentOutcome;
use App\Services\Integrations\Contracts\ClosesCheckout;
use App\Services\Integrations\Contracts\PaymentGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Moyasar (https://docs.moyasar.com/api/api-introduction), PAYMENT_DRIVER=moyasar.
 *
 * - The payer pays on Moyasar's own page: every checkout is a Moyasar invoice and checkout_url is its hosted
 *   page, so no card data ever reaches this server. Until it is paid, payments.gateway_payment_id holds the
 *   invoice id; once paid it holds the Moyasar payment id (the one refunds are made against).
 * - Amounts travel in halalas (1 SAR = 100).
 * - Moyasar signs nothing: a webhook carries the shared secret in its body (secret_token). A "paid" event is
 *   therefore also read back from Moyasar with the secret key before it is believed.
 * - A declined card is not the end of a checkout: the payer can try again on the same page, so only "paid"
 *   changes anything here. Unpaid checkouts are closed by the scheduler (PaymentService::closeAbandoned).
 */
class MoyasarPaymentGateway implements ChecksPaymentOutcome, ClosesCheckout, PaymentGateway
{
    public const NAME = 'moyasar';

    /** Webhook events this platform acts on. The others are acknowledged and kept for the record only. */
    public const EVENTS = ['payment_paid', 'payment_failed', 'payment_refunded', 'payment_voided'];

    /** How Moyasar names a card scheme / wallet → how payments.method names it. */
    private const METHODS = ['master' => 'mastercard', 'creditcard' => 'card'];

    public function createCheckout(Payment $payment, array $meta = []): array
    {
        $return = route('payments.return', ['reference' => $payment->reference, 'token' => self::returnToken($payment->reference)]);

        $invoice = $this->http()->post('invoices', [
            'amount' => self::halalas($payment->amount),
            'currency' => $payment->currency,
            'description' => $this->description($meta),
            // Where the payer lands afterwards. The page asks Moyasar what happened: nothing in the link is trusted.
            'success_url' => $return,
            'back_url' => $return,
            // The page stops taking money when the payment window of the order ends.
            'expired_at' => now()->addMinutes((int) Setting::get('order_payment_timeout_minutes'))->toIso8601String(),
            // For whoever reads the invoice in Moyasar's dashboard; this platform matches by the invoice id.
            'metadata' => ['payment_reference' => $payment->reference],
        ])->throw()->json();

        if (empty($invoice['id']) || empty($invoice['url'])) {
            throw new \RuntimeException('Moyasar returned an invoice without an id or a page link.');
        }

        // Moyasar's link opens its page in English; the payers here read Arabic.
        $url = preg_replace('/([?&])lang=[a-z]{2}/', '$1lang=ar', (string) $invoice['url']);

        return ['id' => (string) $invoice['id'], 'checkout_url' => str_contains($url, 'lang=') ? $url : $url.(str_contains($url, '?') ? '&' : '?').'lang=ar'];
    }

    public function refund(Payment $payment, float $amount, string $reason = ''): array
    {
        $response = $this->http()->post('payments/'.rawurlencode((string) $payment->gateway_payment_id).'/refund', [
            'amount' => self::halalas($amount),
        ]);

        if (! $response->successful()) {
            return ['id' => null, 'status' => 'failed', 'message' => (string) ($response->json('message') ?? $response->status())];
        }

        $body = (array) $response->json();

        return [
            // Moyasar gives a refund no id of its own: the bank's refund reference when there is one, else the
            // payment id with the total refunded so far (so two partial refunds never share an id).
            'id' => ($body['source']['refund_reference'] ?? null) ?: 'moyasar-'.($body['id'] ?? $payment->gateway_payment_id).'-'.($body['refunded'] ?? self::halalas($amount)),
            'status' => 'succeeded',
        ];
    }

    /** Moyasar has no signature header: the secret chosen for the webhook comes back inside the body. */
    public function verifySignature(string $payload, ?string $signature): bool
    {
        $secret = (string) config('farah.integrations.payment.webhook_secret');
        if ($secret === '' || $secret === 'change-me') {
            return false;
        }

        $body = json_decode($payload, true);
        $token = is_array($body) ? ($body['secret_token'] ?? null) : null;

        return is_string($token) && hash_equals($secret, $token);
    }

    public function parseWebhook(array $payload): array
    {
        $type = is_string($payload['type'] ?? null) ? $payload['type'] : null;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $ignored = ['event_id' => $payload['id'] ?? null, 'type' => $type, 'status' => 'ignored'] + self::blank();

        // A declined attempt: the page stays open for another try, so nothing is closed. It is only noted on
        // the checkout it belongs to, so the app can say why the order is still waiting.
        if ($type === 'payment_failed' && is_scalar($data['invoice_id'] ?? null)) {
            $ours = Payment::where('gateway', self::NAME)->where('gateway_payment_id', (string) $data['invoice_id'])->value('reference');
            $reason = is_array($data['source'] ?? null) && is_scalar($data['source']['message'] ?? null) ? (string) $data['source']['message'] : null;

            return $ours ? ['status' => 'declined', 'payment_reference' => $ours, 'failure_reason' => $reason] + $ignored : $ignored;
        }

        if ($type !== 'payment_paid' || empty($data['id'])) {
            return $ignored;
        }

        // Believed only once Moyasar itself confirms it, and only asked when the secret matched (a forged call
        // must not make this server call Moyasar).
        if (! $this->verifySignature((string) json_encode($payload), null)) {
            return $ignored;
        }
        $paid = $this->http()->get('payments/'.rawurlencode((string) $data['id']))->throw()->json();
        if (($paid['status'] ?? null) !== 'paid') {
            return $ignored;
        }

        return ['event_id' => $payload['id'] ?? null, 'type' => $type] + $this->normalise((array) $paid);
    }

    public function outcome(Payment $payment): ?array
    {
        if (blank($payment->gateway_payment_id)) {
            return null;
        }

        $invoice = (array) $this->http()->get('invoices/'.rawurlencode((string) $payment->gateway_payment_id))->throw()->json();
        $paid = collect($invoice['payments'] ?? [])->first(fn ($attempt) => is_array($attempt) && ($attempt['status'] ?? null) === 'paid');

        return $paid ? ['event_id' => null, 'type' => 'payment_paid'] + $this->normalise($paid + ['invoice_id' => $invoice['id'] ?? null]) : null;
    }

    /** Cancels the invoice, so its page takes no more money. Only an unpaid checkout still holds an invoice id. */
    public function closeCheckout(Payment $payment): void
    {
        if (blank($payment->gateway_payment_id)) {
            return;
        }

        $this->http()->timeout(10)->put('invoices/'.rawurlencode((string) $payment->gateway_payment_id).'/cancel')->throw();
    }

    /** Not guessable from the reference alone, and unchanged by whatever Moyasar adds to the return link. */
    public static function returnToken(string $reference): string
    {
        return substr(hash_hmac('sha256', 'payment-return:'.$reference, (string) config('app.key')), 0, 32);
    }

    /** True while the keys are Moyasar's test keys (no real money moves). */
    public static function testMode(): bool
    {
        return ! str_starts_with((string) config('farah.integrations.payment.moyasar.secret_key'), 'sk_live_');
    }

    public static function halalas(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /** A paid Moyasar payment in the shape PaymentService expects. */
    private function normalise(array $paid): array
    {
        $source = is_array($paid['source'] ?? null) ? $paid['source'] : [];
        $method = strtolower((string) (($source['company'] ?? null) ?: ($source['type'] ?? '')));

        // The checkout this payment belongs to: its invoice (or, for a direct payment, the payment itself).
        $ours = Payment::where('gateway', self::NAME)
            ->whereIn('gateway_payment_id', array_values(array_filter([$paid['invoice_id'] ?? null, $paid['id'] ?? null])))
            ->value('reference');

        return [
            'payment_reference' => $ours,
            'gateway_payment_id' => $paid['id'] ?? null,
            'status' => 'paid',
            'method' => (self::METHODS[$method] ?? $method) ?: null,
            'failure_reason' => null,
            'amount' => isset($paid['amount']) ? ((int) $paid['amount']) / 100 : null,
            'currency' => $paid['currency'] ?? null,
        ];
    }

    private static function blank(): array
    {
        return ['payment_reference' => null, 'gateway_payment_id' => null, 'method' => null, 'failure_reason' => null, 'amount' => null, 'currency' => null];
    }

    private function description(array $meta): string
    {
        return match (true) {
            ! empty($meta['orders']) => 'فرة - طلب '.implode('، ', (array) $meta['orders']),
            ! empty($meta['subscription']) => 'فرة - اشتراك باقة',
            default => 'فرة',
        };
    }

    private function http(): PendingRequest
    {
        $key = (string) config('farah.integrations.payment.moyasar.secret_key');
        if ($key === '') {
            throw new \RuntimeException('MOYASAR_SECRET_KEY is not set.');
        }

        // Basic auth: the secret key is the user name, the password stays empty.
        return Http::baseUrl(rtrim((string) config('farah.integrations.payment.moyasar.base_url'), '/'))
            ->withBasicAuth($key, '')->acceptJson()->asJson()->timeout(20)->connectTimeout(8);
    }
}
