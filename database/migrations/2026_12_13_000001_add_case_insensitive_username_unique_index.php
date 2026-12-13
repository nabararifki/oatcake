<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        $hasDuplicates = DB::table('users')
            ->selectRaw('LOWER(username) as lower_username')
            ->groupByRaw('LOWER(username)')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicates) {
            Log::warning('Skipping unique index users_username_lower_unique due to existing case-insensitive duplicate usernames; creating non-unique index instead.');
            DB::statement('CREATE INDEX IF NOT EXISTS users_username_lower_idx ON users (LOWER(username))');

            return;
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_username_lower_unique ON users (LOWER(username))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS users_username_lower_unique');
        DB::statement('DROP INDEX IF EXISTS users_username_lower_idx');
    }
};
