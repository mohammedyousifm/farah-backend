<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suspending a provider suspends its published stores; reactivating it must bring back those stores only,
 * not one an admin had suspended on its own for a reason of its own. The flag says which is which.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            $table->boolean('suspended_with_provider')->default(false)->after('status');
        });

        // Stores already suspended because their provider is: a store suspended on its own always carries a reason.
        DB::table('venues')
            ->where('status', 'suspended')
            ->whereNull('rejection_reason')
            ->whereIn('provider_id', DB::table('providers')->where('status', 'suspended')->select('id'))
            ->update(['suspended_with_provider' => true]);
    }

    public function down(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            $table->dropColumn('suspended_with_provider');
        });
    }
};
