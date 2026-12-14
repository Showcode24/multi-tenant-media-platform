<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Additive (rebuild design §5/§10): an encrypted copy of the subscriber's line password next to the existing
// hash (password) and plain copy (raw_password). raw_password is NOT changed or removed here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->text('line_password')->nullable()->after('raw_password');
        });

        DB::table('subscribers')->whereNotNull('raw_password')->where('raw_password', '!=', '')
            ->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('subscribers')->where('id', $row->id)
                        ->update(['line_password' => Crypt::encryptString($row->raw_password)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->dropColumn('line_password');
        });
    }
};
