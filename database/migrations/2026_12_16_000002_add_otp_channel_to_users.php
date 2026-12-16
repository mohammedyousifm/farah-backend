<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Where a person's dashboard codes go: email, sms or both. One choice for every code. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('otp_channel', 8)->default('email')->after('has_sms_authentication');
        });

        // People who already sign in with a code keep receiving it where they chose.
        DB::table('users')->where('has_sms_authentication', true)->where('has_email_authentication', false)->update(['otp_channel' => 'sms']);
        DB::table('users')->where('has_sms_authentication', true)->where('has_email_authentication', true)->update(['otp_channel' => 'both']);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('otp_channel'));
    }
};
