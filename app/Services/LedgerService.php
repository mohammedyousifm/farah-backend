<?php

namespace App\Services;

use App\Enums\LedgerType;
use App\Exceptions\BusinessException;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Provider;
use App\Models\Refund;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Writes the double-sided financial record for every money movement.
 *
 * Provider account (what the platform owes the provider):
 *   sale +gross, commission -fee, refund -amount, commission_reversal +fee back,
 *   payout -net (when a settlement is paid), adjustment ±.
 * Platform account (platform revenue): commission +fee, commission_reversal -fee.
 *
 * Offline orders are paid to the provider directly, so only the commission
 * the provider owes is recorded; it is deducted from the next settlement.
 */
class LedgerService
{
    public function recordOrder(Order $order): void
    {
        if ($order->ledgerEntries()->exists()) {
            return; // idempotent
        }

        $availableAt = $this->availableAt($order);
        $base = ['provider_id' => $order->provider_id, 'order_id' => $order->id, 'available_at' => $availableAt];

        if ($order->channel === 'online') {
            $this->entry('provider', LedgerType::Sale, $order->total, __('ledger.sale', ['number' => $order->number]), $base);
        }

        if ($order->commission_amount > 0) {
            $this->entry('provider', LedgerType::Commission, -$order->commission_amount, __('ledger.commission', ['number' => $order->number]), $base);
            $this->entry('platform', LedgerType::Commission, $order->commission_amount, __('ledger.commission', ['number' => $order->number]), $base);
        }
    }

    public function recordRefund(Refund $refund): void
    {
        if (LedgerEntry::where('refund_id', $refund->id)->exists()) {
            return; // idempotent
        }

        $order = $refund->order;
        $base = [
            'provider_id' => $order->provider_id,
            'order_id' => $order->id,
            'refund_id' => $refund->id,
            // A refund follows the money it takes back: while the sale is still inside its hold period the
            // refund waits with it, so the two cancel out in "pending" and the available balance is not cut.
            'available_at' => $this->refundAvailableAt($order),
        ];

        if ($order->channel === 'online' && $refund->amount > 0) {
            $this->entry('provider', LedgerType::Refund, -$refund->amount, __('ledger.refund', ['number' => $refund->number]), $base);
        }

        if ($refund->commission_reversed > 0) {
            $this->entry('provider', LedgerType::CommissionReversal, $refund->commission_reversed, __('ledger.commission_reversal', ['number' => $refund->number]), $base);
            $this->entry('platform', LedgerType::CommissionReversal, -$refund->commission_reversed, __('ledger.commission_reversal', ['number' => $refund->number]), $base);
        }
    }

    /**
     * A manual correction on a provider's account. Never zero, never above the configured limit per entry
     * (Settings → ledger_adjustment_max), always with a written reason. Entries are append-only: a wrong
     * adjustment is corrected by a second one with the opposite sign.
     */
    public function adjustment(Provider $provider, float $amount, string $description): LedgerEntry
    {
        $amount = round($amount, 2);
        $max = (float) Setting::get('ledger_adjustment_max');

        if ($amount == 0.0) {
            throw new BusinessException(__('admin.ledger.amount_zero'), 'invalid_amount');
        }
        if ($max > 0 && abs($amount) > $max + 0.001) {
            throw new BusinessException(__('admin.ledger.amount_over_limit', ['max' => number_format($max, 2)]), 'invalid_amount');
        }
        if (mb_strlen(trim($description)) < 5) {
            throw new BusinessException(__('admin.ledger.reason_required'), 'reason_required');
        }

        return $this->entry('provider', LedgerType::Adjustment, $amount, trim($description), [
            'provider_id' => $provider->id,
            'available_at' => now(),
        ]);
    }

    /**
     * @return array{pending: float, available: float, in_settlement: float, paid_out: float, lifetime_sales: float, lifetime_commission: float}
     */
    public function balances(Provider $provider): array
    {
        $q = fn () => LedgerEntry::where('account', 'provider')->where('provider_id', $provider->id);
        $now = now();

        // Five of the six figures are plain sums over the provider's entries: one pass instead of five queries.
        $sums = $q()
            ->selectRaw('SUM(CASE WHEN settlement_id IS NULL AND available_at > ? THEN amount ELSE 0 END) AS pending', [$now])
            ->selectRaw('SUM(CASE WHEN settlement_id IS NULL AND available_at <= ? THEN amount ELSE 0 END) AS available', [$now])
            ->selectRaw('SUM(CASE WHEN type = ? THEN amount ELSE 0 END) AS payout', [LedgerType::Payout->value])
            ->selectRaw('SUM(CASE WHEN type = ? THEN amount ELSE 0 END) AS sales', [LedgerType::Sale->value])
            ->selectRaw('SUM(CASE WHEN type IN (?, ?) THEN amount ELSE 0 END) AS commission', [LedgerType::Commission->value, LedgerType::CommissionReversal->value])
            ->toBase()
            ->first();

        return [
            // earned but still inside the hold period
            'pending' => round((float) ($sums->pending ?? 0), 2),
            // free to be included in the next settlement
            'available' => round((float) ($sums->available ?? 0), 2),
            // attached to a settlement that is not paid yet
            'in_settlement' => round((float) $q()->whereNotNull('settlement_id')->where('type', '!=', LedgerType::Payout)
                ->whereHas('settlement', fn ($s) => $s->whereIn('status', ['draft', 'pending_approval', 'approved']))->sum('amount'), 2),
            // "+ 0.0" normalises -0.0 to 0.0 for display
            'paid_out' => round(-(float) ($sums->payout ?? 0), 2) + 0.0,
            'lifetime_sales' => round((float) ($sums->sales ?? 0), 2),
            'lifetime_commission' => round(-(float) ($sums->commission ?? 0), 2) + 0.0,
        ];
    }

    public function entry(string $account, LedgerType $type, float $amount, string $description, array $attributes = []): LedgerEntry
    {
        return LedgerEntry::create(array_merge($attributes, [
            'account' => $account,
            'type' => $type,
            'amount' => round($amount, 2),
            'description' => $description,
            'created_by' => auth()->id(),
        ]));
    }

    /** The release date of the order's sale entries when they are still held and not settled yet, otherwise now. */
    private function refundAvailableAt(Order $order): CarbonInterface
    {
        $held = LedgerEntry::where('order_id', $order->id)->where('account', 'provider')
            ->whereNull('refund_id')->whereNull('settlement_id')
            ->whereIn('type', [LedgerType::Sale, LedgerType::Commission])
            ->max('available_at');

        $held = $held ? Carbon::parse($held) : null;

        return $held && $held->isFuture() ? $held : now();
    }

    /** Funds are held until the last booked slot is over plus the configured hold days (BR-006). */
    private function availableAt(Order $order): CarbonInterface
    {
        $end = $order->bookings()->max('ends_at');
        $end = $end ? Carbon::parse($end) : now();
        $base = $end->isFuture() ? $end : now();

        return $base->copy()->addDays((int) Setting::get('settlement_hold_days'));
    }
}
