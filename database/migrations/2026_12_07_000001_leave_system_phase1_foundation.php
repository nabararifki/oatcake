<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('leave_ledger_allocations')) {
            Schema::create('leave_ledger_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('debit_entry_id')
                    ->constrained('leave_ledger_entries')
                    ->cascadeOnDelete();
                $table->foreignId('source_entry_id')
                    ->constrained('leave_ledger_entries')
                    ->cascadeOnDelete();
                $table->integer('allocated_amount');
                $table->timestampsTz();

                $table->index('debit_entry_id');
                $table->index('source_entry_id');
                $table->index(['debit_entry_id', 'source_entry_id'], 'leave_ledger_alloc_debit_source_idx');
            });
        }

        if (! Schema::hasColumn('leave_types', 'validity_days')) {
            Schema::table('leave_types', function (Blueprint $table): void {
                $table->smallInteger('validity_days')->nullable()->after('validity_months');
            });
        }

        if (! Schema::hasColumn('company_leave_type_settings', 'validity_days')) {
            Schema::table('company_leave_type_settings', function (Blueprint $table): void {
                $table->smallInteger('validity_days')->nullable()->after('validity_months');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leave_ledger_entries DROP CONSTRAINT IF EXISTS leave_ledger_entries_transaction_type_check');
            DB::statement("ALTER TABLE leave_ledger_entries ADD CONSTRAINT leave_ledger_entries_transaction_type_check CHECK (transaction_type IN ('accrual', 'credit', 'debit', 'expired', 'adjustment', 'refund'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leave_ledger_entries DROP CONSTRAINT IF EXISTS leave_ledger_entries_transaction_type_check');
            DB::statement("ALTER TABLE leave_ledger_entries ADD CONSTRAINT leave_ledger_entries_transaction_type_check CHECK (transaction_type IN ('accrual', 'credit', 'debit', 'expired', 'adjustment'))");
        }

        if (Schema::hasColumn('company_leave_type_settings', 'validity_days')) {
            Schema::table('company_leave_type_settings', function (Blueprint $table): void {
                $table->dropColumn('validity_days');
            });
        }

        if (Schema::hasColumn('leave_types', 'validity_days')) {
            Schema::table('leave_types', function (Blueprint $table): void {
                $table->dropColumn('validity_days');
            });
        }

        Schema::dropIfExists('leave_ledger_allocations');
    }
};
