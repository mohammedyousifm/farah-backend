<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The invoice a store gets for a plan it paid online. A record: everything printed on it is copied here once. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 24)->unique(); // same yearly series as the customers' invoices
            $table->foreignId('provider_id')->constrained()->restrictOnDelete();
            $table->foreignId('provider_subscription_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete(); // one payment, one invoice
            $table->timestamp('issued_at');
            $table->string('plan_name_ar');
            $table->string('plan_name_en')->nullable();
            $table->unsignedInteger('duration_days');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->decimal('net', 10, 2);
            $table->decimal('vat_rate', 5, 2);
            $table->decimal('vat_amount', 10, 2);
            $table->decimal('total', 10, 2);
            $table->string('currency', 3);
            $table->json('seller');
            $table->json('buyer');
            $table->timestamps();

            $table->index(['provider_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_invoices');
    }
};
