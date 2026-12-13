<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE leave_request_approvals DROP CONSTRAINT IF EXISTS leave_request_approvals_action_check');
        DB::statement("ALTER TABLE leave_request_approvals ADD CONSTRAINT leave_request_approvals_action_check CHECK (action IN ('approved', 'rejected', 'revoked'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $hasRevokedRows = DB::table('leave_request_approvals')
            ->where('action', 'revoked')
            ->exists();

        DB::statement('ALTER TABLE leave_request_approvals DROP CONSTRAINT IF EXISTS leave_request_approvals_action_check');

        if ($hasRevokedRows) {
            DB::statement("ALTER TABLE leave_request_approvals ADD CONSTRAINT leave_request_approvals_action_check CHECK (action IN ('approved', 'rejected')) NOT VALID");
        } else {
            DB::statement("ALTER TABLE leave_request_approvals ADD CONSTRAINT leave_request_approvals_action_check CHECK (action IN ('approved', 'rejected'))");
        }
    }
};
