<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            if (! Schema::hasColumn('content_items', 'stream_url')) {
                $table->string('stream_url', 500)->nullable()->after('source');
            }
            if (! Schema::hasColumn('content_items', 'logo_url')) {
                $table->string('logo_url', 500)->nullable()->after('stream_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            if (Schema::hasColumn('content_items', 'stream_url')) {
                $table->dropColumn('stream_url');
            }
            if (Schema::hasColumn('content_items', 'logo_url')) {
                $table->dropColumn('logo_url');
            }
        });
    }
};
