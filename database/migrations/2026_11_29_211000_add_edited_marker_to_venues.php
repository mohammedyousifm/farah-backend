<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A published store stays live when its owner edits it. A change to its identity (name, city, address,
 * map point) is only marked here for the admins to look at after the fact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable()->after('published_at');
            $table->json('edited_fields')->nullable()->after('edited_at');
        });
    }

    public function down(): void
    {
        Schema::table('venues', function (Blueprint $table) {
            $table->dropColumn(['edited_at', 'edited_fields']);
        });
    }
};
