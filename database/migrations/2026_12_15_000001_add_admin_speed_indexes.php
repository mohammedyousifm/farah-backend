<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Indexes behind the admin dashboard, the reports and the bell: date ranges were scanning whole tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->index('confirmed_at', 'orders_confirmed_at_index'));
        Schema::table('bookings', fn (Blueprint $t) => $t->index('starts_at', 'bookings_starts_at_index'));
        Schema::table('ledger_entries', fn (Blueprint $t) => $t->index(['account', 'created_at'], 'ledger_entries_account_created_index'));
        Schema::table('notifications', fn (Blueprint $t) => $t->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_index'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropIndex('orders_confirmed_at_index'));
        Schema::table('bookings', fn (Blueprint $t) => $t->dropIndex('bookings_starts_at_index'));
        Schema::table('ledger_entries', fn (Blueprint $t) => $t->dropIndex('ledger_entries_account_created_index'));
        Schema::table('notifications', fn (Blueprint $t) => $t->dropIndex('notifications_notifiable_read_index'));
    }
};
