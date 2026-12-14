<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_groups') && ! Schema::hasColumn('user_groups', 'categories')) {
            Schema::table('user_groups', function (Blueprint $table) {
                $table->text('categories')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_groups') && Schema::hasColumn('user_groups', 'categories')) {
            Schema::table('user_groups', function (Blueprint $table) {
                $table->dropColumn('categories');
            });
        }
    }
};
