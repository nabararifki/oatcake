<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('shifts', 'is_auto_assignable')) {
            Schema::table('shifts', function (Blueprint $table) {
                $table->boolean('is_auto_assignable')->default(false)->after('is_active');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('shifts', 'is_auto_assignable')) {
            Schema::table('shifts', function (Blueprint $table) {
                $table->dropColumn('is_auto_assignable');
            });
        }
    }
};
