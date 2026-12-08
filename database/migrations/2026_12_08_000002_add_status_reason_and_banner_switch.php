<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Why an account was suspended (kept and shown to the team), and a switch to hide one home banner without deleting it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('status_reason', 1000)->nullable()->after('status');
        });
        Schema::table('home_section_items', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('sort_order');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('status_reason');
        });
        Schema::table('home_section_items', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
