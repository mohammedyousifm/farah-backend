<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserType;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\AuditLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Notifications\SystemNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Farah wallet. Money comes in three ways only: a refund, compensation or a reward.
 * There is no top-up. The customer pays an order from it when the balance covers the
 * whole amount; an order is never split between the wallet and a card.
 *
 * Every movement locks the user row, so two requests can never spend the same balance.
 */
class WalletService
{
    public const GATEWAY = 'wallet';

    /** Add money to a wallet. Call inside the transaction of whatever caused it (e.g. a refund). */
    public function credit(User $user, float $amount, WalletTransactionType $type, array $attributes = []): WalletTransaction
    {
        return $this->move($user, abs(round($amount, 2)), $type, $attributes);
    }

    /**
     * Compensation or a reward added by an admin, to a customer account only.
     *
     * Besides the limit per addition there are two running limits per day (Saudi day), both settings:
     * what all staff together may add to one customer, and what one staff member may add in total.
     * Compensating a complaint that was already compensated, or one whose order was refunded in full,
     * needs $acknowledged = true: the admin has seen the warning and confirms it on purpose.
     */
    public function grant(User $user, float $amount, WalletTransactionType $type, string $note, User $by, ?Complaint $complaint = null, bool $acknowledged = false): WalletTransaction
    {
        $amount = round($amount, 2);
        $max = (float) config('farah.wallet.max_grant');

        if (! in_array($type, WalletTransactionType::grantable(), true)) {
            throw new BusinessException(__('api.wallet.invalid_type'), 'invalid_type');
        }
        if ($user->type !== UserType::Customer) {
            throw new BusinessException(__('api.wallet.customers_only'), 'customers_only');
        }
        if ($amount <= 0 || $amount > $max) {
            throw new BusinessException(__('api.wallet.invalid_amount', ['max' => number_format($max, 2)]), 'invalid_amount');
        }
        if (blank(trim($note))) {
            throw new BusinessException(__('api.wallet.note_required'), 'note_required');
        }

        $transaction = DB::transaction(function () use ($user, $amount, $type, $note, $by, $complaint, $acknowledged) {
            // The customer row is locked first, so two additions at the same moment are counted one after the other.
            User::withTrashed()->whereKey($user->id)->lockForUpdate()->first();

            $today = $this->grantedToday();
            $customerLimit = (float) Setting::get('wallet_daily_grant_per_customer');
            $staffLimit = (float) Setting::get('wallet_daily_grant_per_staff');
            $toCustomer = round((float) (clone $today)->where('user_id', $user->id)->sum('amount'), 2);
            $byStaff = round((float) (clone $today)->where('created_by', $by->id)->sum('amount'), 2);

            if ($customerLimit > 0 && $toCustomer + $amount > $customerLimit + 0.001) {
                throw new BusinessException(__('api.wallet.daily_limit_customer', [
                    'limit' => number_format($customerLimit, 2), 'used' => number_format($toCustomer, 2), 'left' => number_format(max(0, $customerLimit - $toCustomer), 2),
                ]), 'daily_limit_customer');
            }
            if ($staffLimit > 0 && $byStaff + $amount > $staffLimit + 0.001) {
                throw new BusinessException(__('api.wallet.daily_limit_staff', [
                    'limit' => number_format($staffLimit, 2), 'used' => number_format($byStaff, 2), 'left' => number_format(max(0, $staffLimit - $byStaff), 2),
                ]), 'daily_limit_staff');
            }

            if ($complaint && ! $acknowledged && ($warning = $this->compensationWarning($complaint))) {
                throw new BusinessException($warning.' '.__('api.wallet.acknowledge_to_continue'), 'needs_acknowledgement');
            }

            return $this->move($user, $amount, $type, [
                'note' => $note,
                'created_by' => $by->id,
                'complaint_id' => $complaint?->id,
                'order_id' => $complaint?->order_id,
            ]);
        });

        AuditLog::record('wallet.granted', $user, [], array_filter([
            'amount' => $amount, 'type' => $type->value, 'note' => Str::limit($note, 200), 'complaint_id' => $complaint?->id,
        ]));
        SystemNotification::send($user, 'wallet_'.$type->value, ['amount' => number_format($amount, 2)], ['wallet' => true]);

        return $transaction;
    }

    /**
     * Why compensating this complaint deserves a second look, or null: it was compensated before, or its
     * order was already refunded in full. Shown in the admin's window and enforced by grant().
     */
    public function compensationWarning(Complaint $complaint): ?string
    {
        $parts = [];
        $earlier = $this->compensations($complaint);

        if ($earlier->isNotEmpty()) {
            $parts[] = __('api.wallet.already_compensated', [
                'amount' => number_format((float) $earlier->sum('amount'), 2),
                'count' => $earlier->count(),
                'date' => $earlier->last()->created_at->timezone(config('farah.timezone'))->format('Y-m-d H:i'),
            ]);
        }

        $order = $complaint->order;
        if ($order && $order->refundableAmount() <= 0.001 && $order->refunded_amount > 0) {
            $parts[] = __('api.wallet.order_fully_refunded', ['number' => $order->number, 'amount' => number_format($order->refunded_amount, 2)]);
        }

        return $parts ? implode(' ', $parts) : null;
    }

    /** Compensation already added for this complaint, minus the ones that were reversed. */
    public function compensations(Complaint $complaint)
    {
        return WalletTransaction::where('complaint_id', $complaint->id)
            ->where('type', WalletTransactionType::Compensation)
            ->whereNotIn('id', WalletTransaction::whereNotNull('reverses_id')->select('reverses_id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Take back an addition made by mistake: one negative movement linked to the original, once, and only
     * while the customer still has that much in the wallet (a wallet never goes below zero).
     */
    public function reverseGrant(WalletTransaction $original, User $by, string $reason): WalletTransaction
    {
        if (! in_array($original->type, WalletTransactionType::grantable(), true) || $original->amount <= 0) {
            throw new BusinessException(__('api.wallet.not_reversible'), 'not_reversible');
        }
        if (blank(trim($reason))) {
            throw new BusinessException(__('api.wallet.note_required'), 'note_required');
        }

        $reversal = DB::transaction(function () use ($original, $by, $reason) {
            $user = User::withTrashed()->whereKey($original->user_id)->lockForUpdate()->firstOrFail();

            if (WalletTransaction::where('reverses_id', $original->id)->exists()) {
                throw new BusinessException(__('api.wallet.already_reversed'), 'already_reversed');
            }
            if ((float) $user->wallet_balance < $original->amount - 0.001) {
                throw new BusinessException(__('api.wallet.reverse_spent', ['balance' => number_format((float) $user->wallet_balance, 2)]), 'reverse_spent');
            }

            return $this->move($user, -$original->amount, WalletTransactionType::Reversal, [
                'note' => $reason,
                'created_by' => $by->id,
                'reverses_id' => $original->id,
                'complaint_id' => $original->complaint_id,
                'order_id' => $original->order_id,
            ]);
        });

        AuditLog::record('wallet.reversed', User::withTrashed()->findOrFail($original->user_id), [], ['amount' => $original->amount, 'reverses_id' => $original->id, 'note' => Str::limit($reason, 200)]);

        return $reversal;
    }

    /** Additions made by staff since the start of today in Saudi time, net of the ones reversed today. */
    private function grantedToday()
    {
        $start = now(config('farah.timezone'))->startOfDay()->utc();

        return WalletTransaction::whereIn('type', [WalletTransactionType::Compensation, WalletTransactionType::Reward, WalletTransactionType::Reversal])
            ->whereNotNull('created_by')
            ->where('created_at', '>=', $start);
    }

    /** Pay a pending order from the wallet. The balance must cover the whole order. */
    public function pay(User $user, Order $order, PaymentService $payments): Payment
    {
        // Taken before but not confirmed (the first attempt broke off): finish that one, never take it twice.
        if ($order->user_id === $user->id && ($paid = $payments->unconfirmedPayment($order->fresh()))) {
            $payments->markPaid($paid);

            return $paid->fresh('orders');
        }

        app(OrderService::class)->assertPayable($order, $user); // releases and refuses an order whose payment window ended

        $payment = DB::transaction(function () use ($user, $order, $payments) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($order->user_id !== $user->id || $order->status !== OrderStatus::PendingPayment || $order->holdExpired()) {
                throw new BusinessException(__('api.payments.order_not_payable'), 'order_not_payable');
            }

            // A twin tap took the money while this one waited for the lock: finish its payment below.
            if ($paid = $payments->unconfirmedPayment($order)) {
                return $paid;
            }

            // Locked before the payment row points at this customer: two orders paid at once wait, never deadlock.
            $balance = (float) User::whereKey($user->id)->lockForUpdate()->value('wallet_balance');
            if ($balance < $order->total - 0.001) {
                throw new BusinessException(__('api.wallet.not_enough'), 'wallet_not_enough');
            }

            $payment = Payment::create([
                'reference' => (string) Str::uuid(),
                'user_id' => $user->id,
                'amount' => $order->total,
                'currency' => config('farah.currency'),
                'gateway' => self::GATEWAY,
                // Paid from this moment: the money leaves the wallet in this same transaction. If anything breaks
                // before the order is confirmed, PaymentService::finishPaid() completes it or gives the money back.
                'status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'method' => self::GATEWAY,
                'payload' => ['order_ids' => [$order->id]],
            ]);

            $this->move($user, -$order->total, WalletTransactionType::Payment, ['order_id' => $order->id, 'payment_id' => $payment->id]);
            $order->update(['payment_id' => $payment->id]);

            return $payment;
        });

        // Confirms the order; if the slots are gone the money goes straight back to the wallet.
        $payments->markPaid($payment);

        return $payment->fresh('orders');
    }

    public function balance(User $user): float
    {
        return round((float) User::whereKey($user->id)->value('wallet_balance'), 2);
    }

    private function move(User $user, float $amount, WalletTransactionType $type, array $attributes): WalletTransaction
    {
        return DB::transaction(function () use ($user, $amount, $type, $attributes) {
            $balance = round((float) User::withTrashed()->whereKey($user->id)->lockForUpdate()->value('wallet_balance') + $amount, 2);

            if ($balance < 0) {
                throw new BusinessException(__('api.wallet.not_enough'), 'wallet_not_enough');
            }

            User::withTrashed()->whereKey($user->id)->update(['wallet_balance' => $balance]);
            $user->wallet_balance = $balance;
            $user->syncOriginalAttribute('wallet_balance');

            return WalletTransaction::create($attributes + [
                'user_id' => $user->id,
                'type' => $type,
                'amount' => round($amount, 2),
                'balance_after' => $balance,
            ]);
        });
    }
}
