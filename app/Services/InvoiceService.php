<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exports\InvoicePdf;
use App\Models\Booking;
use App\Models\Order;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * The customer's invoice for a paid order.
 *
 * The seller is the provider, and Farah issues the invoice on the provider's behalf. A provider
 * with a VAT number gets a simplified tax invoice with the QR code ZATCA asks for (phase one:
 * seller, VAT number, time, total, VAT). A provider without one is not VAT-registered, so its
 * invoice is a plain invoice: no VAT line and no QR code.
 *
 * Nothing is stored except the number and its date: an invoice is always rebuilt from the order,
 * whose amounts are snapshots taken at payment and never edited afterwards.
 */
class InvoiceService
{
    /** Relations an invoice reads. */
    public const RELATIONS = ['provider.city', 'venue.city', 'user', 'bookings.activity', 'bookings.resource'];

    /** How long a PDF link works. It is opened outside the app, so it carries no sign-in token. */
    private const PDF_LINK_MINUTES = 15;

    /**
     * Gives a paid order its invoice number: the next one of the year, without gaps.
     * Safe to call again; an order keeps the number it has.
     */
    public function issue(Order $order): Order
    {
        if ($order->invoice_number || ! $order->isPaid()) {
            return $order;
        }

        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->invoice_number) {
                $order->setRawAttributes($locked?->getAttributes() ?? $order->getAttributes(), true);

                return;
            }

            $issuedAt = $locked->confirmed_at ?? now();

            $order->forceFill([
                'invoice_number' => $this->takeNumber($issuedAt),
                'invoice_issued_at' => $issuedAt,
            ])->save();
        }, attempts: 3);

        return $order;
    }

    /**
     * The next invoice number for an invoice issued at this moment. Call it inside the transaction that stores the
     * invoice, so a failure leaves no gap. Orders and plan payments share the one series.
     */
    public function takeNumber(\DateTimeInterface $issuedAt): string
    {
        // The invoice year is the year on the business clock (an order paid at 01:00 on 1 January is next year's).
        $year = (int) Carbon::instance($issuedAt)->setTimezone(AvailabilityService::timezone())->format('Y');

        return sprintf('INV-%d-%06d', $year, $this->nextNumber($year));
    }

    /**
     * The year's next invoice number, taken in one statement that locks the row for writing straight away.
     * (Reading it with insertOrIgnore + SELECT ... FOR UPDATE took a shared lock first; two payments confirmed
     * at the same moment then waited on each other and MySQL killed one: a deadlock, a 500 on the webhook and
     * a paid order left unconfirmed. Found by the load test.)
     */
    private function nextNumber(int $year): int
    {
        $bump = fn () => DB::update('UPDATE invoice_sequences SET `last` = LAST_INSERT_ID(`last` + 1) WHERE `year` = ?', [$year]);

        if ($bump() === 0) {
            DB::table('invoice_sequences')->insertOrIgnore(['year' => $year, 'last' => 0]); // first invoice of the year
            $bump();
        }

        return (int) DB::selectOne('SELECT LAST_INSERT_ID() AS n')->n;
    }

    /** Short form for the list. */
    public function summary(Order $order): array
    {
        return [
            'id' => $order->id,
            'number' => $order->invoice_number,
            'order_number' => $order->number,
            'issued_at' => $order->invoice_issued_at?->toIso8601String(),
            'is_tax_invoice' => $this->isTaxInvoice($order),
            'seller_name' => $this->sellerName($order),
            'venue_name' => $order->venue?->tr('name'),
            'total' => (float) $order->total,
            'currency' => $order->currency,
        ];
    }

    /** Everything printed on the invoice. */
    public function details(Order $order): array
    {
        $order->loadMissing(self::RELATIONS);

        $taxed = $this->isTaxInvoice($order);
        $total = (float) $order->total;
        $vat = $taxed ? (float) $order->vat_amount : 0.0;
        $net = round($total - $vat, 2);
        $lang = app()->getLocale() === 'ar' ? 'ar' : 'en';

        return [
            ...$this->summary($order),
            // The invoice is Farah's own: the store the booking is at is not named on it.
            'venue_name' => null,
            // Who issues it: the company that runs Farah, with its own register and VAT numbers. (The key stays
            // "seller" because the app reads it under that name.)
            'seller' => [
                'name' => $this->sellerName($order),
                'vat_number' => $taxed ? (string) config('farah.company.vat_number') : null,
                'cr_number' => config('farah.company.cr_number'),
                'address' => config('farah.company.address_'.$lang),
            ],
            'platform' => [
                'name' => config('farah.company.name_'.(app()->getLocale() === 'ar' ? 'ar' : 'en')),
                'cr_number' => config('farah.company.cr_number'),
                'address' => config('farah.company.address_'.(app()->getLocale() === 'ar' ? 'ar' : 'en')),
            ],
            'buyer' => [
                'name' => $order->customer_name ?: $order->user?->name,
                'phone' => $order->customer_phone ?: $order->user?->phone,
            ],
            'lines' => $order->bookings->map(fn (Booking $booking) => [
                // The place is named as part of what was bought (where the hour is spent), never as the seller.
                'description' => collect([$order->venue?->tr('name'), $booking->activity?->tr('name') ?? $booking->name, $booking->resource?->tr('name')])->filter()->unique()->implode(' · '),
                'starts_at' => $booking->starts_at?->toIso8601String(),
                'ends_at' => $booking->ends_at?->toIso8601String(),
                'quantity' => (int) $booking->slots,
                'unit_price' => (float) $booking->unit_price,
                'total' => (float) $booking->total,
                // Given back after the invoice was issued: the line stays (the invoice is a record) and is marked.
                'cancelled' => $booking->status === BookingStatus::Cancelled,
            ])->values()->all(),
            'discount' => (float) $order->discount,
            'net' => $net,
            'vat_rate' => $taxed && $net > 0 ? (int) round($vat / $net * 100) : 0,
            'vat_amount' => $vat,
            'refunded_amount' => (float) $order->refunded_amount,
            // What the customer has in fact paid once refunds are taken off, and the VAT inside that amount.
            'total_after_refund' => $after = round(max(0, $total - (float) $order->refunded_amount), 2),
            'vat_after_refund' => $total > 0 ? round($vat * $after / $total, 2) : 0.0,
            'qr' => $taxed ? $this->qrPayload($order) : null,
            'pdf_url' => $this->pdfUrl($order),
        ];
    }

    public function isTaxInvoice(Order $order): bool
    {
        // Farah issues every invoice, so it is a tax invoice whenever Farah itself is VAT-registered.
        return filled(config('farah.company.vat_number'));
    }

    /**
     * ZATCA phase-one QR content: five tag-length-value fields, Base64 encoded.
     * 1 seller name, 2 VAT number, 3 invoice time, 4 total with VAT, 5 VAT amount.
     */
    public function qrPayload(Order $order): string
    {
        return $this->qrContent(
            $this->sellerName($order),
            (string) config('farah.company.vat_number'),
            $order->invoice_issued_at ?? $order->confirmed_at ?? $order->created_at,
            (float) $order->total,
            (float) $order->vat_amount,
        );
    }

    /** The same five fields for any invoice Farah issues. */
    public function qrContent(string $seller, string $vatNumber, \DateTimeInterface $issuedAt, float $total, float $vat): string
    {
        $fields = [
            1 => $seller,
            2 => $vatNumber,
            3 => Carbon::instance($issuedAt)->utc()->format('Y-m-d\TH:i:s\Z'),
            4 => number_format($total, 2, '.', ''),
            5 => number_format($vat, 2, '.', ''),
        ];

        $tlv = '';
        foreach ($fields as $tag => $value) {
            $tlv .= chr($tag).chr(strlen($value)).$value; // strlen: the length is in bytes, as the standard asks
        }

        return base64_encode($tlv);
    }

    /** The QR code as a PNG data URI, for the PDF. */
    public function qrImage(Order $order): string
    {
        return $this->qrPng($this->qrPayload($order));
    }

    public function qrPng(string $content): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => true,
            'scale' => 6,
            'quietzoneSize' => 2,
        ])))->render($content);
    }

    public function pdf(Order $order): string
    {
        $details = $this->details($order);

        return (new InvoicePdf($details, $details['qr'] ? $this->qrImage($order) : null))->render();
    }

    public function pdfUrl(Order $order): string
    {
        return URL::temporarySignedRoute('invoices.pdf', now()->addMinutes(self::PDF_LINK_MINUTES), [
            'order' => $order->id,
            'lang' => app()->getLocale(),
        ]);
    }

    /** The issuer printed on every invoice: the company that runs Farah (never the store). */
    private function sellerName(Order $order): string
    {
        return (string) config('farah.company.name_'.(app()->getLocale() === 'ar' ? 'ar' : 'en'));
    }
}
