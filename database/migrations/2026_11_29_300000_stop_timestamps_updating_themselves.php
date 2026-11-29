<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MySQL / MariaDB quietly give the first NOT NULL `timestamp` column of a table
 * "DEFAULT current_timestamp() ON UPDATE current_timestamp()". On `otp_codes.expires_at` that meant every
 * UPDATE of the row (a wrong attempt, consuming the code) rewrote the expiry with the database clock:
 * a sign-in code stayed valid for hours after one wrong guess (or died at once on a UTC server).
 *
 * The expiry is now a plain timestamp that only the application writes. Any other column that picked up
 * the same hidden rule is cleaned the same way, so the fix also holds on servers set up differently.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = DB::select(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c, COLUMN_TYPE AS type, IS_NULLABLE AS nullable
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND LOWER(EXTRA) LIKE '%on update%'"
        );

        foreach ($columns as $column) {
            $null = $column->nullable === 'YES' ? 'NULL DEFAULT NULL' : 'NOT NULL DEFAULT CURRENT_TIMESTAMP';

            DB::statement("ALTER TABLE `{$column->t}` MODIFY `{$column->c}` {$column->type} {$null}");
        }
    }

    public function down(): void
    {
        // Nothing to bring back: the old behaviour was the bug.
    }
};
