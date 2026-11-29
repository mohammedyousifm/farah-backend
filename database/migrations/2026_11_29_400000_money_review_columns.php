<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money fixes after the QA round (additive only):
 *  - refunds.requested_amount: what the customer asked for, kept when an admin approves a different amount;
 *  - refunds.keep_bookings: an approval for less than was asked that leaves the bookings with the customer;
 *  - provider_subscriptions.ended_notified_at: the owner was told once that the paid plan has ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->decimal('requested_amount', 12, 2)->nullable()->after('amount');
            $table->boolean('keep_bookings')->default(false)->after('items');
        });

        Schema::table('provider_subscriptions', function (Blueprint $table) {
            $table->timestamp('ended_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['requested_amount', 'keep_bookings']);
        });

        Schema::table('provider_subscriptions', function (Blueprint $table) {
            $table->dropColumn('ended_notified_at');
        });
    }
};
