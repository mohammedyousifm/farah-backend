<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A held slot now knows when it ends, so availability and the booking guard compare real time
 * ranges per resource. Matching slot starts only (the old rule) stopped protecting a table as
 * soon as the provider changed the slot length or the opening time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_slots', function (Blueprint $table) {
            $table->dateTime('ends_at')->nullable()->after('starts_at');
            $table->index(['resource_id', 'ends_at']);
        });

        // Slots of a booking last as long as that booking's own slot length (snapshot on the booking).
        DB::table('booking_slots')->whereNotNull('booking_id')->orderBy('id')->chunkById(500, function ($rows) {
            $minutes = DB::table('bookings')->whereIn('id', $rows->pluck('booking_id')->unique())->pluck('slot_minutes', 'id');
            foreach ($rows as $row) {
                DB::table('booking_slots')->where('id', $row->id)->update([
                    'ends_at' => date('Y-m-d H:i:s', strtotime($row->starts_at.' UTC') + 60 * (int) ($minutes[$row->booking_id] ?? 60)),
                ]);
            }
        });

        // Slots closed by the provider last one slot of the activity as it is set today.
        DB::table('booking_slots')->whereNull('booking_id')->orderBy('id')->chunkById(500, function ($rows) {
            $minutes = DB::table('resources')->join('activities', 'activities.id', '=', 'resources.activity_id')
                ->whereIn('resources.id', $rows->pluck('resource_id')->unique())->pluck('activities.slot_minutes', 'resources.id');
            foreach ($rows as $row) {
                DB::table('booking_slots')->where('id', $row->id)->update([
                    'ends_at' => date('Y-m-d H:i:s', strtotime($row->starts_at.' UTC') + 60 * (int) ($minutes[$row->resource_id] ?? 60)),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('booking_slots', function (Blueprint $table) {
            $table->dropIndex(['resource_id', 'ends_at']);
            $table->dropColumn('ends_at');
        });
    }
};
