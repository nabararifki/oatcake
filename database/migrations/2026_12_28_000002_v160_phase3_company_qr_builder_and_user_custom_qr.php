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
        Schema::table('companies', function (Blueprint $table): void {
            if (! Schema::hasColumn('companies', 'qr_enabled')) {
                $table->boolean('qr_enabled')->default(false)->after('auto_assign_shift_on_clock_in');
            }
            if (! Schema::hasColumn('companies', 'qr_allow_user_custom')) {
                $table->boolean('qr_allow_user_custom')->default(false)->after('qr_enabled');
            }
            if (! Schema::hasColumn('companies', 'qr_template_fields')) {
                $table->jsonb('qr_template_fields')->nullable()->after('qr_allow_user_custom');
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'custom_qr_value')) {
                $table->string('custom_qr_value', 255)->nullable()->after('locale');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $dropCols = [];
            foreach (['qr_template_fields', 'qr_allow_user_custom', 'qr_enabled'] as $col) {
                if (Schema::hasColumn('companies', $col)) {
                    $dropCols[] = $col;
                }
            }
            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'custom_qr_value')) {
                $table->dropColumn('custom_qr_value');
            }
        });
    }
};
