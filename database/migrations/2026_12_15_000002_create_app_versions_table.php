<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The app versions per platform: the newest one in the store and the oldest one the server still accepts.
 * Replaces the two "minimum app version" settings; their values become the first rows, so nobody is refused
 * the day this runs. A phone also says which version it runs when it registers for notifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_versions', function (Blueprint $table) {
            $table->string('platform', 16)->primary(); // android | ios
            $table->string('latest', 24);
            $table->string('min_supported', 24);
            $table->timestamp('latest_since')->nullable(); // when "latest" was first seen: the wait before it can be required
            $table->timestamps();
        });

        foreach (['android', 'ios'] as $platform) {
            $minimum = trim((string) DB::table('settings')->where('key', 'min_app_version_'.$platform)->value('value'));
            $minimum = preg_match('/^\d+(\.\d+){1,3}$/', $minimum) ? $minimum : '1.0.0';

            DB::table('app_versions')->insert([
                'platform' => $platform, 'latest' => $minimum, 'min_supported' => $minimum,
                'latest_since' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('settings')->whereIn('key', ['min_app_version_ios', 'min_app_version_android'])->delete();

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->string('app_version', 24)->nullable()->after('platform');
            $table->index(['platform', 'app_version']);
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropIndex(['platform', 'app_version']);
            $table->dropColumn('app_version');
        });
        Schema::dropIfExists('app_versions');
    }
};
