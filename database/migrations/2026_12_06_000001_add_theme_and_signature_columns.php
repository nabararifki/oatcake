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
        if (! Schema::hasColumn('companies', 'theme_color')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->string('theme_color', 20)->nullable()->after('accent_color');
            });
        }

        if (! Schema::hasColumn('users', 'theme_color')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('theme_color', 20)->nullable()->after('theme');
            });
        }

        if (! Schema::hasColumn('users', 'signature_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('signature_path', 255)->nullable()->after('avatar_path');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('companies', 'theme_color')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('theme_color');
            });
        }

        if (Schema::hasColumn('users', 'theme_color')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('theme_color');
            });
        }

        if (Schema::hasColumn('users', 'signature_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('signature_path');
            });
        }
    }
};
