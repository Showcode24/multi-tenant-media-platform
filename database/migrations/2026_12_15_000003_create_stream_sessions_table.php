<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per upstream connection attempt made by the streaming proxy (a playback usually makes several:
 * probes, seeks). No URLs, hosts or credentials are stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stream_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_line_id')->nullable()->constrained('provider_lines')->nullOnDelete();
            $table->string('gate_key', 40);
            $table->unsignedBigInteger('subscriber_id')->nullable();
            $table->char('owner_type', 1)->nullable();       // s = subscriber, r = reseller login
            $table->string('kind', 12);                      // movie | series | live | timeshift | hls
            $table->string('stream_ref', 32)->nullable();    // ID the app requested
            $table->string('provider_stream_id', 32)->nullable();
            $table->unsignedTinyInteger('attempt')->default(1); // 2+ = failover attempt
            $table->timestamp('started_at');
            $table->unsignedInteger('first_byte_ms')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('outcome', 40)->nullable();
            $table->string('failure_reason', 120)->nullable();
            $table->unsignedSmallInteger('upstream_status')->nullable();
            $table->timestamps();
            $table->index(['provider_line_id', 'started_at']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stream_sessions');
    }
};
